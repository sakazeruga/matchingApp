<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/screening_ai.php';
require_once __DIR__ . '/consent_lib.php';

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

// 入力に問題があるとき：何も保存せず、メッセージを付けて入力画面に戻す
function signup_back(string $msg): never
{
    $_SESSION['signup_error'] = $msg;
    header('Location: index.php');
    exit;
}

// ────────────────────────────────────────────
// 0. 招待コード（合言葉）と同意の確認（ここを通らなければ、何も保存しない）
// ────────────────────────────────────────────
$invite_code_id = null;
if (!is_debug_nick(trim((string)($_POST['nickname'] ?? '')))) {   // 管理者のテスト用ニックネームは、合言葉なしで試せる
    // 全角の英数字は半角にそろえ、前後の空白を取る（大文字小文字は DB 側で区別しない）
    $code = trim(mb_convert_kana((string)($_POST['invite_code'] ?? ''), 'as'));
    if ($code === '' || mb_strlen($code) > 64) {
        signup_back('合言葉を入力してください。ご紹介を受けた方だけが、お申し込みいただけます。');
    }
    // 総当たりの防止：同じIPから、1時間に10回まちがえたら、1時間は受け付けない
    $ip_hash = hash('sha256', client_ip());
    $apdo = get_pdo();
    $apdo->exec("DELETE FROM invite_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY");
    $ac = $apdo->prepare("SELECT COUNT(*) FROM invite_attempts WHERE ip_hash = :h AND attempted_at > NOW() - INTERVAL 1 HOUR");
    $ac->execute([':h' => $ip_hash]);
    if ((int)$ac->fetchColumn() >= 10) {
        http_response_code(429);
        exit('合言葉のまちがいが続いたため、しばらく受け付けられません。1時間ほどしてから、もう一度お試しください。');
    }
    $cs = $apdo->prepare('SELECT id FROM invite_codes WHERE code = :c AND active = 1 LIMIT 1');
    $cs->execute([':c' => $code]);
    $found = $cs->fetchColumn();
    if ($found === false) {
        $apdo->prepare('INSERT INTO invite_attempts (ip_hash) VALUES (:h)')->execute([':h' => $ip_hash]);
        signup_back('合言葉が違うか、使えなくなっています。お知らせした合言葉をもう一度ご確認ください。');
    }
    $invite_code_id = (int)$found;
}
if (!consent_all_posted($_POST)) {
    signup_back('同意の4つの項目すべてにチェックが必要です。同意いただけない場合は、お申し込みいただけません。');
}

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
        'INSERT INTO applicants (nickname, email, gender, invite_code_id, submitted_at) VALUES (:nickname, :email, :gender, :ic, NOW())'
    );
    $stmt->execute([':nickname' => $nickname, ':email' => $email, ':gender' => $gender, ':ic' => $invite_code_id]);
    $applicant_id = (int)$pdo->lastInsertId();

    // 同意の記録（版と日時）と、招待コードの使用回数
    consent_record($pdo, $applicant_id);
    if ($invite_code_id !== null) {
        $pdo->prepare('UPDATE invite_codes SET used_count = used_count + 1 WHERE id = :id')->execute([':id' => $invite_code_id]);
    }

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
