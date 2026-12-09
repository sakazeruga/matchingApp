<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/screening_ai.php';

// POST のみ受け付ける
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

// セッション開始（レート制限・CSRF 両方に必要）
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// レート制限（CSRF トークン消費前にチェック）。管理者のテスト用ニックネームは対象外
if (!is_debug_nick(trim((string)($_POST['nickname'] ?? '')))) {
    enforce_rate_limit();
}

// CSRF 検証
verify_csrf();

// ────────────────────────────────────────────
// 1. 入力値の取得・バリデーション
// ────────────────────────────────────────────
$nickname = trim($_POST['nickname'] ?? '');
if ($nickname === '' || mb_strlen($nickname) > 50) {
    http_response_code(400);
    exit('ニックネームが不正です。');
}

$email = trim($_POST['email'] ?? '');
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
    http_response_code(400);
    exit('メールアドレスが不正です。');
}

$gender = $_POST['gender'] ?? '';
if (!in_array($gender, ['male', 'female'], true)) {
    http_response_code(400);
    exit('性別が選択されていません。');
}

// 仮登録では軽い質問だけ聞く（重い質問は assessment/more.php で）
$first = questions_first();
$answers = collect_answers($first, $_POST);
if (is_string($answers)) {
    http_response_code(400);
    exit($answers);
}

// ────────────────────────────────────────────
// 2. 禁忌肢チェック（選択肢問題）
// ────────────────────────────────────────────
$reject_reason = banned_reason($first, $answers);

// ────────────────────────────────────────────
// 3. Gemini APIスクリーニング（禁忌なしの場合のみ）
// ────────────────────────────────────────────
if ($reject_reason === null) {
    $text_answers = [];
    foreach ($first as $qid => $q) {
        if ($q['type'] === 'text') {
            $text_answers[] = 'Q' . $qid . '「' . $q['text'] . '」' . "\n" . $answers[$qid];
        }
    }
    $combined_text = implode("\n\n", $text_answers);

    $gemini_result = call_screening($combined_text);
    if ($gemini_result === null) {
        // API エラー時は安全側に倒して pending とし、人間審査に委ねる
        error_log('screening: response was null');
    } elseif ($gemini_result['flagged'] === true) {
        $reject_reason = 'AI審査：' . mb_strimwidth($gemini_result['reason'] ?? '', 0, 80, '…');
    }
}

// ────────────────────────────────────────────
// 4. DB 保存（トランザクション）
// ────────────────────────────────────────────
$pdo = get_pdo();

try {
    $pdo->beginTransaction();

    // applicants
    $stmt = $pdo->prepare(
        'INSERT INTO applicants (nickname, email, gender, submitted_at) VALUES (:nickname, :email, :gender, NOW())'
    );
    $stmt->execute([':nickname' => $nickname, ':email' => $email, ':gender' => $gender]);
    $applicant_id = (int)$pdo->lastInsertId();

    // responses
    $stmt = $pdo->prepare(
        'INSERT INTO responses (applicant_id, question_id, answer) VALUES (:aid, :qid, :ans)'
    );
    foreach ($answers as $qid => $ans) {
        $stmt->execute([
            ':aid' => $applicant_id,
            ':qid' => $qid,
            ':ans' => $ans,
        ]);
    }

    // results
    $status = ($reject_reason === null) ? 'pending' : 'rejected';
    $stmt = $pdo->prepare(
        'INSERT INTO results (applicant_id, status, reject_reason, created_at)
         VALUES (:aid, :status, :reason, NOW())'
    );
    $stmt->execute([
        ':aid'    => $applicant_id,
        ':status' => $status,
        ':reason' => $reject_reason,
    ]);

    $pdo->commit();

    // 管理者への新規申請通知
    if (MAIL_ADMIN !== '') {
        require_once __DIR__ . '/mailer.php';
        mail_notify_admin($nickname, $email, $status);
    }
} catch (Throwable $e) {
    $pdo->rollBack();
    error_log('DB error: ' . $e->getMessage());
    http_response_code(500);
    exit('サーバーエラーが発生しました。しばらくしてから再度お試しください。');
}

// ────────────────────────────────────────────
// 5. リダイレクト
// ────────────────────────────────────────────
if ($status === 'rejected') {
    header('Location: rejected.php');
} else {
    session_regenerate_id(true);
    $_SESSION['applicant_id'] = $applicant_id;
    header('Location: assessment/more.php?id=' . $applicant_id);
}
exit;
