<?php
declare(strict_types=1);
// 管理画面「マッチング」：スイッチ、今週の紹介、気になる・1通目・失効、年齢確認の印、要注意の確認、優先の通報
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/app/lib.php';   // matching_lib（スイッチ・紹介の作成）を使う

$pdo   = get_pdo();
$ready = matching_schema_ready($pdo);
$week  = matching_week_key();

function mt_flash(string $msg, string $type = 'success'): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $msg];
}

// ---- 操作 ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_admin_csrf();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'enable' || $action === 'disable') {
            matching_setting_set($pdo, 'matching_enabled', $action === 'enable' ? '1' : '0');
            mt_flash('マッチングを' . ($action === 'enable' ? 'オン（関係者のテスト用プールから動きます）' : 'オフ（会員には、今までどおりの画面）') . 'にしました。');
        } elseif ($action === 'general_on' || $action === 'general_off') {
            matching_setting_set($pdo, 'matching_general', $action === 'general_on' ? '1' : '0');
            mt_flash('関係者でない会員のプールを' . ($action === 'general_on' ? '開きました' : '閉じました') . '。');
        } elseif (!$ready) {
            mt_flash('migration_v4_matching.sql が、まだ流れていません。', 'error');
        } elseif ($action === 'generate') {
            $n = matching_generate_all($pdo, $week);
            mt_flash("今週（{$week}）の紹介を {$n} 件作りました（作れる人の分だけ。すでにある分は、そのままです）。");
        } elseif ($action === 'expire') {
            mt_flash('期限切れの「気になる」を ' . matching_expire($pdo) . ' 件、失効にしました。');
        } elseif (in_array($action, ['age_ok', 'age_cancel', 'flag_ok', 'flag_cancel'], true) && $id > 0) {
            $sql = [
                'age_ok'      => 'UPDATE members SET age_verified_at = NOW() WHERE applicant_id = :id',
                'age_cancel'  => 'UPDATE members SET age_verified_at = NULL WHERE applicant_id = :id',
                'flag_ok'     => 'UPDATE members SET flag_cleared_at = NOW() WHERE applicant_id = :id',
                'flag_cancel' => 'UPDATE members SET flag_cleared_at = NULL WHERE applicant_id = :id',
            ][$action];
            $pdo->prepare($sql)->execute([':id' => $id]);
            mt_flash("会員 #{$id} の印を更新しました（" . [
                'age_ok' => '年齢確認済みにしました', 'age_cancel' => '年齢確認の印を外しました',
                'flag_ok' => '運営の確認済みにしました（紹介に出ます）', 'flag_cancel' => '確認済みを外しました（紹介に出なくなります）',
            ][$action] . '）。');
        }
    } catch (Throwable $e) {
        error_log('admin/matching: ' . $e->getMessage());
        mt_flash('処理に失敗しました。', 'error');
    }
    header('Location: matching.php');
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$token = admin_csrf_token();

$setting   = matching_setting($pdo, 'matching_enabled');
$general_s = matching_setting($pdo, 'matching_general');
$enabled   = matching_enabled($pdo);
$general   = matching_general_open($pdo);

function mt_rows(PDO $pdo, string $sql, array $p = []): array
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

$funnel = []; $this_week = []; $recent = []; $age_wait = []; $flags = []; $prio_reports = [];
if ($ready) {
    foreach (mt_rows($pdo, "SELECT status, COUNT(*) c FROM introductions GROUP BY status") as $r) $funnel[$r['status']] = (int)$r['c'];
    $replied = mt_rows($pdo, "SELECT COUNT(*) c FROM introductions i JOIN approaches ap ON ap.id = i.approach_id WHERE ap.status = 'accepted'");
    $funnel['replied'] = (int)($replied[0]['c'] ?? 0);
    $this_week = mt_rows($pdo,
        'SELECT i.*, wa.nickname AS wname, ma.nickname AS mname FROM introductions i
         JOIN applicants wa ON wa.id = i.woman_id JOIN applicants ma ON ma.id = i.man_id
         WHERE i.week_key = :w ORDER BY i.woman_id, i.rank_no', [':w' => $week]);
    $recent = mt_rows($pdo,
        "SELECT i.*, wa.nickname AS wname, ma.nickname AS mname FROM introductions i
         JOIN applicants wa ON wa.id = i.woman_id JOIN applicants ma ON ma.id = i.man_id
         WHERE i.status IN ('interested','written','expired') ORDER BY COALESCE(i.interested_at, i.shown_at) DESC LIMIT 50");
    $age_wait = mt_rows($pdo,
        "SELECT m.applicant_id AS id, a.nickname, a.gender, a.is_related, m.age_verified_at FROM members m JOIN applicants a ON a.id = m.applicant_id
         WHERE m.suspended = 0 ORDER BY (m.age_verified_at IS NOT NULL), m.applicant_id LIMIT 200");
    $flags = mt_rows($pdo,
        "SELECT m.applicant_id AS id, a.nickname, a.gender, a.is_related, m.flag_cleared_at FROM members m JOIN applicants a ON a.id = m.applicant_id
         WHERE EXISTS (SELECT 1 FROM assessment_scores s WHERE s.applicant_id = m.applicant_id AND s.has_warning = 1)
         ORDER BY (m.flag_cleared_at IS NOT NULL), m.applicant_id LIMIT 200");
}
$prio_reports = mt_rows($pdo,
    "SELECT r.id, r.reason, r.created_at, r.status, ra.nickname AS rname, ta.nickname AS tname
     FROM reports r JOIN applicants ra ON ra.id = r.reporter_id JOIN applicants ta ON ta.id = r.reported_id
     WHERE r.status = 'open' ORDER BY (r.reason IN ('fear','dv_sign')) DESC, r.id DESC LIMIT 50");

$status_labels = ['shown' => '表示中', 'interested' => '気になる（男性の1通待ち）', 'written' => '1通あり', 'passed' => '見送り', 'later' => 'あとで', 'expired' => '失効'];
$reason_labels = ['fear' => '怖い・威圧された', 'dv_sign' => 'DVの兆し', 'harassment' => 'しつこい・不快', 'threat' => '暴言・脅し', 'sexual' => '性的に不適切',
                  'spam' => '勧誘・詐欺', 'impersonation' => 'なりすまし', 'other' => 'その他'];
$gl = ['male' => '男性', 'female' => '女性'];

function mt_btn(string $token, string $action, int $id, string $label, string $cls = 'b-un'): string
{
    return '<form method="post" style="display:inline"><input type="hidden" name="csrf_token" value="' . h($token)
        . '"><input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . $id
        . '"><button class="btn ' . $cls . '" type="submit">' . h($label) . '</button></form>';
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>マッチング | 管理画面</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
.topbar { background: #2c3e50; color: #fff; padding: .8rem 1.5rem; display: flex; align-items: center; justify-content: space-between; }
.topbar h1 { font-size: 1rem; }
.topbar a { color: #aab; font-size: .85rem; text-decoration: none; margin-left: 1.2rem; }
.container { max-width: 960px; margin: 1.5rem auto; padding: 0 1rem; }
.flash { padding: .7rem 1rem; border-radius: 6px; margin-bottom: 1rem; font-size: .9rem; }
.flash.success { background: #eafaf1; border: 1px solid #a9dfbf; color: #1e8449; }
.flash.error { background: #fdecea; border: 1px solid #f5b7b1; color: #a8321f; }
.card { background: #fff; border-radius: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.07); padding: 1.1rem 1.3rem; margin-bottom: 1rem; }
.card h2 { font-size: .98rem; margin-bottom: .6rem; color: #2c3e50; }
.note { font-size: .8rem; color: #777; line-height: 1.6; margin-top: .4rem; }
table { width: 100%; border-collapse: collapse; font-size: .84rem; }
th, td { text-align: left; padding: .4rem .5rem; border-bottom: 1px solid #eee; vertical-align: top; }
th { color: #888; font-weight: normal; font-size: .76rem; }
.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: .74rem; font-weight: bold; color: #fff; background: #7f8c8d; }
.on { background: #27ae60; } .off { background: #7f8c8d; } .warn { background: #c0392b; } .rel { background: #8e6bbf; }
.btn { padding: .35rem .8rem; border: none; border-radius: 6px; font-size: .8rem; cursor: pointer; color: #fff; }
.b-ok { background: #27ae60; } .b-no { background: #7f8c8d; } .b-un { background: #2980b9; } .b-sus { background: #c0392b; }
.nums { display: flex; gap: .8rem; flex-wrap: wrap; }
.num { background: #f8f9fb; border-radius: 8px; padding: .5rem .9rem; font-size: .8rem; color: #666; }
.num b { display: block; font-size: 1.2rem; color: #2c3e50; }
</style>
</head>
<body>
<div class="topbar">
    <h1>マッチング</h1>
    <div><a href="index.php">← 申請一覧</a><a href="reports.php">通報</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">
<?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>

<div class="card">
    <h2>スイッチの状態</h2>
    <table>
        <tr><th style="width:220px">マッチング全体</th>
            <td><span class="badge <?= $enabled ? 'on' : 'off' ?>"><?= $enabled ? 'ON' : 'OFF' ?></span>
                <span class="note">（<?= $setting === null ? '管理画面の設定なし。コードの既定値 ' . (MATCHING_ENABLED ? 'ON' : 'OFF') : '管理画面の設定' ?>）</span></td>
            <td><?= $enabled ? mt_btn($token, 'disable', 0, 'オフにする', 'b-sus') : mt_btn($token, 'enable', 0, 'オンにする', 'b-ok') ?></td></tr>
        <tr><th>関係者でない会員のプール</th>
            <td><span class="badge <?= $general ? 'on' : 'off' ?>"><?= $general ? '開いている' : '閉じている' ?></span>
                <span class="note">（<?= $general_s === null ? '管理画面の設定なし。コードの既定値 ' . (MATCHING_GENERAL_POOL ? '開' : '閉') : '管理画面の設定' ?>）</span></td>
            <td><?= $general ? mt_btn($token, 'general_off', 0, '閉じる', 'b-sus') : mt_btn($token, 'general_on', 0, '開く', 'b-no') ?></td></tr>
        <tr><th>データベースの移行（v4）</th>
            <td colspan="2"><span class="badge <?= $ready ? 'on' : 'warn' ?>"><?= $ready ? '済み' : '未実行' ?></span>
                <?php if (!$ready): ?><span class="note">migration_v4_matching.sql を流すまで、スイッチを ON にしても会員には何も見えません。</span><?php endif; ?></td></tr>
    </table>
    <p class="note">ON のとき、新しい流れに入るのは「年齢確認済み」で、要注意（運営が未確認）・通報の確認待ち・停止中でない会員です。
        関係者（is_related）は関係者どうし、一般の会員は一般どうしの別プールで動きます。一般のプールは、上のスイッチで開けるまで動きません。
        新しい流れの中の会員は、「いいね」と、紹介を経ない最初のメッセージが使えなくなります。</p>
</div>

<?php if ($ready): ?>
<div class="card">
    <h2>段階ごとの数（全期間）</h2>
    <div class="nums">
        <?php $total = array_sum(array_intersect_key($funnel, $status_labels)); ?>
        <div class="num"><b><?= $total ?></b>紹介した</div>
        <div class="num"><b><?= (int)(($funnel['interested'] ?? 0) + ($funnel['written'] ?? 0) + ($funnel['expired'] ?? 0)) ?></b>気になる</div>
        <div class="num"><b><?= (int)($funnel['written'] ?? 0) ?></b>1通が届いた</div>
        <div class="num"><b><?= (int)$funnel['replied'] ?></b>女性が返信（マッチ）</div>
        <div class="num"><b><?= (int)($funnel['expired'] ?? 0) ?></b>失効</div>
        <div class="num"><b><?= (int)($funnel['passed'] ?? 0) ?></b>見送り</div>
        <div class="num"><b><?= (int)($funnel['later'] ?? 0) ?></b>あとで</div>
    </div>
    <div style="margin-top:.8rem;display:flex;gap:.6rem">
        <?= mt_btn($token, 'generate', 0, '今週（' . $week . '）の紹介を作る／足りない分を足す', 'b-ok') ?>
        <?= mt_btn($token, 'expire', 0, '期限切れを失効にする', 'b-no') ?>
    </div>
    <p class="note">紹介は、女性が「今週の紹介」を開いたときにも自動で作られます（週に1回確定）。ここは、全員分をまとめて作る・足すときに使います。
        女性の簡易25問の点は、並べ替えに使っていません。</p>
</div>

<div class="card">
    <h2>今週（<?= h($week) ?>）の紹介</h2>
<?php if (!$this_week): ?><p class="note">今週の紹介は、まだありません。</p><?php else: ?>
    <table><tr><th>女性</th><th>男性</th><th>順</th><th>点（運営だけ）</th><th>状態</th><th>期限</th></tr>
<?php foreach ($this_week as $r): $sp = json_decode((string)$r['score_parts'], true) ?: []; ?>
        <tr><td><?= h($r['wname']) ?></td><td><?= h($r['mname']) ?></td><td><?= (int)$r['rank_no'] ?></td>
            <td><?= h((string)($sp['total'] ?? '')) ?><span class="note">（力 <?= h((string)($sp['power'] ?? '')) ?>／継続 <?= h((string)($sp['continuity'] ?? '')) ?>）</span></td>
            <td><?= h($status_labels[$r['status']] ?? $r['status']) ?></td><td><?= h((string)$r['expires_at']) ?></td></tr>
<?php endforeach; ?>
    </table>
<?php endif; ?>
</div>

<div class="card">
    <h2>気になる・1通目・失効（新しい順・50件まで）</h2>
<?php if (!$recent): ?><p class="note">まだありません。</p><?php else: ?>
    <table><tr><th>週</th><th>女性 → 男性</th><th>状態</th><th>気になるの時刻</th><th>期限</th></tr>
<?php foreach ($recent as $r): ?>
        <tr><td><?= h($r['week_key']) ?></td><td><?= h($r['wname']) ?> → <?= h($r['mname']) ?></td>
            <td><?= h($status_labels[$r['status']] ?? $r['status']) ?></td><td><?= h((string)$r['interested_at']) ?></td><td><?= h((string)$r['expires_at']) ?></td></tr>
<?php endforeach; ?>
    </table>
<?php endif; ?>
</div>

<div class="card">
    <h2>年齢確認の印（未確認が先）</h2>
    <p class="note" style="margin:0 0 .5rem">運営が確認した会員に、印をつけます。印が無い会員は、マッチングに入れません。確認の方法・書類の保存は、この画面では扱いません（法務の確認後に決めます）。</p>
    <table><tr><th>ID</th><th>ニックネーム</th><th>性別</th><th>印</th><th></th></tr>
<?php foreach ($age_wait as $r): ?>
        <tr><td>#<?= (int)$r['id'] ?></td>
            <td><?= h($r['nickname']) ?><?php if ((int)$r['is_related']): ?> <span class="badge rel">関係者</span><?php endif; ?></td>
            <td><?= h($gl[$r['gender']] ?? '') ?></td>
            <td><?= $r['age_verified_at'] ? '<span class="badge on">確認済み ' . h(substr((string)$r['age_verified_at'], 0, 10)) . '</span>' : '<span class="badge off">未確認</span>' ?></td>
            <td><?= $r['age_verified_at'] ? mt_btn($token, 'age_cancel', (int)$r['id'], '印を外す', 'b-no') : mt_btn($token, 'age_ok', (int)$r['id'], '確認済みにする', 'b-ok') ?></td></tr>
<?php endforeach; ?>
    </table>
</div>

<div class="card">
    <h2>要注意フラグのある会員（確認待ちが先）</h2>
    <p class="note" style="margin:0 0 .5rem">フラグのある会員は、ここで「確認済み」にするまで、紹介にも出ず、マッチングにも入れません。中身は申請の詳細で確認してください。会員本人・他の会員には出しません。</p>
<?php if (!$flags): ?><p class="note">該当する会員はいません。</p><?php else: ?>
    <table><tr><th>ID</th><th>ニックネーム</th><th>性別</th><th>状態</th><th></th></tr>
<?php foreach ($flags as $r): ?>
        <tr><td><a href="detail.php?id=<?= (int)$r['id'] ?>">#<?= (int)$r['id'] ?></a></td>
            <td><?= h($r['nickname']) ?><?php if ((int)$r['is_related']): ?> <span class="badge rel">関係者</span><?php endif; ?></td>
            <td><?= h($gl[$r['gender']] ?? '') ?></td>
            <td><?= $r['flag_cleared_at'] ? '<span class="badge on">確認済み</span>' : '<span class="badge warn">確認待ち</span>' ?></td>
            <td><?= $r['flag_cleared_at'] ? mt_btn($token, 'flag_cancel', (int)$r['id'], '確認済みを外す', 'b-no') : mt_btn($token, 'flag_ok', (int)$r['id'], '確認済みにする（紹介に出す）', 'b-ok') ?></td></tr>
<?php endforeach; ?>
    </table>
<?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <h2>未対応の通報（怖い・DVの兆しが先）</h2>
    <p class="note" style="margin:0 0 .5rem">未対応の通報がある会員は、対応済み・却下にするまで、紹介に出ず、マッチングに入れません。対応は「通報」の画面で行います。</p>
<?php if (!$prio_reports): ?><p class="note">未対応の通報はありません。</p><?php else: ?>
    <table><tr><th>#</th><th>区分</th><th>通報した人 → された人</th><th>日時</th></tr>
<?php foreach ($prio_reports as $r): $hot = in_array($r['reason'], ['fear', 'dv_sign'], true); ?>
        <tr><td><a href="reports.php">#<?= (int)$r['id'] ?></a></td>
            <td><?= $hot ? '<span class="badge warn">' . h($reason_labels[$r['reason']] ?? $r['reason']) . '</span>' : h($reason_labels[$r['reason']] ?? $r['reason']) ?></td>
            <td><?= h($r['rname']) ?> → <?= h($r['tname']) ?></td><td><?= h((string)$r['created_at']) ?></td></tr>
<?php endforeach; ?>
    </table>
<?php endif; ?>
</div>
</div>
</body>
</html>
