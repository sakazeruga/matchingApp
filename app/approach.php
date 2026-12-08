<?php
declare(strict_types=1);
// 最初のメッセージの送信・返信（マッチ）・見送り
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: inbox.php'); exit; }
app_verify_csrf();

$action = (string)($_POST['action'] ?? '');

if ($action === 'send') {
    $tid  = (int)($_POST['to'] ?? 0);
    $body = trim((string)($_POST['body'] ?? ''));
    $back = 'profile.php?id=' . $tid;

    $st = $pdo->prepare('SELECT 1 FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id = :id AND a.gender <> :g AND m.suspended = 0');
    $st->execute([':id' => $tid, ':g' => $me['gender']]);
    if (!$tid || $tid === $mid || !$st->fetchColumn() || app_is_blocked($pdo, $mid, $tid)) {
        http_response_code(404);
        exit('会員が見つかりません。');
    }
    $err = null;
    if (!approach_can_send($me)) {
        $err = '最初のメッセージは、お相手から届くのを待ちましょう。気になる方には「いいね」で気持ちを伝えられます。';
    } elseif (member_partner($pdo, $mid) !== null) {
        $err = '交際中のため、新しい方にはメッセージを送れません。';
    } elseif (member_partner($pdo, $tid) !== null) {
        $err = 'この方は、いまは新しいメッセージを受け付けていません。';
    } elseif (app_is_match($pdo, $mid, $tid)) {
        header('Location: chat.php?with=' . $tid);
        exit;
    } elseif (approach_between($pdo, $mid, $tid)) {
        $err = 'この方には、すでに最初のメッセージを送っています。';
    } elseif (mb_strlen($body) < APPROACH_MIN_CHARS) {
        $err = '最初のメッセージは、' . APPROACH_MIN_CHARS . '文字以上で書いてください。お相手のプロフィールで気になったことに触れると、返事をもらいやすくなります。';
    } elseif (mb_strlen($body) > APPROACH_MAX_CHARS) {
        $err = '最初のメッセージは、' . APPROACH_MAX_CHARS . '文字以内にしてください。';
    } elseif (approach_sent_today($pdo, $mid) >= APPROACH_DAILY_MAX) {
        $err = '最初のメッセージは、1日に' . APPROACH_DAILY_MAX . '人までです。また明日、送ってみてください。';
    }
    if ($err !== null) {
        $_SESSION['approach_draft'][$tid] = $body;
        app_set_flash(false, $err);
        header('Location: ' . $back);
        exit;
    }
    $pdo->prepare('INSERT IGNORE INTO approaches (from_id, to_id, body) VALUES (:f, :t, :b)')->execute([':f' => $mid, ':t' => $tid, ':b' => $body]);
    unset($_SESSION['approach_draft'][$tid]);
    app_set_flash(true, 'メッセージを送りました。お相手が返信すると、マッチが成立します。');
    header('Location: ' . $back);
    exit;
}

if ($action === 'accept' || $action === 'decline') {
    $aid = (int)($_POST['id'] ?? 0);
    $st  = $pdo->prepare("SELECT * FROM approaches WHERE id = :id AND to_id = :me AND status = 'pending'");
    $st->execute([':id' => $aid, ':me' => $mid]);
    $ap = $st->fetch();
    if (!$ap) {
        app_set_flash(false, 'このメッセージは、すでに対応済みか、見つかりませんでした。');
        header('Location: inbox.php');
        exit;
    }
    $from = (int)$ap['from_id'];

    if ($action === 'decline') {
        $pdo->prepare("UPDATE approaches SET status = 'declined', decided_at = NOW() WHERE id = :id")->execute([':id' => $aid]);
        app_set_flash(true, '見送りました。お相手には「今回はご縁がありませんでした」とだけ伝わります。');
        header('Location: inbox.php');
        exit;
    }

    $reply = trim((string)($_POST['reply'] ?? ''));
    if ($reply === '' || mb_strlen($reply) > 1000) {
        app_set_flash(false, '返信のメッセージを書いてください（1000文字以内）。');
        header('Location: inbox.php#ap' . $aid);
        exit;
    }
    $sus = $pdo->prepare('SELECT suspended FROM members WHERE applicant_id = :f');
    $sus->execute([':f' => $from]);
    if (app_is_blocked($pdo, $mid, $from) || member_partner($pdo, $mid) !== null || member_partner($pdo, $from) !== null || (int)$sus->fetchColumn() !== 0) {
        app_set_flash(false, 'いまは、この方とマッチできません。');
        header('Location: inbox.php');
        exit;
    }
    if (!approach_accept($pdo, $ap, $reply)) {
        header('Location: chat.php?with=' . $from);
        exit;
    }
    app_set_flash(true, 'マッチが成立しました。ここから、ふたりでやり取りできます。');
    header('Location: chat.php?with=' . $from);
    exit;
}

header('Location: inbox.php');
exit;
