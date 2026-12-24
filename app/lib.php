<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/assessment/flow_lib.php';   // llm_json など
require_once dirname(__DIR__) . '/consent_lib.php';            // 同意の確認
require_once __DIR__ . '/journey_lib.php';                     // 最初のメッセージ・はれる同席・デート・交際
require_once __DIR__ . '/matching_lib.php';                    // 今週の紹介・気になる・72時間の1通（スイッチ off のときは何もしない）
require_once __DIR__ . '/growth_lib.php';                      // 点数を上げる仕組み（スイッチ growth_enabled が off のときは何もしない）

if (session_status() === PHP_SESSION_NONE) session_start();

function app_csrf(): string
{
    if (empty($_SESSION['app_csrf'])) $_SESSION['app_csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['app_csrf'];
}

function app_verify_csrf(?string $token = null): void
{
    $t = $token ?? (string)($_POST['csrf'] ?? '');
    if (!hash_equals($_SESSION['app_csrf'] ?? '', $t)) {
        http_response_code(403);
        exit('不正なリクエストです。');
    }
}

// ログイン中の会員（なければ null）
function app_member(PDO $pdo): ?array
{
    $id = (int)($_SESSION['member_id'] ?? 0);
    if (!$id) return null;
    $st = $pdo->prepare(
        'SELECT m.*, a.nickname, a.gender, a.email
         FROM members m JOIN applicants a ON a.id = m.applicant_id
         WHERE m.applicant_id = :id'
    );
    $st->execute([':id' => $id]);
    $row = $st->fetch() ?: null;
    // 停止された会員は、ログイン状態を無効にする
    if ($row && !empty($row['suspended'])) {
        unset($_SESSION['member_id']);
        return null;
    }
    if ($row) journey_ensure_schema($pdo);
    return $row;
}

// 互いのブロック関係（どちらがブロックしていても true）
function app_is_blocked(PDO $pdo, int $a, int $b): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM blocks WHERE (blocker_id = :a AND blocked_id = :b) OR (blocker_id = :b2 AND blocked_id = :a2)');
    $st->execute([':a' => $a, ':b' => $b, ':b2' => $b, ':a2' => $a]);
    return (int)$st->fetchColumn() > 0;
}

// 一覧から外す相手（ブロックした・された）のSQL断片。$col は、会員IDの列名
function app_hidden_sql(PDO $pdo, int $me, string $col): string
{
    $st = $pdo->prepare('SELECT blocked_id AS x FROM blocks WHERE blocker_id = :a UNION SELECT blocker_id FROM blocks WHERE blocked_id = :b');
    $st->execute([':a' => $me, ':b' => $me]);
    $ids = array_map('intval', array_column($st->fetchAll(), 'x'));
    return $ids ? " AND {$col} NOT IN (" . implode(',', $ids) . ')' : '';
}

// $pdo と $member_id を渡すと、マッチングの新しい流れの中にいる会員にだけ、「怖い」「DVの芽」の区分を足す（off のときは今までどおり）
function app_report_reasons(?PDO $pdo = null, int $member_id = 0): array
{
    $r = [
        'harassment'    => 'しつこい・不快な言動',
        'threat'        => '暴言・脅し・攻撃的な言動',
        'sexual'        => '性的に不適切な内容',
        'spam'          => '勧誘・詐欺・営業目的',
        'impersonation' => 'なりすまし・虚偽のプロフィール',
    ];
    if ($pdo !== null && $member_id > 0 && matching_new_flow($pdo, $member_id)) {
        $r['fear']    = '怖い・威圧された';
        $r['dv_sign'] = 'DVの兆し（束縛・怒鳴る・お金の要求など）';
    }
    $r['other'] = 'その他';
    return $r;
}

function app_require_login(PDO $pdo): array
{
    $m = app_member($pdo);
    if (!$m) { header('Location: login.php'); exit; }
    // 同意の記録がない会員（同意の仕組みより前に登録した人など）は、同意するまで先へ進めない
    if (!consent_has($pdo, (int)$m['applicant_id'])) { header('Location: ../consent.php?next=app'); exit; }
    return $m;
}

function app_avatar(string $nickname, int $id, int $size = 52): string
{
    $hue  = ($id * 47) % 360;
    $char = mb_substr($nickname, 0, 1);
    return '<span class="avatar" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . (int)($size * .42)
        . 'px;background:hsl(' . $hue . ',55%,62%)">' . h($char) . '</span>';
}

function app_unread_count(PDO $pdo, int $me): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE to_id = :me AND read_at IS NULL');
    $st->execute([':me' => $me]);
    return (int)$st->fetchColumn();
}

function app_is_match(PDO $pdo, int $a, int $b): bool
{
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM likes WHERE (from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2)'
    );
    $st->execute([':a' => $a, ':b' => $b, ':b2' => $b, ':a2' => $a]);
    return (int)$st->fetchColumn() === 2 && !app_is_blocked($pdo, $a, $b);
}

function app_head(string $title, ?array $me = null, string $active = ''): void
{
    ?><!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($title) ?> | 雨雲はれる</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f1eefb; color: #333; min-height: 100vh; }
.top { background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; position: sticky; top: 0; z-index: 10; }
.top-in { max-width: 720px; margin: 0 auto; padding: .8rem 1rem; display: flex; align-items: center; gap: 1rem; }
.top .logo { font-weight: bold; letter-spacing: .08em; flex: 1; }
.top a { color: #fff; text-decoration: none; font-size: .86rem; padding: .3rem .7rem; border-radius: 16px; }
.top a.on { background: rgba(255,255,255,.25); }
.dot { display: inline-block; background: #ff5a6e; color: #fff; border-radius: 10px; font-size: .7rem; padding: 0 .4rem; margin-left: .2rem; }
.main { max-width: 720px; margin: 0 auto; padding: 1rem 1rem 3rem; }
h1 { font-size: 1.15rem; color: #3b2a7a; margin: .4rem 0 .9rem; }
.card { background: #fff; border-radius: 14px; box-shadow: 0 2px 12px rgba(60,30,120,.1); padding: 1rem; margin-bottom: .8rem; display: block; color: inherit; text-decoration: none; }
a.card:hover { box-shadow: 0 4px 18px rgba(60,30,120,.18); }
.row { display: flex; gap: .9rem; align-items: flex-start; }
.avatar { display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; color: #fff; font-weight: bold; flex-shrink: 0; }
.name { font-weight: bold; font-size: 1rem; }
.meta { font-size: .78rem; color: #888; margin-top: .1rem; }
.bio { font-size: .86rem; line-height: 1.7; color: #555; margin-top: .4rem; }
.pick { display: inline-block; background: linear-gradient(135deg,#ff9a3c,#ff5a8a); color: #fff; font-size: .72rem; border-radius: 10px; padding: .12rem .6rem; margin-left: .4rem; vertical-align: middle; }
.reason { background: #fff6ec; border-radius: 8px; padding: .5rem .7rem; font-size: .8rem; line-height: 1.6; color: #8a5a1c; margin-top: .6rem; }
.tag { display: inline-block; font-size: .72rem; border-radius: 10px; padding: .1rem .55rem; background: #eee9fb; color: #5a4a9a; margin-right: .3rem; }
.btn { display: inline-block; border: none; border-radius: 10px; padding: .7rem 1.2rem; font-size: .95rem; cursor: pointer; background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; text-decoration: none; font-family: inherit; }
.btn.ghost { background: #eee9fb; color: #5a4a9a; }
.btn.full { display: block; width: 100%; text-align: center; }
.flash { padding: .7rem 1rem; border-radius: 8px; font-size: .86rem; margin-bottom: .8rem; background: #eafaf0; color: #1e7a45; }
.flash.ng { background: #fff0ee; color: #a8321f; }
input, textarea, select { width: 100%; padding: .65rem .8rem; border: 1px solid #ccc; border-radius: 8px; font-size: .95rem; font-family: inherit; }
label.lbl { display: block; font-weight: bold; font-size: .86rem; margin: .9rem 0 .3rem; color: #3b2a7a; }
.sub { font-size: .8rem; color: #888; }
.rate { display: inline-block; font-size: .72rem; font-weight: bold; border-radius: 10px; padding: .1rem .55rem; margin-right: .3rem; color: #fff; background: #9b8fd0; }
.rate.lv3 { background: #7c6fd6; } .rate.lv4 { background: #5b4bc4; } .rate.lv5 { background: #3b2a9a; }
.rate.cert { background: linear-gradient(135deg,#f6b73c,#ef7f45); }
.top-in { flex-wrap: wrap; row-gap: .3rem; }
.top .logo { white-space: nowrap; }
/* スマホ：ロゴを1行目に、メニューを2行目以降に（メニューが増えても、ロゴが縦に割れないように） */
@media (max-width: 600px) {
    .top-in { gap: .2rem .25rem; padding: .6rem .7rem; }
    .top .logo { flex-basis: 100%; }
    .top a { padding: .3rem .55rem; }
}
.panel { background: #fff; border-radius: 14px; box-shadow: 0 2px 12px rgba(60,30,120,.1); padding: .9rem 1rem; margin: .7rem 0; }
.panel h2 { font-size: .92rem; color: #3b2a7a; margin-bottom: .5rem; }
.btn.sm { padding: .4rem .9rem; font-size: .82rem; }
.btn.warn { background: #fdecea; color: #a8321f; }
.hint { font-size: .78rem; color: #7a6a3a; background: #fff8e6; border-radius: 8px; padding: .45rem .7rem; line-height: 1.6; margin-top: .5rem; }
</style>
</head>
<body>
<div class="top"><div class="top-in">
    <span class="logo">雨雲はれる</span>
<?php if ($me): ?>
    <a href="index.php" class="<?= $active === 'home' ? 'on' : '' ?>">ホーム</a>
    <?php $un = app_unread_count(get_pdo(), (int)$me['applicant_id']); $ap = approach_pending_count(get_pdo(), (int)$me['applicant_id']);
          $mflow = matching_new_flow(get_pdo(), (int)$me['applicant_id']);   // スイッチ off・未移行・プール外のときは false（今までの表示のまま）
          if ($mflow) $ap += matching_invite_count(get_pdo(), $me); ?>
<?php if ($mflow && $me['gender'] === 'female'): ?>
    <a href="intro.php" class="<?= $active === 'intro' ? 'on' : '' ?>">今週の紹介</a>
<?php endif; ?>
    <a href="inbox.php" class="<?= $active === 'inbox' ? 'on' : '' ?>">届いた<?= $ap > 0 ? '<span class="dot">' . $ap . '</span>' : '' ?></a>
    <a href="matches.php" class="<?= $active === 'matches' ? 'on' : '' ?>">マッチ<?= $un > 0 ? '<span class="dot">' . $un . '</span>' : '' ?></a>
    <a href="growth.php" class="<?= $active === 'growth' ? 'on' : '' ?>">成長</a>
    <a href="settings.php" class="<?= $active === 'settings' ? 'on' : '' ?>">設定</a>
    <a href="logout.php">ログアウト</a>
<?php endif; ?>
</div></div>
<div class="main">
<?php
}

function app_foot(): void
{
    echo '<p style="text-align:center;font-size:.76rem;color:#999;margin:1.5rem 0 2rem"><a href="../privacy.php" style="color:#999">プライバシーポリシー</a> ／ <a href="../terms.php" style="color:#999">利用規約</a></p>' . "\n";
    echo "</div>\n</body>\n</html>\n";
}

function app_flash(): void
{
    if (!empty($_SESSION['app_flash'])) {
        $f = $_SESSION['app_flash'];
        unset($_SESSION['app_flash']);
        echo '<div class="flash' . ($f['ok'] ? '' : ' ng') . '">' . h($f['msg']) . '</div>';
    }
}

function app_set_flash(bool $ok, string $msg): void
{
    $_SESSION['app_flash'] = ['ok' => $ok, 'msg' => $msg];
}

// AIイチオシを作り直す（Gemini）。失敗しても既存の結果は消さない
function refresh_ai_picks(PDO $pdo, array $me): bool
{
    $mid = (int)$me['applicant_id'];
    $st = $pdo->prepare(
        'SELECT m.applicant_id AS id, a.nickname, m.age_range, m.area, m.bio, m.seeking
         FROM members m JOIN applicants a ON a.id = m.applicant_id
         WHERE a.gender <> :g AND m.applicant_id <> :me AND m.suspended = 0' . app_hidden_sql($pdo, $mid, 'm.applicant_id') . app_taken_sql($pdo, $mid, 'm.applicant_id') . '
         ORDER BY m.created_at DESC LIMIT 30'
    );
    $st->execute([':g' => $me['gender'], ':me' => $mid]);
    $cands = $st->fetchAll();
    if (!$cands) return false;

    $list = '';
    foreach ($cands as $c) {
        $list .= "ID {$c['id']}｜{$c['nickname']}｜{$c['age_range']}｜{$c['area']}\n"
              . '  自己紹介: ' . mb_substr((string)$c['bio'], 0, 200) . "\n"
              . '  望む相手: ' . mb_substr((string)$c['seeking'], 0, 120) . "\n";
    }
    $mine = "ニックネーム: {$me['nickname']}／{$me['age_range']}／{$me['area']}\n"
          . '自己紹介: ' . mb_substr((string)$me['bio'], 0, 300) . "\n"
          . '望む相手: ' . mb_substr((string)$me['seeking'], 0, 200);

    $system = <<<SYS
あなたは、マッチングアプリ「雨雲はれる」のAIカウンセラー「はれる」です。
会員の自己紹介と望む相手を読み、候補の中から、会話が弾みそうで相性が良さそうな相手を最大5人選び、JSONだけで出力します。
形式: {"picks":[{"id":候補のID(整数),"score":0〜100の整数,"reason":"二人の相性の良い点を、具体的に、やさしい口調で60字以内"}, ...]}
年代やエリアの近さだけでなく、価値観・性格・望む関係の噛み合いを重視してください。候補にないIDは出力しないでください。
SYS;
    $j = llm_json($system, [['role' => 'user', 'parts' => [['text' => "【会員】\n{$mine}\n\n【候補】\n{$list}"]]]], 2000);
    if (!$j || empty($j['picks']) || !is_array($j['picks'])) return false;

    $valid = array_column($cands, 'id');
    $rows = [];
    foreach ($j['picks'] as $p) {
        $tid = (int)($p['id'] ?? 0);
        if (!in_array($tid, $valid, true) || isset($rows[$tid])) continue;
        $rows[$tid] = [max(0, min(100, (int)($p['score'] ?? 0))), mb_substr(trim((string)($p['reason'] ?? '')), 0, 120)];
        if (count($rows) >= 5) break;
    }
    if (!$rows) return false;

    $pdo->prepare('DELETE FROM ai_picks WHERE member_id = :m')->execute([':m' => $mid]);
    $ins = $pdo->prepare('INSERT INTO ai_picks (member_id, target_id, score, reason) VALUES (:m, :t, :s, :r)');
    foreach ($rows as $tid => [$score, $reason]) {
        $ins->execute([':m' => $mid, ':t' => $tid, ':s' => $score, ':r' => $reason]);
    }
    return true;
}
