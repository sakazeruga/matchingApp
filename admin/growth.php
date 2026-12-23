<?php
declare(strict_types=1);
// 管理画面「育成」：スイッチと数値、会員ごとの基準点・認定点、確認が必要なリスト、AI採点の使用量、スナップショット・課題の無効化
// 設計: docs/plan/score-growth-design.md（7-5）
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/app/lib.php';   // growth_lib（スイッチ・設定・計算）を使う

$pdo   = get_pdo();
$ready = growth_schema_ready($pdo);
$cats  = array_merge(GROWTH_CATS, GROWTH_FIXED_CATS);

function gr_flash(string $msg, string $type = 'success'): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $msg];
}

function gr_rows(PDO $pdo, string $sql, array $p = []): array
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    } catch (Throwable $e) {
        error_log('admin/growth: ' . $e->getMessage());
        return [];
    }
}

// ---- 操作 ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_admin_csrf();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'enable' || $action === 'disable') {
            matching_setting_set($pdo, 'growth_enabled', $action === 'enable' ? '1' : '0');
            gr_flash('育成（点数を上げる仕組み）を' . ($action === 'enable' ? 'オンにしました（会員の「成長」に「点数を上げる」が出ます）' : 'オフにしました（会員には、今までどおりの画面）') . '。');
        } elseif ($action === 'badges_on' || $action === 'badges_off') {
            matching_setting_set($pdo, 'growth_badges_public', $action === 'badges_on' ? '1' : '0');
            gr_flash('「伸びた力」バッジの公開を' . ($action === 'badges_on' ? 'オン（本人が非表示にしていない会員のバッジが、ほかの会員に見えます）' : 'オフ') . 'にしました。');
        } elseif ($action === 'settings') {
            $def = [
                'growth_retest_days'    => [(int)GROWTH_RETEST_DAYS, 1, 180],
                'growth_task_points'    => [(int)GROWTH_TASK_POINTS, 1, 20],
                'growth_ai_daily_cap'   => [(int)GROWTH_AI_DAILY_CAP, 0, 100000],
                'growth_ai_member_cap'  => [(int)GROWTH_AI_MEMBER_CAP, 0, 100],
            ];
            foreach ($def as $k => [$d, $min, $max]) {
                if (isset($_POST[$k]) && $_POST[$k] !== '') matching_setting_set($pdo, $k, (string)growth_clamp_int($_POST[$k], $min, $max, $d));
            }
            gr_flash('数値を保存しました。');
        } elseif (!$ready) {
            gr_flash('migration_v5_growth.sql が、まだ流れていません。', 'error');
        } elseif ($action === 'void_snapshot' && $id > 0) {
            $pdo->prepare('UPDATE growth_snapshots SET voided_at = :t WHERE id = :id AND voided_at IS NULL')->execute([':t' => growth_now(), ':id' => $id]);
            gr_flash("スナップショット #{$id} を無効にしました。会員の認定点・バッジは、ひとつ前の記録に戻ります（あとの記録は、そのまま残ります。必要なら、あとの記録も無効にしてください）。");
        } elseif ($action === 'void_attempt' && $id > 0) {
            $pdo->beginTransaction();
            $a = $pdo->prepare('SELECT member_id, unit_id FROM growth_task_attempts WHERE id = :id AND voided_at IS NULL');
            $a->execute([':id' => $id]);
            $row = $a->fetch();
            if ($row) {
                $pdo->prepare('UPDATE growth_task_attempts SET voided_at = :t WHERE id = :id')->execute([':t' => growth_now(), ':id' => $id]);
                $left = $pdo->prepare('SELECT COUNT(*) FROM growth_task_attempts WHERE member_id = :m AND unit_id = :u AND passed = 1 AND voided_at IS NULL');
                $left->execute([':m' => $row['member_id'], ':u' => $row['unit_id']]);
                if ((int)$left->fetchColumn() === 0) {
                    // 合格が取り消されたので、単元は「読んだ」の状態に戻す（もう一度、課題を書ける）
                    $pdo->prepare("UPDATE growth_unit_progress SET status = 'read', passed_at = NULL WHERE member_id = :m AND unit_id = :u AND status = 'passed'")
                        ->execute([':m' => $row['member_id'], ':u' => $row['unit_id']]);
                }
            }
            $pdo->commit();
            gr_flash("課題の提出 #{$id} を無効にしました。許容に数える課題の数が減ります（すでに作られた認定点は、そのままです）。");
        } elseif ($action === 'flag_ok' && $id > 0) {
            // 再診断の警告を、運営が確認した印（matching.php の「確認済みにする」と同じ列）。この機能が自動で書くことは無い
            $pdo->prepare('UPDATE members SET flag_cleared_at = :t WHERE applicant_id = :id')->execute([':t' => growth_now(), ':id' => $id]);
            gr_flash("会員 #{$id} を、運営の確認済みにしました（紹介に出ます）。");
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('admin/growth: ' . $e->getMessage());
        gr_flash('処理に失敗しました。', 'error');
    }
    header('Location: growth.php');
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$token = admin_csrf_token();

$setting   = matching_setting($pdo, 'growth_enabled');
$badge_s   = matching_setting($pdo, 'growth_badges_public');
$enabled   = growth_enabled($pdo);
$badges_on = growth_badges_public($pdo);

$members = $safety = $warns = $dups = $usage = [];
if ($ready) {
    $members = gr_rows($pdo,
        "SELECT g.member_id, a.nickname, a.gender, g.id AS base_id, g.basis, g.total_baseline,
                (SELECT l.id FROM growth_snapshots l WHERE l.member_id = g.member_id AND l.completed_at IS NOT NULL AND l.voided_at IS NULL ORDER BY l.id DESC LIMIT 1) AS last_id
         FROM growth_snapshots g JOIN applicants a ON a.id = g.member_id
         WHERE g.kind = 'baseline' AND g.completed_at IS NOT NULL AND g.voided_at IS NULL
           AND g.id = (SELECT MAX(g2.id) FROM growth_snapshots g2 WHERE g2.member_id = g.member_id AND g2.kind = 'baseline' AND g2.completed_at IS NOT NULL AND g2.voided_at IS NULL)
         ORDER BY g.member_id LIMIT 200");
    $safety = gr_rows($pdo,
        "SELECT t.id, t.member_id, a.nickname, t.unit_id, t.answer, t.created_at FROM growth_task_attempts t JOIN applicants a ON a.id = t.member_id
         WHERE t.safety_flag = 1 AND t.voided_at IS NULL ORDER BY t.id DESC LIMIT 50");
    $warns = gr_rows($pdo,
        "SELECT g.id, g.member_id, a.nickname, g.completed_at, g.warn_json, m.flag_cleared_at
         FROM growth_snapshots g JOIN applicants a ON a.id = g.member_id JOIN members m ON m.applicant_id = g.member_id
         WHERE g.kind = 'retest' AND g.has_warning = 1 AND g.completed_at IS NOT NULL AND g.voided_at IS NULL
           AND g.id = (SELECT MAX(g2.id) FROM growth_snapshots g2 WHERE g2.member_id = g.member_id AND g2.kind = 'retest' AND g2.completed_at IS NOT NULL AND g2.voided_at IS NULL)
         ORDER BY g.id DESC LIMIT 50");
    $dups = gr_rows($pdo,
        "SELECT answer_hash, COUNT(DISTINCT member_id) AS people, MIN(id) AS first_id FROM growth_task_attempts
         WHERE voided_at IS NULL GROUP BY answer_hash HAVING COUNT(DISTINCT member_id) > 1 ORDER BY first_id DESC LIMIT 30");
    $usage = gr_rows($pdo, 'SELECT day, calls, failures FROM growth_ai_usage ORDER BY day DESC LIMIT 14');
}
$gl = ['male' => '男性', 'female' => '女性'];
$units = growth_units();
$basis_l = ['full' => '全問', 'short25' => '簡易25問', 'sjt' => '診断なし'];

function gr_btn(string $token, string $action, int $id, string $label, string $cls = 'b-un', string $confirm = ''): string
{
    return '<form method="post" style="display:inline"' . ($confirm !== '' ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '><input type="hidden" name="csrf_token" value="' . h($token)
        . '"><input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . $id
        . '"><button class="btn ' . $cls . '" type="submit">' . h($label) . '</button></form>';
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>育成 | 管理画面</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
.topbar { background: #2c3e50; color: #fff; padding: .8rem 1.5rem; display: flex; align-items: center; justify-content: space-between; }
.topbar h1 { font-size: 1rem; }
.topbar a { color: #aab; font-size: .85rem; text-decoration: none; margin-left: 1.2rem; }
.container { max-width: 1040px; margin: 1.5rem auto; padding: 0 1rem; }
.flash { padding: .7rem 1rem; border-radius: 6px; margin-bottom: 1rem; font-size: .9rem; }
.flash.success { background: #eafaf1; border: 1px solid #a9dfbf; color: #1e8449; }
.flash.error { background: #fdecea; border: 1px solid #f5b7b1; color: #a8321f; }
.card { background: #fff; border-radius: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.07); padding: 1.1rem 1.3rem; margin-bottom: 1rem; }
.card h2 { font-size: .98rem; margin-bottom: .6rem; color: #2c3e50; }
.note { font-size: .8rem; color: #777; line-height: 1.6; margin-top: .4rem; }
.caution { font-size: .82rem; color: #7a4a00; background: #fff4de; border-radius: 6px; padding: .5rem .8rem; line-height: 1.6; margin-top: .6rem; }
table { width: 100%; border-collapse: collapse; font-size: .82rem; }
th, td { text-align: left; padding: .35rem .45rem; border-bottom: 1px solid #eee; vertical-align: top; }
th { color: #888; font-weight: normal; font-size: .74rem; }
.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: .74rem; font-weight: bold; color: #fff; background: #7f8c8d; }
.on { background: #27ae60; } .off { background: #7f8c8d; } .warn { background: #c0392b; }
.btn { padding: .35rem .8rem; border: none; border-radius: 6px; font-size: .8rem; cursor: pointer; color: #fff; }
.b-ok { background: #27ae60; } .b-no { background: #7f8c8d; } .b-un { background: #2980b9; } .b-sus { background: #c0392b; }
input[type=number] { width: 90px; padding: .3rem; border: 1px solid #ccc; border-radius: 4px; }
.ans { white-space: pre-wrap; background: #f8f9fb; border-radius: 6px; padding: .4rem .6rem; margin-top: .2rem; max-width: 640px; }
</style>
</head>
<body>
<div class="topbar">
    <h1>育成（点数を上げる仕組み）</h1>
    <div><a href="index.php">← 申請一覧</a><a href="matching.php">マッチング</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">
<?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>

<div class="card">
    <h2>スイッチと数値</h2>
    <table>
        <tr><th style="width:240px">育成（点数を上げる）</th>
            <td><span class="badge <?= $enabled ? 'on' : 'off' ?>"><?= $enabled ? 'ON' : 'OFF' ?></span>
                <span class="note">（<?= $setting === null ? '管理画面の設定なし。コードの既定値 ' . (GROWTH_ENABLED ? 'ON' : 'OFF') : '管理画面の設定' ?>）</span></td>
            <td><?= $enabled ? gr_btn($token, 'disable', 0, 'オフにする', 'b-sus') : gr_btn($token, 'enable', 0, 'オンにする', 'b-ok') ?></td></tr>
        <tr><th>「伸びた力」バッジを、ほかの会員にも見せる</th>
            <td><span class="badge <?= $badges_on ? 'on' : 'off' ?>"><?= $badges_on ? 'ON' : 'OFF' ?></span>
                <span class="note">（<?= $badge_s === null ? '管理画面の設定なし。コードの既定値 ' . (GROWTH_BADGES_PUBLIC ? 'ON' : 'OFF') : '管理画面の設定' ?>）ON にするのは、代表の判断です</span></td>
            <td><?= $badges_on ? gr_btn($token, 'badges_off', 0, 'オフにする', 'b-sus') : gr_btn($token, 'badges_on', 0, 'オンにする', 'b-no') ?></td></tr>
        <tr><th>データベースの移行（v5）</th>
            <td colspan="2"><span class="badge <?= $ready ? 'on' : 'warn' ?>"><?= $ready ? '済み' : '未実行' ?></span>
                <?php if (!$ready): ?><span class="note">migration_v5_growth.sql を流すまで、スイッチを ON にしても会員には何も見えません。</span><?php endif; ?></td></tr>
    </table>
    <form method="post" style="margin-top:.8rem">
        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
        <input type="hidden" name="action" value="settings">
        <table>
            <tr><th>再診断の間隔（日）【仮】</th><td><input type="number" name="growth_retest_days" min="1" max="180" value="<?= growth_retest_days($pdo) ?>"></td>
                <th>1課題で増える伸びの許容【仮】</th><td><input type="number" name="growth_task_points" min="1" max="20" value="<?= growth_task_points($pdo) ?>"></td></tr>
            <tr><th>AI採点の全体の1日上限（回）【仮】</th><td><input type="number" name="growth_ai_daily_cap" min="0" max="100000" value="<?= growth_ai_daily_cap($pdo) ?>"></td>
                <th>1人の1日上限（回）【仮】</th><td><input type="number" name="growth_ai_member_cap" min="0" max="100" value="<?= growth_ai_member_cap($pdo) ?>"></td></tr>
        </table>
        <button class="btn b-un" type="submit" style="margin-top:.5rem">数値を保存する</button>
    </form>
    <p class="note">【仮】の数値は、検証前の置き値です（効果の根拠ではありません）。場面問題・単元の文面は「下書き・代表確認前」です（app/growth_content.php）。確認が済むまで、ON にしないでください。
        点は、assessment_scores（入会時の診断）には書きません。伸びた点は、マッチングの並べ替えに使いません。</p>
    <div class="caution">点数が上がっても、要注意の確認結果は変わりません。点数の上昇を、要注意を外す理由にしないでください。</div>
</div>

<?php if ($ready): ?>
<div class="card">
    <h2>確認が必要（課題の回答に、安全面の兆し）</h2>
<?php if (!$safety): ?><p class="note">該当はありません。</p><?php else: ?>
    <p class="note" style="margin:0 0 .4rem">暴力・支配・つきまとい・自傷などの兆しを、はれるが見つけた回答です（本人には、相談先の案内を出しています）。回答の中身は、この一覧でだけ見られます。</p>
    <table><tr><th>#</th><th>会員</th><th>単元</th><th>日時</th><th>回答</th></tr>
<?php foreach ($safety as $r): ?>
        <tr><td>#<?= (int)$r['id'] ?></td><td><a href="detail.php?id=<?= (int)$r['member_id'] ?>">#<?= (int)$r['member_id'] ?></a> <?= h($r['nickname']) ?></td>
            <td><?= h($units[$r['unit_id']]['title'] ?? $r['unit_id']) ?></td><td><?= h((string)$r['created_at']) ?></td>
            <td><div class="ans"><?= h((string)$r['answer']) ?></div></td></tr>
<?php endforeach; ?>
    </table>
<?php endif; ?>
</div>

<div class="card">
    <h2>確認が必要（再診断で出た新しい警告）</h2>
<?php if (!$warns): ?><p class="note">該当はありません。</p><?php else: ?>
    <p class="note" style="margin:0 0 .4rem">最新の再診断の自己申告に警告があり、運営が確認する前の会員は、マッチングで「確認待ち」になります。「確認済みにする」は、matching.php の同じ印（flag_cleared_at）を付けます。</p>
    <table><tr><th>会員</th><th>再診断の日時</th><th>警告の中身</th><th>状態</th><th></th></tr>
<?php foreach ($warns as $r): $w = json_decode((string)$r['warn_json'], true) ?: []; $held = $r['flag_cleared_at'] === null || strtotime((string)$r['flag_cleared_at']) < strtotime((string)$r['completed_at']); ?>
        <tr><td><a href="detail.php?id=<?= (int)$r['member_id'] ?>">#<?= (int)$r['member_id'] ?></a> <?= h($r['nickname']) ?></td>
            <td><?= h((string)$r['completed_at']) ?></td>
            <td><?php foreach ($w as $x): ?><?= h((string)($x['message'] ?? '')) ?><br><?php endforeach; ?></td>
            <td><?= $held ? '<span class="badge warn">確認待ち</span>' : '<span class="badge on">確認済み</span>' ?></td>
            <td><?= $held ? gr_btn($token, 'flag_ok', (int)$r['member_id'], '確認済みにする（紹介に出す）', 'b-ok', 'この会員を、運営の確認済みにします。点数が上がったことは、理由にしないでください。よろしいですか？') : '' ?></td></tr>
<?php endforeach; ?>
    </table>
<?php endif; ?>
</div>

<div class="card">
    <h2>確認が必要（同じ文章が、複数の会員から出ている）</h2>
<?php if (!$dups): ?><p class="note">該当はありません。</p><?php else: ?>
    <table><tr><th>最初の提出 #</th><th>人数</th></tr>
<?php foreach ($dups as $r): ?>
        <tr><td>#<?= (int)$r['first_id'] ?></td><td><?= (int)$r['people'] ?>人（<?= h(substr((string)$r['answer_hash'], 0, 8)) ?>…）</td></tr>
<?php endforeach; ?>
    </table>
    <p class="note">提出の中身は、下の会員別の一覧から、会員の「課題」で確認してください。</p>
<?php endif; ?>
</div>

<div class="card">
    <h2>AI採点の使用量（直近14日）</h2>
<?php if (!$usage): ?><p class="note">まだ使われていません。</p><?php else: ?>
    <table><tr><th>日</th><th>呼び出し</th><th>失敗</th></tr>
<?php foreach ($usage as $r): ?>
        <tr><td><?= h((string)$r['day']) ?></td><td><?= (int)$r['calls'] ?></td><td><?= (int)$r['failures'] ?></td></tr>
<?php endforeach; ?>
    </table>
<?php endif; ?>
    <p class="note">費用の見積もりは、この実績で決めます（トークン量は、いまは記録していません）。1日の上限に達すると、会員には「混み合っています」と出て、回数は使われません。</p>
</div>

<div class="card">
    <h2>会員ごとの点（運営だけ）</h2>
<?php if (!$members): ?><p class="note">場面チェックを終えた会員は、まだいません。</p><?php else: ?>
    <p class="note" style="margin:0 0 .4rem">B = 基準（入会時の診断。簡易25問・診断なしの人は最初の場面点）／T = 場面点／A = 認定点／参考 = 自己申告の再診断（認定点には入りません）。</p>
<?php foreach ($members as $m):
    $snaps = gr_rows($pdo, 'SELECT * FROM growth_snapshots WHERE member_id = :m ORDER BY id', [':m' => $m['member_id']]);
    $tasks = gr_rows($pdo, 'SELECT id, unit_id, passed, rubric_score, counted_week, created_at, voided_at FROM growth_task_attempts WHERE member_id = :m ORDER BY id DESC LIMIT 20', [':m' => $m['member_id']]);
    $base_c = []; foreach (gr_rows($pdo, 'SELECT * FROM growth_snapshot_cats WHERE snapshot_id = :s', [':s' => $m['base_id']]) as $x) $base_c[$x['category_code']] = $x;
    $last_c = []; if ($m['last_id']) foreach (gr_rows($pdo, 'SELECT * FROM growth_snapshot_cats WHERE snapshot_id = :s', [':s' => $m['last_id']]) as $x) $last_c[$x['category_code']] = $x;
    $passed_n = 0; foreach ($tasks as $t) if ((int)$t['passed'] === 1 && $t['voided_at'] === null) $passed_n++;
?>
    <div style="border-top:2px solid #eef1f5;margin-top:.8rem;padding-top:.6rem">
        <b><a href="detail.php?id=<?= (int)$m['member_id'] ?>">#<?= (int)$m['member_id'] ?></a> <?= h($m['nickname']) ?></b>
        <span class="note">（<?= h($gl[$m['gender']] ?? '') ?>／基準の取り方：<?= h($basis_l[$m['basis']] ?? $m['basis']) ?>／基準の総合 <?= h((string)$m['total_baseline']) ?>／合格した課題 <?= $passed_n ?>つ）</span>
        <table style="margin-top:.4rem"><tr><th>力</th><?php foreach ($cats as $c): ?><th><?= h($c) ?></th><?php endforeach; ?></tr>
            <tr><th>B</th><?php foreach ($cats as $c): ?><td><?= isset($base_c[$c]) ? (int)round((float)$base_c[$c]['accepted_score']) : '' ?></td><?php endforeach; ?></tr>
            <tr><th>T（最初→今）</th><?php foreach ($cats as $c): ?><td><?= isset($base_c[$c]) && $base_c[$c]['sjt_score'] !== null ? (int)round((float)$base_c[$c]['sjt_score']) . '→' . (isset($last_c[$c]) && $last_c[$c]['sjt_score'] !== null ? (int)round((float)$last_c[$c]['sjt_score']) : '') : '' ?></td><?php endforeach; ?></tr>
            <tr><th>A</th><?php foreach ($cats as $c): ?><td><?= isset($last_c[$c]) ? (int)round((float)$last_c[$c]['accepted_score']) : '' ?></td><?php endforeach; ?></tr>
            <tr><th>参考（自己申告）</th><?php foreach ($cats as $c): ?><td><?= isset($last_c[$c]) && $last_c[$c]['self_score'] !== null ? (int)round((float)$last_c[$c]['self_score']) : '' ?></td><?php endforeach; ?></tr>
        </table>
        <table style="margin-top:.4rem"><tr><th>スナップショット</th><th>種類</th><th>日時</th><th>総合 A</th><th>警告</th><th></th></tr>
<?php foreach ($snaps as $s): ?>
            <tr><td>#<?= (int)$s['id'] ?></td><td><?= $s['kind'] === 'baseline' ? '基準' : '再診断' ?></td>
                <td><?= h((string)($s['completed_at'] ?? '（途中）')) ?></td><td><?= h((string)$s['total_accepted']) ?></td>
                <td><?= (int)$s['has_warning'] === 1 ? '<span class="badge warn">あり</span>' : '' ?></td>
                <td><?= $s['voided_at'] !== null ? '<span class="badge off">無効</span>' : gr_btn($token, 'void_snapshot', (int)$s['id'], '無効にする', 'b-no', 'このスナップショットを無効にします。会員の認定点・バッジは、ひとつ前の記録に戻ります。') ?></td></tr>
<?php endforeach; ?>
        </table>
<?php if ($tasks): ?>
        <table style="margin-top:.4rem"><tr><th>課題の提出</th><th>単元</th><th>日時</th><th>観点</th><th>結果</th><th>許容に数えた週</th><th></th></tr>
<?php foreach ($tasks as $t): ?>
            <tr><td>#<?= (int)$t['id'] ?></td><td><?= h($units[$t['unit_id']]['title'] ?? $t['unit_id']) ?></td><td><?= h((string)$t['created_at']) ?></td>
                <td><?= (int)$t['rubric_score'] ?>/4</td><td><?= (int)$t['passed'] === 1 ? '合格' : '書き直し' ?></td><td><?= h((string)$t['counted_week']) ?></td>
                <td><?= $t['voided_at'] !== null ? '<span class="badge off">無効</span>' : gr_btn($token, 'void_attempt', (int)$t['id'], '無効にする', 'b-no', 'この提出を無効にします。許容に数える課題が減ります。') ?></td></tr>
<?php endforeach; ?>
        </table>
<?php endif; ?>
    </div>
<?php endforeach; endif; ?>
</div>
<?php endif; ?>
</div>
</body>
</html>
