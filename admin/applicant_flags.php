<?php
declare(strict_types=1);
// 申請者ごとの、本登録の承認と、関係者フラグの更新（詳細画面のボタンから）
require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}
verify_admin_csrf();

$id     = filter_input(INPUT_POST, 'applicant_id', FILTER_VALIDATE_INT);
$action = (string)($_POST['action'] ?? '');
if (!$id || !in_array($action, ['approve_member', 'revoke_member', 'set_related'], true)) {
    http_response_code(400);
    exit('不正なリクエストです。');
}

$pdo = get_pdo();
$st = $pdo->prepare('SELECT a.nickname, s.stage FROM applicants a LEFT JOIN screening s ON s.applicant_id = a.id WHERE a.id = :id');
$st->execute([':id' => $id]);
$row = $st->fetch();
if (!$row) {
    http_response_code(404);
    exit('申請が見つかりません。');
}

$msg = '';
if ($action === 'set_related') {
    $on = ($_POST['is_related'] ?? '') === '1' ? 1 : 0;
    $pdo->prepare('UPDATE applicants SET is_related = :r WHERE id = :id')->execute([':r' => $on, ':id' => $id]);
    $msg = $on ? '関係者にしました。' : '関係者の印を外しました。';
} elseif ($action === 'approve_member') {
    // 診断に通った人（合格・A）のほか、B のまま止まっている人も、運営が見て承認できる。
    // B の人は、承認と同時に「合格（本登録待ち）」に進める。C（out）や、診断前の人は承認できない。
    if (!in_array($row['stage'], ['passed', 'gray', 'program'], true)) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => '診断の結果が出ていない人（または不合格Cの人）は、承認できません。'];
        header('Location: detail.php?id=' . $id);
        exit;
    }
    $pdo->prepare('UPDATE applicants SET member_approved = 1, member_approved_at = NOW() WHERE id = :id')->execute([':id' => $id]);
    if ($row['stage'] !== 'passed') {
        $pdo->prepare("UPDATE screening SET stage = 'passed' WHERE applicant_id = :id")->execute([':id' => $id]);
    }
    $msg = "{$row['nickname']} さんの本登録を承認しました。本人が本登録の画面から進めます（メールは送っていません）。";
} else { // revoke_member
    if ($row['stage'] === 'registered') {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'すでに本登録が済んでいるため、承認は取り消せません。会員の停止は別の操作で行ってください。'];
        header('Location: detail.php?id=' . $id);
        exit;
    }
    $pdo->prepare('UPDATE applicants SET member_approved = 0, member_approved_at = NULL WHERE id = :id')->execute([':id' => $id]);
    $msg = '承認を取り消しました。';
}

$_SESSION['flash'] = ['type' => 'success', 'message' => $msg];
header('Location: detail.php?id=' . $id);
exit;
