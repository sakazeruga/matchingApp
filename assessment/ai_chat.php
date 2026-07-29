<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/questions.php';

if (session_status() === PHP_SESSION_NONE) session_start();

$applicant_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$applicant_id) { header('Location: index.php'); exit; }

$pdo = get_pdo();

// 両アセスメントのスコアを取得（セッションIDの最大値＝最新分）
$stmt = $pdo->prepare(
    "SELECT sc.assessment_type, sc.category_code, sc.category_score,
            sc.total_score, sc.has_warning, sc.warning_details
     FROM assessment_scores sc
     WHERE sc.session_id IN (
         SELECT MAX(id) FROM assessment_sessions
         WHERE applicant_id = :aid
           AND status IN ('completed','flagged')
         GROUP BY assessment_type
     )"
);
$stmt->execute([':aid' => $applicant_id]);
$score_rows = $stmt->fetchAll();

if (empty($score_rows)) {
    header("Location: index.php?id={$applicant_id}");
    exit;
}

// スコアをタイプ別に整理
$scores = ['love_score' => [], 'cute_score' => []];
$totals = [];
$has_warning = false;
$warnings = [];

foreach ($score_rows as $row) {
    $t = $row['assessment_type'];
    $scores[$t][$row['category_code']] = (float)$row['category_score'];
    $totals[$t] = (float)$row['total_score'];
    if ($row['has_warning']) {
        $has_warning = true;
        $details = json_decode($row['warning_details'] ?? '[]', true);
        $warnings = array_merge($warnings, $details ?: []);
    }
}

$nickname_stmt = $pdo->prepare("SELECT nickname FROM applicants WHERE id = :id");
$nickname_stmt->execute([':id' => $applicant_id]);
$applicant = $nickname_stmt->fetch();
$nickname = $applicant['nickname'] ?? 'あなた';

// Gemini へ送るシステムプロンプト（雨雲はれるのペルソナ）
function build_system_prompt(string $nickname, array $scores, array $totals, bool $has_warning, array $warnings): string
{
    $love_total = round($totals['love_score'] ?? 0, 1);
    $cute_total = round($totals['cute_score'] ?? 0, 1);

    $love_cats = '';
    foreach (($scores['love_score'] ?? []) as $cat => $score) {
        $label = CATEGORY_LABELS[$cat] ?? $cat;
        $love_cats .= "  - {$label}（{$cat}）: " . round($score, 1) . "点\n";
    }

    $cute_cats = '';
    foreach (($scores['cute_score'] ?? []) as $cat => $score) {
        $label = CATEGORY_LABELS[$cat] ?? $cat;
        $cute_cats .= "  - {$label}（{$cat}）: " . round($score, 1) . "点\n";
    }

    $warning_text = '';
    if ($has_warning) {
        $warning_text = "\n【要注意フラグ】\n";
        foreach ($warnings as $w) {
            $warning_text .= "  - {$w['message']}\n";
        }
    }

    return <<<PROMPT
あなたは「雨雲はれる」という名のAIカウンセラーです。
マッチングアプリ「雨雲はれる」の審査AIとして、申請者と対話し、
自己申告スコアをもとに客観的な気づきを促す役割を持ちます。

【口調・キャラクター】
- 温かく、少し厳しい「本音で語る先輩」のような口調
- 的確な質問で相手の内省を深める
- 褒め過ぎず、批判し過ぎない。具体的なフィードバックを心がける
- 関西弁ではなく、標準語。敬語は使わずフレンドリーに
- 絵文字は使わない

【申請者情報】
名前：{$nickname}さん

【アセスメントスコア（0-100点）】
■ 恋愛偏差値: {$love_total}点
{$love_cats}
■ 可愛さ指数: {$cute_total}点
{$cute_cats}{$warning_text}

【あなたの役割】
1. まず挨拶し、スコアの全体的な印象を1〜2文で伝える
2. 最も特徴的なカテゴリについて質問して深掘りする
3. 会話を通じて、スコアには現れない人物像を引き出す
4. 最終的に「入会推奨 / 保留 / 非推奨」の判断を下す（3〜5往復後）
5. 判断理由を具体的に説明する

【制約】
- スコアの数値をそのまま羅列しない。解釈して話す
- 個人情報（メール等）を聞かない
- 1回の返答は200文字以内を目安に
PROMPT;
}

$system_prompt = build_system_prompt($nickname, $scores, $totals, $has_warning, $warnings);

// チャット履歴をセッションで管理
$chat_key = "ai_chat_{$applicant_id}";
if (!isset($_SESSION[$chat_key])) {
    $_SESSION[$chat_key] = [];
}

// AJAX リクエスト処理
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    $action   = $_POST['action'] ?? 'message';
    $user_msg = trim($_POST['message'] ?? '');

    // 初回挨拶
    if ($action === 'init') {
        if (!empty($_SESSION[$chat_key])) {
            // セッションにすでに履歴あり → そのまま返す
            $first = $_SESSION[$chat_key][0]['parts'][0]['text'] ?? '';
            echo json_encode(['reply' => $first]);
            exit;
        }
        $contents = [['role' => 'user', 'parts' => [['text' => 'はじめてください']]]];
    } else {
        // 通常メッセージ
        if ($user_msg === '' || mb_strlen($user_msg) > 500) {
            echo json_encode(['error' => 'invalid']);
            exit;
        }
        $_SESSION[$chat_key][] = ['role' => 'user', 'parts' => [['text' => $user_msg]]];
        $contents = $_SESSION[$chat_key];
    }

    $api_key = GEMINI_API_KEY;
    $url = "https://generativelanguage.googleapis.com/v1beta/models/gemini-1.5-flash:generateContent?key={$api_key}";

    $body = json_encode([
        'system_instruction' => ['parts' => [['text' => $system_prompt]]],
        'contents'           => $contents,
        'generationConfig'   => ['temperature' => 0.8, 'maxOutputTokens' => 300],
    ], JSON_UNESCAPED_UNICODE);

    $ctx = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => "Content-Type: application/json\r\n",
        'content' => $body,
        'timeout' => 20,
    ]]);

    $resp = @file_get_contents($url, false, $ctx);

    if ($resp === false) {
        error_log('ai_chat Gemini error: file_get_contents failed');
        echo json_encode(['error' => 'api_error', 'detail' => 'connection failed']);
        exit;
    }

    $data    = json_decode($resp, true);
    $ai_text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

    if ($ai_text === '') {
        $err_msg = $data['error']['message'] ?? json_encode($data);
        error_log('ai_chat Gemini empty: ' . $err_msg);
        echo json_encode(['error' => 'empty_response', 'detail' => $err_msg]);
        exit;
    }

    $_SESSION[$chat_key][] = ['role' => 'model', 'parts' => [['text' => $ai_text]]];
    echo json_encode(['reply' => $ai_text]);
    exit;
}

// セッション内の既存履歴を表示用に取得
$existing_history = $_SESSION[$chat_key];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>雨雲はれる | AI判定</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif;
            background: linear-gradient(135deg,#667eea 0%,#764ba2 100%);
            min-height: 100vh; display: flex; flex-direction: column;
            align-items: center; padding: 1.5rem 1rem 6rem;
        }
        .header {
            color: #fff; text-align: center; margin-bottom: 1.2rem;
        }
        .header h1 { font-size: 1.2rem; font-weight: bold; }
        .header p { font-size: .8rem; opacity: .8; margin-top: .2rem; }
        .score-bar {
            display: flex; gap: .8rem; justify-content: center;
            margin-bottom: 1.2rem;
        }
        .score-pill {
            background: rgba(255,255,255,.2); border-radius: 20px;
            padding: .3rem .9rem; font-size: .8rem; color: #fff;
        }
        .chat-wrap {
            background: #fff; border-radius: 16px; width: 100%; max-width: 640px;
            overflow: hidden; box-shadow: 0 8px 32px rgba(0,0,0,.2);
            display: flex; flex-direction: column;
        }
        .messages {
            padding: 1.2rem; display: flex; flex-direction: column;
            gap: .8rem; min-height: 380px; max-height: 60vh; overflow-y: auto;
        }
        .msg { display: flex; gap: .6rem; align-items: flex-start; }
        .msg.user { flex-direction: row-reverse; }
        .avatar {
            width: 36px; height: 36px; border-radius: 50%; flex-shrink: 0;
            background: linear-gradient(135deg,#667eea,#764ba2);
            display: flex; align-items: center; justify-content: center;
            font-size: 1rem; color: #fff;
        }
        .msg.user .avatar { background: #e8edf2; font-size: .75rem; color: #555; }
        .bubble {
            max-width: 78%; padding: .65rem .9rem; border-radius: 14px;
            font-size: .9rem; line-height: 1.6;
        }
        .msg.ai .bubble { background: #f4f6fb; border-radius: 0 14px 14px 14px; color: #333; }
        .msg.user .bubble {
            background: linear-gradient(135deg,#667eea,#764ba2);
            color: #fff; border-radius: 14px 0 14px 14px;
        }
        .typing { display: none; }
        .typing.show { display: flex; }
        .dot { width: 7px; height: 7px; border-radius: 50%; background: #aaa;
               animation: bounce .9s infinite; }
        .dot:nth-child(2) { animation-delay: .15s; }
        .dot:nth-child(3) { animation-delay: .3s; }
        @keyframes bounce { 0%,60%,100%{transform:translateY(0)} 30%{transform:translateY(-6px)} }
        .input-area {
            border-top: 1px solid #f0f0f0; padding: .8rem 1rem;
            display: flex; gap: .6rem;
        }
        .input-area textarea {
            flex: 1; border: 1px solid #ddd; border-radius: 10px;
            padding: .6rem .8rem; font-size: .9rem; resize: none;
            font-family: inherit; line-height: 1.5; max-height: 100px;
        }
        .input-area textarea:focus { outline: none; border-color: #667eea; }
        .btn-send {
            background: linear-gradient(135deg,#667eea,#764ba2);
            color: #fff; border: none; border-radius: 10px;
            padding: .6rem 1rem; cursor: pointer; font-size: .9rem;
            transition: opacity .15s; align-self: flex-end;
        }
        .btn-send:hover { opacity: .88; }
        .btn-send:disabled { opacity: .5; cursor: default; }
    </style>
</head>
<body>
<div class="header">
    <h1>雨雲はれる</h1>
    <p>AI審査カウンセラー</p>
</div>

<div class="score-bar">
    <span class="score-pill">恋愛偏差値 <?= round($totals['love_score'] ?? 0, 1) ?>点</span>
    <span class="score-pill">可愛さ指数 <?= round($totals['cute_score'] ?? 0, 1) ?>点</span>
    <?php if ($has_warning): ?>
    <span class="score-pill" style="background:rgba(231,76,60,.5);">要注意フラグあり</span>
    <?php endif; ?>
</div>

<div class="chat-wrap">
    <div class="messages" id="messages">
        <?php foreach ($existing_history as $entry): ?>
            <?php
            $role = $entry['role'] === 'model' ? 'ai' : 'user';
            $text = $entry['parts'][0]['text'] ?? '';
            ?>
            <div class="msg <?= $role ?>">
                <div class="avatar"><?= $role === 'ai' ? '☁' : 'You' ?></div>
                <div class="bubble"><?= nl2br(h($text)) ?></div>
            </div>
        <?php endforeach; ?>
        <div class="msg ai typing" id="typing">
            <div class="avatar">☁</div>
            <div class="bubble" style="padding:.65rem 1rem;">
                <div style="display:flex;gap:4px;align-items:center;">
                    <div class="dot"></div><div class="dot"></div><div class="dot"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="input-area">
        <textarea id="userInput" rows="1" placeholder="メッセージを入力…" disabled></textarea>
        <button class="btn-send" id="sendBtn" disabled>送信</button>
    </div>
</div>

<script>
const messages = document.getElementById('messages');
const input    = document.getElementById('userInput');
const sendBtn  = document.getElementById('sendBtn');
const typing   = document.getElementById('typing');
const pageUrl  = location.href.split('?')[0] + location.search;

function scrollBottom() { messages.scrollTop = messages.scrollHeight; }
scrollBottom();

function addMsg(role, text) {
    const div = document.createElement('div');
    div.className = 'msg ' + role;
    const avatar = role === 'ai' ? '☁' : 'You';
    div.innerHTML = `<div class="avatar">${avatar}</div>
        <div class="bubble">${text.replace(/</g,'&lt;').replace(/\n/g,'<br>')}</div>`;
    messages.insertBefore(div, typing);
    scrollBottom();
}

async function callApi(params) {
    const res  = await fetch(pageUrl, {
        method:  'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body:    new URLSearchParams(params).toString(),
    });
    if (!res.ok) throw new Error('HTTP ' + res.status);
    const data = await res.json();
    if (data.error) throw new Error(data.error + (data.detail ? ': ' + data.detail : ''));
    return data.reply;
}

async function init() {
    const hasHistory = <?= count($existing_history) > 0 ? 'true' : 'false' ?>;
    if (hasHistory) {
        input.disabled = false;
        sendBtn.disabled = false;
        input.focus();
        return;
    }
    typing.classList.add('show');
    scrollBottom();
    try {
        const reply = await callApi({action: 'init'});
        typing.classList.remove('show');
        addMsg('ai', reply);
    } catch (e) {
        typing.classList.remove('show');
        addMsg('ai', '（接続エラー: ' + e.message + '）');
    }
    input.disabled = false;
    sendBtn.disabled = false;
    input.focus();
}

async function send() {
    const text = input.value.trim();
    if (!text) return;
    input.value = '';
    input.style.height = '';
    sendBtn.disabled = true;
    input.disabled = true;

    addMsg('user', text);
    typing.classList.add('show');
    scrollBottom();

    try {
        const reply = await callApi({action: 'message', message: text});
        typing.classList.remove('show');
        addMsg('ai', reply);
    } catch (e) {
        typing.classList.remove('show');
        addMsg('ai', '（エラー: ' + e.message + '）');
    }
    sendBtn.disabled = false;
    input.disabled = false;
    input.focus();
}

sendBtn.addEventListener('click', send);
input.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); }
});
input.addEventListener('input', () => {
    input.style.height = '';
    input.style.height = Math.min(input.scrollHeight, 100) + 'px';
});

window.addEventListener('DOMContentLoaded', init);
</script>
</body>
</html>
