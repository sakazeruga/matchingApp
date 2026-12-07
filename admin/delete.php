<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/studion.php';

// 申請を完全に削除する（テスト送信やいたずらの申込を消すため）。
// applicants を消せば、ほとんどの表は ON DELETE CASCADE で一緒に消える。
// 外部キーが無い・CASCADE でない表だけ、先に手で消す。

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

verify_admin_csrf();

$id      = filter_input(INPUT_POST, 'applicant_id', FILTER_VALIDATE_INT);
$confirm = trim((string)($_POST['confirm_id'] ?? ''));

if (!$id) {
    http_response_code(400);
    exit('不正なリクエストです。');
}
if ($confirm !== (string)$id) {
    $_SESSION['flash'] = ['type' => 'error', 'message' => '確認用の申請IDが一致しないため、削除しませんでした。'];
    header('Location: detail.php?id=' . $id);
    exit;
}

$pdo = get_pdo();
$st = $pdo->prepare('SELECT nickname FROM applicants WHERE id = :id');
$st->execute([':id' => $id]);
$nickname = $st->fetchColumn();
if ($nickname === false) {
    $_SESSION['flash'] = ['type' => 'error', 'message' => "#{$id} は見つかりませんでした（すでに削除済みかもしれません）。"];
    header('Location: index.php');
    exit;
}

// スタディオンのアカウントは外部にあるので、先に消す（失敗したら DB も消さない）
$err = studion_delete($pdo, $id);
if ($err !== null) {
    error_log("admin delete [{$id}]: studion: {$err}");
    $_SESSION['flash'] = ['type' => 'error', 'message' => 'スタディオンのアカウントを消せなかったため、削除を中止しました。時間をおいてもう一度お試しください。'];
    header('Location: detail.php?id=' . $id);
    exit;
}

// 表が無い環境（未移行）でも止まらないように、表ごとに消す
function delete_if_table(PDO $pdo, string $sql, int $id): void
{
    try {
        $pdo->prepare($sql)->execute([':id' => $id]);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;   // 42S02 = 表が無い
    }
}

try {
    $pdo->beginTransaction();
    delete_if_table($pdo, 'DELETE FROM ai_verdicts WHERE applicant_id = :id', $id);
    delete_if_table($pdo, 'DELETE FROM assessment_scores WHERE applicant_id = :id', $id);
    delete_if_table($pdo, 'DELETE FROM peer_reviews WHERE target_id = :id', $id);
    $pdo->prepare('DELETE FROM applicants WHERE id = :id')->execute([':id' => $id]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("admin delete [{$id}]: " . $e->getMessage());
    $_SESSION['flash'] = ['type' => 'error', 'message' => '削除できませんでした。サーバーのエラーログを確認してください。'];
    header('Location: detail.php?id=' . $id);
    exit;
}

error_log("admin delete [{$id}]: deleted");
$_SESSION['flash'] = ['type' => 'success', 'message' => "#{$id} {$nickname} さんの申請を削除しました。"];
header('Location: index.php');
exit;
