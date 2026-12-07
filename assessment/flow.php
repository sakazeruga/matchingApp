<?php
declare(strict_types=1);
require_once __DIR__ . '/flow_lib.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('申請IDが必要です。'); }
flow_require_applicant($id);

$pdo = get_pdo();

// デモIDだけ、進行状況をまるごとリセットできる
if (isset($_GET['reset']) && member_demo($id)) {
    foreach (['members', 'ai_reports', 'program_steps', 'screening', 'ai_verdicts'] as $t) {
        try {
            $pdo->prepare("DELETE FROM {$t} WHERE applicant_id = :id")->execute([':id' => $id]);
        } catch (Throwable $e) {
            error_log("reset {$t}: " . $e->getMessage());
        }
    }
    foreach (array_keys($_SESSION) as $k) {
        if (str_starts_with($k, "ai_chat_{$id}_") || str_starts_with($k, "ai_end_pending_{$id}_")) unset($_SESSION[$k]);
    }
    unset($_SESSION['member_id']);
    header('Location: flow.php?id=' . $id);
    exit;
}

$s = screening_get($pdo, $id);
$stage = $s['stage'];

if ($stage === 'assessment') {
    $advance = member_demo($id) !== null;
    if (!$advance) {
        $st = $pdo->prepare("SELECT assessment_type FROM assessment_sessions WHERE applicant_id = :id AND status IN ('completed','flagged')");
        $st->execute([':id' => $id]);
        $done = array_column($st->fetchAll(), 'assessment_type');
        $advance = in_array('love_score', $done, true) && in_array('cute_score', $done, true);
    }
    if ($advance) {
        screening_update($pdo, $id, ['stage' => 'dialog']);
        $stage = 'dialog';
    }
}

header('Location: ' . flow_url($stage, $id));
exit;
