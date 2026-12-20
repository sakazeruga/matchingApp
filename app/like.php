<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
app_verify_csrf();

$tid = filter_input(INPUT_POST, 'to', FILTER_VALIDATE_INT);
if (!$tid || $tid === $mid) { header('Location: index.php'); exit; }

// マッチングの新しい流れの中では、「いいね」でマッチにならない（女性の「気になる」→男性の1通→女性の返信、の順だけ）。off のときは今までどおり
if (matching_new_flow($pdo, $mid)) {
    app_set_flash(false, 'いまは「いいね」ではなく、毎週の「今週の紹介」から選ぶ形です。');
    header('Location: index.php');
    exit;
}

// 相手は、登録済みの異性の会員だけ
$st = $pdo->prepare('SELECT 1 FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id = :id AND a.gender <> :g AND m.suspended = 0');
$st->execute([':id' => $tid, ':g' => $me['gender']]);
if (!$st->fetchColumn() || app_is_blocked($pdo, $mid, $tid)) { http_response_code(404); exit('会員が見つかりません。'); }

$ex = $pdo->prepare('SELECT COUNT(*) FROM likes WHERE from_id = :f AND to_id = :t');
$ex->execute([':f' => $mid, ':t' => $tid]);
$already = (int)$ex->fetchColumn() > 0;
// 新しいいいねは、最初のメッセージを送らない側（既定では女性）だけ。交際中はお休み
if (!$already && (approach_can_send($me) || member_partner($pdo, $mid) !== null || member_partner($pdo, $tid) !== null)) {
    app_set_flash(false, approach_can_send($me) ? '気になる方には、最初のメッセージを送ってみましょう。' : 'いまは、いいねを送れません（どちらかが交際中です）。');
    header('Location: profile.php?id=' . $tid);
    exit;
}
if ($already) {
    $pdo->prepare('DELETE FROM likes WHERE from_id = :f AND to_id = :t')->execute([':f' => $mid, ':t' => $tid]);
    app_set_flash(true, 'いいねを取り消しました。');
} else {
    $pdo->prepare('INSERT IGNORE INTO likes (from_id, to_id) VALUES (:f, :t)')->execute([':f' => $mid, ':t' => $tid]);
    if (app_is_match($pdo, $mid, $tid)) {
        app_set_flash(true, 'マッチが成立しました。メッセージを送ってみましょう。');
    } else {
        app_set_flash(true, 'いいねを送りました。');
    }
}
header('Location: profile.php?id=' . $tid);
exit;
