<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
app_verify_csrf();

$tid    = filter_input(INPUT_POST, 'to', FILTER_VALIDATE_INT);
$action = (string)($_POST['action'] ?? '');
if (!$tid || $tid === $mid || !in_array($action, ['block', 'unblock'], true)) { header('Location: index.php'); exit; }

$ex = $pdo->prepare('SELECT 1 FROM members WHERE applicant_id = :id');
$ex->execute([':id' => $tid]);
if (!$ex->fetchColumn()) { header('Location: index.php'); exit; }

if ($action === 'block') {
    $pdo->prepare('INSERT IGNORE INTO blocks (blocker_id, blocked_id) VALUES (:a, :b)')->execute([':a' => $mid, ':b' => $tid]);
    app_set_flash(true, 'ブロックしました。おたがいに、一覧やメッセージに表示されません。');
    header('Location: index.php');
} else {
    $pdo->prepare('DELETE FROM blocks WHERE blocker_id = :a AND blocked_id = :b')->execute([':a' => $mid, ':b' => $tid]);
    app_set_flash(true, 'ブロックを解除しました。');
    header('Location: settings.php');
}
exit;
