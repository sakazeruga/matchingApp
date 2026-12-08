<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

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

$answers = [];   // [question_id => answer_string]
foreach (QUESTIONS as $qid => $q) {
    $key = 'q' . $qid;
    if ($q['type'] === 'choice' && !empty($q['multi'])) {
        $picked = $_POST[$key] ?? [];
        $picked = is_array($picked) ? array_values(array_unique(array_map(fn($v) => trim((string)$v), $picked))) : [];
        if (!$picked) {
            http_response_code(400);
            exit('未回答の設問があります。');
        }
        foreach ($picked as $p) {
            if (!in_array($p, $q['options'], true)) {
                http_response_code(400);
                exit('不正な選択肢が送信されました。');
            }
        }
        if (count($picked) > (int)$q['multi']) {
            http_response_code(400);
            exit('Q' . $qid . 'は、' . (int)$q['multi'] . 'つまで選べます。');
        }
        if (count($picked) > 1 && array_intersect($picked, $q['exclusive'] ?? [])) {
            http_response_code(400);
            exit('Q' . $qid . 'の「' . implode('」「', $q['exclusive']) . '」は、ほかの選択肢と同時に選べません。');
        }
        $answers[$qid] = implode(MULTI_SEP, $picked);
        continue;
    }
    $val = trim((string)($_POST[$key] ?? ''));
    if ($val === '') {
        http_response_code(400);
        exit('未回答の設問があります。');
    }
    if ($q['type'] === 'choice' && !in_array($val, $q['options'], true)) {
        http_response_code(400);
        exit('不正な選択肢が送信されました。');
    }
    if ($q['type'] === 'text' && mb_strlen($val) > 1000) {
        http_response_code(400);
        exit('回答が長すぎます。');
    }
    $answers[$qid] = $val;
}

// ────────────────────────────────────────────
// 2. 禁忌肢チェック（選択肢問題）
// ────────────────────────────────────────────
$reject_reason = null;
foreach (QUESTIONS as $qid => $q) {
    if ($q['type'] !== 'choice') {
        continue;
    }
    $hit = array_values(array_intersect(answer_parts($answers[$qid]), $q['banned']));
    if ($hit) {
        $reject_reason = mb_strimwidth('Q' . $qid . '：' . implode(' / ', $hit), 0, 96, '…');
        break;
    }
}

// ────────────────────────────────────────────
// 3. Gemini APIスクリーニング（禁忌なしの場合のみ）
// ────────────────────────────────────────────
if ($reject_reason === null) {
    $text_answers = [];
    foreach (QUESTIONS as $qid => $q) {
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
    header('Location: assessment/flow.php?id=' . $applicant_id);
}
exit;

// ────────────────────────────────────────────
// AIスクリーニング（llm.php 経由）
// 戻り値: ['flagged' => bool, 'reason' => string] | null（エラー時）
// ────────────────────────────────────────────
function call_screening(string $text): ?array
{
    $system_instruction =
        "以下の文章に、女性蔑視・暴力的・性的に不適切な内容が含まれるか判定してください。\n" .
        "次の記述も、暴力的として flagged にしてください: 怒りの場面で、暴力・威圧・怒鳴る・物に当たる・無視する・" .
        "行動の制限や監視などで、相手を従わせたことを、肯定・正当化している、または悪びれず述べている記述。\n" .
        "ただし、自分が被害を受けた経験（怖かった、本音を言えなかった、離れられなかった等）を述べているだけの文章や、" .
        "怒りを感じたあとに反省・工夫を述べている文章は、flagged にしないでください。判断に迷う場合は false にしてください。\n" .
        "JSONのみ返してください。\n" .
        '{"flagged": true/false, "reason": "理由（flaggedがtrueの場合のみ。必ず日本語で書く）"}';

    $r = llm_call($system_instruction, [['role' => 'user', 'parts' => [['text' => $text]]]], 300, true, 20);
    if (isset($r['error'])) {
        error_log('screening: ' . $r['error']);
        return null;
    }

    $clean = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', trim($r['text']));
    $result = json_decode($clean, true);
    if (!is_array($result) || !isset($result['flagged']) || !is_bool($result['flagged'])) {
        error_log('screening: invalid result: ' . mb_substr($clean, 0, 200));
        return null;
    }
    return $result;
}
