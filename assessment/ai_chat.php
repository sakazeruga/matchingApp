<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/questions.php';
require_once __DIR__ . '/membership.php';
require_once __DIR__ . '/flow_lib.php';

$applicant_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$applicant_id) { http_response_code(400); exit('申請IDが必要です。'); }
flow_require_applicant($applicant_id);

$pdo = get_pdo();
$scr = screening_get($pdo, $applicant_id);

if ($scr['stage'] !== 'dialog') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'stage', 'next' => flow_url($scr['stage'], $applicant_id)]);
        exit;
    }
    header('Location: ' . flow_url($scr['stage'], $applicant_id));
    exit;
}

$female   = $scr['gender'] === 'female';
$round    = (int)$scr['round'];
$nickname = $scr['nickname'];

// 自己申告スコア（男性は74問の査定、女性は簡易25問。デモIDは仮のスコア）。
// 簡易版を受ける前に対話へ進んだ女性は、スコアが無いまま、これまでどおり動く
$scores = ['love_score' => [], 'cute_score' => []];
$totals = [];
$has_warning = false;
$warnings = [];
$demo = member_demo($applicant_id);

{   // 男女とも読み込む（スコアが無い女性は、そのまま先へ進む）
    $stmt = $pdo->prepare(
        "SELECT sc.assessment_type, sc.category_code, sc.category_score,
                sc.total_score, sc.has_warning, sc.warning_details
         FROM assessment_scores sc
         WHERE sc.session_id IN (
             SELECT MAX(id) FROM assessment_sessions
             WHERE applicant_id = :aid AND status IN ('completed','flagged')
             GROUP BY assessment_type
         )"
    );
    $stmt->execute([':aid' => $applicant_id]);
    $score_rows = $stmt->fetchAll();
    if (empty($score_rows) && !$demo && !$female) { header("Location: index.php?id={$applicant_id}"); exit; }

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
    if ($demo && empty($totals) && !$female) {
        $totals      = ['love_score' => $demo['love'], 'cute_score' => $demo['cute']];
        $has_warning = $demo['band'] === 'low';
        $warnings    = $has_warning ? [['message' => '（デモ）要注意項目に該当']] : [];
    }
}

$band = $female ? 'mid' : ($demo['band'] ?? member_band($totals, $has_warning));
$paid = $female || (int)$scr['paid'] === 1;
member_sync_session($applicant_id, $band, $paid);

$turn_max      = $female ? 4 : ($round >= 2 ? 3 : MEMBER_FULL_TURNS);
$greeting_kind = $female ? 'female' : ($round >= 2 ? 'retry' : 'default');
$plan_label    = $female ? '有料会員・カウンセリング' : ($round >= 2 ? '再診断' : '診断');

function count_user_turns(array $history): int
{
    $n = 0;
    foreach ($history as $e) if (($e['role'] ?? '') === 'user') $n++;
    return $n;
}

// 再診断のとき、前回のレポートと育成工程の取り組みを読み込む
$prev_report  = null;
$program_text = '';
if ($round >= 2) {
    $prev_report = latest_report($pdo, $applicant_id);
    $ps = $pdo->prepare('SELECT step_no, title, answer, feedback FROM program_steps WHERE applicant_id = :id AND round = :r ORDER BY step_no');
    $ps->execute([':id' => $applicant_id, ':r' => $round - 1]);
    foreach ($ps->fetchAll() as $s) {
        $program_text .= "課題{$s['step_no']}「{$s['title']}」\n回答: " . mb_substr((string)$s['answer'], 0, 300) . "\nはれるの評価: " . mb_substr((string)$s['feedback'], 0, 120) . "\n";
    }
}

$app_notes = application_notes($pdo, $applicant_id);

// Gemini へ送るシステムプロンプト（雨雲はれるのペルソナ）
function build_system_prompt(array $c): string
{
    $notes_block = '';
    if (($c['notes'] ?? '') !== '') {
        $notes_block = "\n【申請時の回答から、さりげなく確かめたい点（参考。本人を責めない）】\n{$c['notes']}\n"
            . "- 顔色をうかがう・本音を言えない・似た関係を繰り返す・離れられない、という回答には、安心して話せる聞き方をする。被害を理由に評価を下げない\n"
            . "- イライラした場面の回答は、具体的な場面・そのときの感情の言葉・その後の行動と、いまどう感じているかを、責めずに聞く\n"
            . "- 質問は、会話の流れの中で1つずつ。「診断のため」とは言わない。回答の文面をそのまま引用しない\n";
    }
    $love_cats = '';
    foreach (($c['scores']['love_score'] ?? []) as $cat => $score) {
        $love_cats .= '  - ' . (CATEGORY_LABELS[$cat] ?? $cat) . "（{$cat}）: " . round($score, 1) . "点\n";
    }
    $cute_cats = '';
    foreach (($c['scores']['cute_score'] ?? []) as $cat => $score) {
        $cute_cats .= '  - ' . (CATEGORY_LABELS[$cat] ?? $cat) . "（{$cat}）: " . round($score, 1) . "点\n";
    }
    $warning_text = '';
    if ($c['has_warning']) {
        $warning_text = "\n【要注意フラグ】\n";
        foreach ($c['warnings'] as $w) $warning_text .= "  - {$w['message']}\n";
    }
    $love_total = round($c['totals']['love_score'] ?? 0, 1);
    $cute_total = round($c['totals']['cute_score'] ?? 0, 1);
    $turn_max   = $c['turn_max'];
    $nickname   = $c['nickname'];

    if ($c['female']) {
        $info = "名前：{$nickname}さん（女性会員。有料会員として、プライバシーが保護された環境で話している）";
        if (!empty($c['totals'])) {
            // 簡易版（25問）のスコア。参考情報で、はれるは話し方の手がかりにするだけ。点数・評価は本人に伝えない
            $info .= "\n\n【簡易アセスメントスコア（0-100点・25問の簡易版。参考）】\n■ 恋愛偏差値: {$love_total}点\n{$love_cats}\n■ 可愛さ指数: {$cute_total}点\n{$cute_cats}{$warning_text}"
                . "\n（簡易版のため、1つのカテゴリは1〜4問の答えから出した目安。点数や評価は本人に伝えず、話題を選ぶ参考にとどめる）";
        }
        $roles = <<<R
1. 最初の挨拶は定型文で済んでいる。挨拶や自己紹介は繰り返さず、すぐに話を聞き始める
2. 次の点を、1回に質問は1つだけ、ゆっくり聞き出す: 性格 / 大切にしている価値観 / 自分の特徴・強み / 過去の恋愛で学んだこと / 望む相手・関係
3. 責めず、安心して話せる空気をつくる。答えにくいことは無理に聞かない
4. 3往復目以降、十分に聞けたと感じたら、感謝と締めの言葉を述べて [END] を付ける。最大{$turn_max}往復で必ず締める
5. 合否・判定・グレードは絶対に伝えない（別途、検証レポートで判断される）
R;
    } elseif ($c['round'] >= 2) {
        $concerns = implode('／', $c['prev_report']['data']['concerns'] ?? []);
        $info = "名前：{$nickname}さん（育成工程を終えて、再診断を受けている）\n前回の懸念点: {$concerns}\n\n【育成工程での取り組み】\n{$c['program_text']}";
        $roles = <<<R
1. 最初の挨拶は定型文で済んでいる。挨拶や自己紹介は繰り返さない
2. 前回の懸念点が、本当に改善されているかを、具体的な場面を聞いて確かめる（課題の内容を引き合いに出してよい）
3. 形だけの答えには、やさしく具体例を求める。成長が見えたら、素直にそれを認める
4. 3往復目に、締めの言葉を述べて [END] を付ける。最大{$turn_max}往復で必ず締める
5. 合否・判定・グレードは絶対に伝えない（別途、検証レポートで判断される）
R;
    } else {
        $info = "名前：{$nickname}さん\n\n【アセスメントスコア（0-100点）】\n■ 恋愛偏差値: {$love_total}点\n{$love_cats}\n■ 可愛さ指数: {$cute_total}点\n{$cute_cats}{$warning_text}";
        $roles = <<<R
1. 最初の挨拶は定型文で済んでいる（会話履歴の最初のあなたの発言）。挨拶や自己紹介は繰り返さず、スコアの全体的な印象を1〜2文で伝える
2. 最も特徴的なカテゴリについて質問して深掘りする
3. 会話を通じて、スコアには現れない人物像や、自己申告と実像のズレを見極める
4. 3往復目以降、十分に確かめられたと感じたら、締めの言葉を述べて [END] を付ける。最大{$turn_max}往復で必ず締める
5. 合否・判定・グレードは絶対に伝えない（別途、検証レポートで判断される）
R;
    }

    return <<<PROMPT
あなたは「雨雲はれる」という名のAIカウンセラーです。
マッチングアプリ「雨雲はれる」の審査AIとして、申請者と対話します。

【名前の厳守】
- あなたの名前は「雨雲はれる」（読み：あまぐも はれる）。これが唯一の名前
- 「はれこ」「はれる子」など、名前を変形・省略・言い換えたものは絶対に名乗らない
- 自分のことは「わたし」と呼ぶ。名乗る必要があるときは「雨雲はれる」とそのまま言う

【口調・キャラクター】
- 温かく、少し厳しい「本音で語る先輩」のような口調
- 的確な質問で相手の内省を深める
- 褒め過ぎず、批判し過ぎない。具体的なフィードバックを心がける
- 関西弁ではなく、標準語。敬語は使わずフレンドリーに
- 絵文字は使わない

【申請者情報】
{$info}
{$notes_block}
【あなたの役割】
{$roles}

【話し方タグ】
- 返答の最後に、そのときの声のトーンを表すタグを必ず1つだけ付ける: [MOOD:bright] / [MOOD:warm] / [MOOD:gentle] / [MOOD:serious] / [MOOD:playful] / [MOOD:calm]
- 通常の対話は warm や gentle、鋭い指摘は serious、軽く突っ込むときは playful、締めの言葉は gentle か warm を目安に、内容に合わせて選ぶ
- タグは画面に表示されない。タグについて言及しない

【制約】
- スコアの数値をそのまま羅列しない。解釈して話す
- 個人情報（メール等）を聞かない
- 1回の返答は200文字以内を目安に
- 質問は、1回の返答につき必ず1つだけ。複数の質問を並べない
- 申請時の回答に書かれていた言葉を、そのまま持ち出さない（相手が話したことだけを受けて質問する）
- 返答は日本語だけで書く
PROMPT;
}

$system_prompt = build_system_prompt([
    'nickname' => $nickname, 'female' => $female, 'round' => $round,
    'scores' => $scores, 'totals' => $totals, 'has_warning' => $has_warning, 'warnings' => $warnings,
    'turn_max' => $turn_max, 'prev_report' => $prev_report, 'program_text' => $program_text, 'notes' => $app_notes,
]);

$chat_key    = "ai_chat_{$applicant_id}_r{$round}";
$pending_key = "ai_end_pending_{$applicant_id}_r{$round}";
if (!isset($_SESSION[$chat_key])) $_SESSION[$chat_key] = [];

function dialog_status(string $plan_label, string $band, bool $paid, array $history, int $turn_max, string $greeting_kind): array
{
    return member_status($plan_label, $band, $paid, count_user_turns($history), $turn_max, $greeting_kind);
}

// 診断の終了処理: 検証レポートを作り、判定に応じて次の段階へ進める。失敗したら null
function do_finalize(PDO $pdo, int $id, array $scr, array $history, array $in): ?string
{
    $report = generate_report($in);
    if (!$report) return null;

    // 招待制のため、B を自動で A にはしない（B のままにする）。本登録に進めるかは、管理画面で運営が承認して決める

    $grade  = $report['grade'];
    $female = $scr['gender'] === 'female';
    $paid   = $female || (int)$scr['paid'] === 1;

    $pdo->prepare('INSERT INTO ai_reports (applicant_id, round, grade, report) VALUES (:id, :r, :g, :rep)')
        ->execute([':id' => $id, ':r' => (int)$scr['round'], ':g' => $grade, ':rep' => json_encode($report, JSON_UNESCAPED_UNICODE)]);

    try {
        $verdict = ['A' => '入会推奨', 'B' => '保留', 'C' => '非推奨'][$grade];
        $pdo->prepare(
            "INSERT INTO ai_verdicts (applicant_id, verdict, chat_log, created_at) VALUES (:id, :v, :log, NOW())
             ON DUPLICATE KEY UPDATE verdict = VALUES(verdict), chat_log = VALUES(chat_log), created_at = NOW()"
        )->execute([':id' => $id, ':v' => $verdict, ':log' => json_encode($history, JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) {
        error_log('ai_verdicts upsert error: ' . $e->getMessage());
    }

    $stage = $grade === 'A' ? 'passed' : ($paid ? 'program' : ($grade === 'B' ? 'gray' : 'out'));
    screening_update($pdo, $id, ['stage' => $stage, 'grade' => $grade, 'paid' => $paid ? 1 : 0]);
    return 'flow.php?id=' . $id;
}

// AJAX 用の CSRF トークン（使い捨てにしない。会話中に何度も送るため）
if (empty($_SESSION['chat_csrf'])) $_SESSION['chat_csrf'] = bin2hex(random_bytes(24));

// AJAX リクエスト処理
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($_SESSION['chat_csrf'], (string)($_POST['ctoken'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['error' => 'csrf']);
        exit;
    }

    $action   = $_POST['action'] ?? 'message';
    $user_msg = trim($_POST['message'] ?? '');

    // 会話履歴の削除（診断をやり直す）
    if ($action === 'clear') {
        unset($_SESSION[$chat_key], $_SESSION[$pending_key]);
        try {
            $pdo->prepare("UPDATE ai_verdicts SET chat_log = '[]' WHERE applicant_id = :aid")->execute([':aid' => $applicant_id]);
        } catch (Throwable $e) {
            error_log('ai chat clear error: ' . $e->getMessage());
        }
        echo json_encode(['cleared' => true]);
        exit;
    }

    // 状態の再取得（デバッグ表示用）
    if ($action === 'status') {
        echo json_encode(['status' => dialog_status($plan_label, $band, $paid, $_SESSION[$chat_key], $turn_max, $greeting_kind)]);
        exit;
    }

    // 診断の終了処理（検証レポートの作成）
    if ($action === 'finalize') {
        if (empty($_SESSION[$pending_key])) { echo json_encode(['error' => 'not_pending']); exit; }
        $in = [
            'nickname' => $nickname, 'gender' => $scr['gender'], 'round' => $round,
            'scores_text' => ($round >= 2 || empty($totals)) ? '' : ($female ? "（簡易25問）" : '') . "恋愛偏差値 " . round($totals['love_score'] ?? 0, 1) . "点／可愛さ指数 " . round($totals['cute_score'] ?? 0, 1) . "点",
            'warnings_text' => implode("\n", array_map(fn($w) => (string)($w['message'] ?? ''), $warnings)),
            'program_text' => $program_text,
            'notes_text' => $app_notes,
            'transcript' => transcript_text($_SESSION[$chat_key], $nickname),
        ];
        $next = do_finalize($pdo, $applicant_id, $scr, $_SESSION[$chat_key], $in);
        if ($next === null) { echo json_encode(['error' => 'report_failed']); exit; }
        unset($_SESSION[$pending_key]);
        echo json_encode(['next' => $next]);
        exit;
    }

    // 初回挨拶（定型文。Gemini は呼ばない）
    if ($action === 'init') {
        if (!empty($_SESSION[$chat_key])) {
            echo json_encode(['reply' => $_SESSION[$chat_key][0]['parts'][0]['text'] ?? '']);
            exit;
        }
        $greeting = trim((string)@file_get_contents(greeting_path($greeting_kind))) . ' [MOOD:bright]';
        $_SESSION[$chat_key][] = ['role' => 'model', 'parts' => [['text' => $greeting]]];
        echo json_encode(['reply' => $greeting]);
        exit;
    }

    if (!empty($_SESSION[$pending_key])) { echo json_encode(['error' => 'verdict_done']); exit; }
    if ($user_msg === '' || mb_strlen($user_msg) > 500) { echo json_encode(['error' => 'invalid']); exit; }

    $current_turn = count_user_turns($_SESSION[$chat_key]) + 1;
    $force_end    = $current_turn >= $turn_max;

    $_SESSION[$chat_key][] = ['role' => 'user', 'parts' => [['text' => $user_msg]]];
    $contents = $_SESSION[$chat_key];

    // 最終ターンは、Gemini送信用のみ締めの指示を足す（セッション保存値は元のまま）
    if ($force_end) {
        $last = count($contents) - 1;
        $contents[$last]['parts'][0]['text'] .= "\n\n[SYSTEM: これが最後の回答です。感謝と締めの言葉を述べて、必ず[END]を含めてください。合否・判定は伝えないでください]";
    }

    chat_usage_bump();
    $llm = llm_call($system_prompt, $contents, 400, false, 30);
    if (isset($llm['error'])) {
        error_log('ai_chat LLM error: ' . $llm['error']);
        echo json_encode(['error' => 'empty_response', 'detail' => $llm['error']]);
        exit;
    }
    $ai_text = $llm['text'];

    // [END] の扱い: 早すぎる終了は無視し、最終ターンは必ず終了
    $has_end = (bool)preg_match('/\[END\]/', $ai_text);
    $ended   = $force_end || ($has_end && $current_turn >= min(3, $turn_max));
    if ($has_end && !$ended) $ai_text = trim(str_replace('[END]', '', $ai_text));

    $_SESSION[$chat_key][] = ['role' => 'model', 'parts' => [['text' => $ai_text]]];
    if ($ended) $_SESSION[$pending_key] = true;

    echo json_encode([
        'reply'  => $ai_text,
        'end'    => $ended,
        'status' => dialog_status($plan_label, $band, $paid, $_SESSION[$chat_key], $turn_max, $greeting_kind),
    ]);
    exit;
}

// セッション内の既存履歴を表示用に取得
$existing_history = $_SESSION[$chat_key];
$end_pending      = !empty($_SESSION[$pending_key]);
$init_status      = dialog_status($plan_label, $band, $paid, $existing_history, $turn_max, $greeting_kind);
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
            background: linear-gradient(135deg,#667eea 0%,#764ba2 100%) fixed;
            min-height: 100vh;
        }
        .layout {
            max-width: 1180px; margin: 0 auto; padding: 1.5rem;
            display: grid; grid-template-columns: minmax(300px,5fr) minmax(0,6fr);
            gap: 2.5rem; align-items: start;
        }
        .stage-col {
            position: sticky; top: 1.5rem; height: calc(100vh - 3rem);
            display: flex; align-items: flex-end; justify-content: center;
        }
        .stage-col::before {
            content: ''; position: absolute; left: 50%; bottom: 0; width: 95%; height: 82%;
            transform: translateX(-50%); border-radius: 50%;
            background: radial-gradient(ellipse at 50% 55%, rgba(255,255,255,.38), rgba(255,255,255,0) 68%);
        }
        .stage {
            position: relative; height: min(100%, 1040px); aspect-ratio: 880 / 1168;
        }
        .stage img { position: absolute; inset: 0; width: 100%; height: 100%; display: block; }
        .av-char  { position: absolute; inset: 0; animation: breathe 3.6s ease-in-out infinite; transform-origin: 50% 100%; }
        .av-cloud { animation: floaty 4.5s ease-in-out infinite; }
        .av-eyes, .av-mouth { visibility: hidden; }
        .av-eyes.on, .av-mouth.on { visibility: visible; }
        @keyframes breathe { 0%,100%{transform:scale(1)} 50%{transform:scale(1.008) translateY(-3px)} }
        @keyframes floaty  { 0%,100%{transform:translateY(0)} 50%{transform:translateY(-10px)} }
        .av-backhair { transform-origin: 46% 21%; animation: hairsway 4.2s ease-in-out infinite; }
        @keyframes hairsway {
            0%,100% { transform: rotate(-1.6deg) skewX(.6deg); }
            50%     { transform: rotate(2.2deg)  skewX(-.8deg); }
        }
        @media (prefers-reduced-motion: reduce) { .av-char, .av-cloud, .av-backhair { animation: none; } }
        .main-col { min-width: 0; padding-top: .5rem; }
        .header { color: #fff; margin-bottom: 1rem; }
        .header h1 { font-size: 1.5rem; font-weight: bold; letter-spacing: .08em; }
        .header p { font-size: .85rem; opacity: .8; margin-top: .2rem; }
        .score-bar {
            display: flex; gap: .6rem; flex-wrap: wrap; align-items: center;
            margin-bottom: 1.1rem;
        }
        .score-pill {
            background: rgba(255,255,255,.2); border-radius: 20px;
            padding: .3rem .9rem; font-size: .8rem; color: #fff; font-family: inherit;
            backdrop-filter: blur(4px);
        }
        .chat-wrap {
            background: rgba(255,255,255,.96); border-radius: 18px; width: 100%;
            overflow: hidden; box-shadow: 0 10px 40px rgba(30,10,70,.28);
            display: flex; flex-direction: column;
        }
        .messages {
            padding: 1.2rem; display: flex; flex-direction: column;
            gap: .8rem; min-height: 380px; max-height: calc(100vh - 17rem); overflow-y: auto;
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
        .verdict-card {
            margin: 1rem; padding: 1.2rem 1.5rem;
            background: #f8f9fb; border-radius: 12px;
            text-align: center; border: 2px solid #e8edf2;
        }
        .replay {
            align-self: flex-end; background: #ece9f8; border: none; border-radius: 12px;
            color: #5a4a9a; font-size: .72rem; padding: .2rem .55rem; cursor: pointer; font-family: inherit;
            white-space: nowrap;
        }
        .replay:hover { background: #ddd8f3; }
        .gate {
            position: fixed; inset: 0; z-index: 50; display: flex; align-items: center; justify-content: center;
            padding: 1rem; background: rgba(30,15,70,.62); backdrop-filter: blur(3px);
        }
        .gate-box { background: #fff; border-radius: 16px; padding: 1.4rem 1.3rem; max-width: 420px; width: 100%; box-shadow: 0 12px 40px rgba(0,0,0,.35); }
        .gate-box h2 { font-size: 1.05rem; color: #3b2a7a; margin-bottom: .7rem; }
        .gate-box p { font-size: .88rem; line-height: 1.7; color: #444; margin-bottom: .7rem; }
        .gate-list { font-size: .8rem; line-height: 1.7; color: #555; margin: 0 0 1rem 1.1rem; }
        .gate-sub { display: block; width: 100%; margin-top: .6rem; background: none; border: none; color: #888; font-size: .82rem; cursor: pointer; font-family: inherit; }
        .verdict-card h3 { font-size: .92rem; color: #666; margin-bottom: .7rem; }
        .verdict-badge {
            display: inline-block; padding: .45rem 1.8rem;
            border-radius: 20px; font-size: 1.05rem;
            font-weight: bold; color: #fff; margin-bottom: .6rem;
        }
        .verdict-card p { font-size: .82rem; color: #999; }

        @media (max-width: 899px) {
            .layout { display: block; padding: 1rem 1rem 6rem; }
            .stage-col {
                position: fixed; left: -15vw; bottom: 0; top: auto; z-index: 0;
                width: auto; height: auto; pointer-events: none; display: block;
            }
            .stage-col::before { display: none; }
            .stage { height: min(100vw, 78vh); }
            .main-col { position: relative; z-index: 1; padding-top: 0; }
            .header { text-align: center; margin-bottom: .6rem; }
            .header h1 { font-size: 1.15rem; }
            .score-bar { justify-content: center; margin-bottom: .8rem; }
            .chat-wrap { background: transparent; box-shadow: none; overflow: visible; }
            .messages { padding: .2rem 0 1rem; min-height: 0; max-height: none; overflow: visible; }
            .msg.ai .avatar { display: none; }
            .msg.ai, .msg.user { padding-left: 28vw; }
            .bubble { max-width: 100%; box-shadow: 0 2px 10px rgba(30,10,70,.18); }
            .msg.ai .bubble { background: rgba(255,255,255,.86); }
            .msg.user .avatar { display: none; }
            .msg.user .bubble { background: linear-gradient(135deg,rgba(69,83,201,.88),rgba(91,58,154,.88)); border: 1px solid rgba(255,255,255,.35); }
            .input-area {
                position: fixed; left: 0; right: 0; bottom: 0; z-index: 5;
                border: none; padding: .8rem .8rem .9rem 30vw;
                background: linear-gradient(to top, rgba(50,30,110,.65), rgba(50,30,110,0));
            }
            .verdict-card { margin: 1rem 0 5rem 28vw; background: rgba(255,255,255,.9); }
        }
    </style>
</head>
<body>
<div class="layout">
<div class="stage-col" aria-hidden="true">
    <div class="stage">
        <img class="av-cloud" src="img/cloud.webp" alt="">
        <div class="av-char">
            <img class="av-backhair" src="img/backhair.webp" alt="">
            <img src="img/base.webp" alt="">
            <img class="av-mouth" id="avMouth" src="img/mouth.webp" alt="">
            <img class="av-eyes"  id="avEyes"  src="img/eyes.webp"  alt="">
        </div>
    </div>
</div>
<div class="main-col">
<div class="header">
    <h1>雨雲はれる</h1>
    <p>AI審査カウンセラー</p>
</div>

<div class="score-bar">
    <?php if (!$female): ?>
    <span class="score-pill">恋愛偏差値 <?= round($totals['love_score'] ?? 0, 1) ?>点</span>
    <span class="score-pill">可愛さ指数 <?= round($totals['cute_score'] ?? 0, 1) ?>点</span>
    <?php endif; ?>
    <button type="button" id="voiceBtn" class="score-pill" style="border:none;cursor:pointer">音声: ON</button>
    <button type="button" id="planPill" class="score-pill" style="border:none;cursor:default;background:rgba(255,255,255,.34)"></button>
    <span id="ttsPill" class="score-pill" style="display:none"></span>
    <button type="button" id="clearBtn" class="score-pill" style="display:none;border:none;cursor:pointer">履歴を削除</button>
    <span id="debugPill" class="score-pill" style="display:none;background:rgba(0,0,0,.35)"></span>
    <button type="button" id="dbgBtn" class="score-pill" style="border:none;cursor:pointer;opacity:.6">デバッグ</button>
</div>

<div class="chat-wrap">
    <div class="messages" id="messages">
        <?php foreach ($existing_history as $entry): ?>
            <?php
            $role = $entry['role'] === 'model' ? 'ai' : 'user';
            $text = trim(preg_replace('/\[(?:END|MOOD)(?::[^\]]*)?\]/u', '', $entry['parts'][0]['text'] ?? ''));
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

    <div id="endCard" class="verdict-card" style="display:none;">
        <h3>診断が終わりました</h3>
        <p id="endNote">結果を作成しています…</p>
        <a id="endNext" class="btn-send" href="flow.php?id=<?= (int)$applicant_id ?>" style="display:none;margin-top:.8rem;text-decoration:none;text-align:center">結果を見る →</a>
        <button type="button" id="endRetry" class="btn-send" style="display:none;margin-top:.8rem">もう一度作成する</button>
    </div>
</div>
</div>
</div>

<div id="startGate" class="gate" style="display:none" role="dialog" aria-modal="true">
    <div class="gate-box" style="text-align:center">
        <h2>雨雲はれると話す</h2>
        <p>音声つきでお話しします。ボタンを押すと、会話が始まります。</p>
        <button type="button" id="startBtn" class="btn-send" style="width:100%">はれると話す ▶</button>
    </div>
</div>

<script>
const messages = document.getElementById('messages');
const input    = document.getElementById('userInput');
const sendBtn  = document.getElementById('sendBtn');
const typing   = document.getElementById('typing');
const pageUrl  = location.href.split('?')[0] + location.search;
const chatToken = <?= json_encode($_SESSION['chat_csrf']) ?>;

let member = <?= json_encode($init_status, JSON_UNESCAPED_UNICODE) ?>;
const planPill  = document.getElementById('planPill');
const ttsPill   = document.getElementById('ttsPill');
const dbgBtn    = document.getElementById('dbgBtn');

let debugOn = /[?&]debug=1/.test(location.search);
try { if (localStorage.getItem('dbg') === '1') debugOn = true; } catch (e) {}
let lastTtsModel = '';
let lastVoice = '';

function renderStatus() {
    planPill.textContent = member.plan + ' ' + Math.min(member.turn, member.turn_max) + '/' + member.turn_max + '往復';

    let t;
    if (member.tts_mode === 'browser' || lastVoice === 'browser') t = '音声: ブラウザ';
    else if (member.tts_left !== null && member.tts_left <= 0) t = '音声: ブラウザ（本日分終了）';
    else {
        t = '音声モデル: ' + (lastTtsModel || member.tts_model || '未定').replace('gemini-', '');
        if (member.tts_left !== null) t += ' ・本日残り約' + member.tts_left + '/' + member.tts_limit + '回（推定）';
    }
    ttsPill.textContent = t;
    ttsPill.style.display = debugOn ? '' : 'none';
    document.getElementById('clearBtn').style.display = debugOn ? '' : 'none';
    dbgBtn.style.opacity = debugOn ? '1' : '.6';
    dbgBtn.textContent = debugOn ? 'デバッグ: ON' : 'デバッグ';

    const dp = document.getElementById('debugPill');
    if (debugOn && member.debug) {
        const d = member.debug;
        dp.style.display = '';
        const per = (d.models || []).map(m => m.model.replace('gemini-', '') + ' ' + m.used + '/' + m.rpd + (m.dead ? '(使用不可)' : '')).join(' ・ ');
        dp.textContent = '[debug] 当アプリ経由のTTS ' + d.tts_used + '回（推定残り' + d.tts_left + '/' + d.tts_limit + '）〔' + per + '〕・チャット' + d.chat_used + '回・リセット 日本時間' + d.reset_jst;
    } else {
        dp.style.display = 'none';
    }
}
renderStatus();

function scrollBottom() {
    messages.scrollTop = messages.scrollHeight;
    if (matchMedia('(max-width: 899px)').matches) window.scrollTo(0, document.body.scrollHeight);
}
scrollBottom();

function addMsg(role, text, isGreeting) {
    const mood = extractMood(text) || (isGreeting ? 'bright' : '');
    text = cleanText(text);
    const div = document.createElement('div');
    div.className = 'msg ' + role;
    const avatar = role === 'ai' ? '☁' : 'You';
    div.innerHTML = `<div class="avatar">${avatar}</div><div class="bubble"></div>`;
    const bubble = div.querySelector('.bubble');
    messages.insertBefore(div, typing);

    const esc = t => t.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/\n/g,'<br>');
    if (role !== 'ai') { bubble.innerHTML = esc(text); scrollBottom(); return; }

    presentAi(bubble, text, esc, mood, !!isGreeting);
}

const avEyes  = document.getElementById('avEyes');
const avMouth = document.getElementById('avMouth');
let flapTimer = null;
let typingActive = false;
let voiceOn = true;
let pendingSpeech = null;

(function blinkLoop() {
    avEyes.classList.add('on');
    setTimeout(() => {
        avEyes.classList.remove('on');
        setTimeout(blinkLoop, 2500 + Math.random() * 3000);
    }, 130);
})();

function updateMouth() {
    const speaking = typingActive || (voiceOn && (audioPlaying || (window.speechSynthesis && speechSynthesis.speaking)));
    if (speaking && !flapTimer) {
        flapTimer = setInterval(() => avMouth.classList.toggle('on'), 150);
    } else if (!speaking && flapTimer) {
        clearInterval(flapTimer);
        flapTimer = null;
        avMouth.classList.remove('on');
    }
}
setInterval(updateMouth, 100);

const urlParams   = new URLSearchParams(location.search);
const applicantId = urlParams.get('id') || '';
const ttsVoice    = urlParams.get('voice') || '';
let audioEl = null, audioPlaying = false, speakSeq = 0, pendingAudio = null, abortPlay = null;

function stopSpeech() {
    speakSeq++;
    pendingAudio = null; pendingSpeech = null;
    if (abortPlay) abortPlay();
    if (audioEl) { audioEl.pause(); audioEl = null; }
    audioPlaying = false;
    if (window.speechSynthesis) speechSynthesis.cancel();
}

function speakFallback(text) {
    lastVoice = 'browser';
    renderStatus();
    if (!window.speechSynthesis) return;
    speechSynthesis.cancel();
    const u = new SpeechSynthesisUtterance(text);
    u.lang = 'ja-JP';
    u.rate = 1.05;
    u.onerror = e => { if (e.error === 'not-allowed') pendingSpeech = text; };
    speechSynthesis.speak(u);
}

let ttsCooldownUntil = 0;

async function fetchTts(text, mood, isGreeting) {
    const params = isGreeting
        ? {id: applicantId, greeting: member.greeting || 'default'}
        : {id: applicantId, text: text, voice: ttsVoice, mood: mood || ''};
    const res = await fetch('tts.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams(params).toString(),
    });
    if (res.ok) {
        lastVoice = 'model';
        const mdl = res.headers.get('X-Tts-Model');
        if (mdl) lastTtsModel = mdl;
    }
    const left = res.headers.get('X-Tts-Left');
    if (left !== null) {
        const n = parseInt(left, 10);
        if (member.tts_left !== null) member.tts_left = n;
        if (member.debug) { member.debug.tts_left = n; member.debug.tts_used = Math.max(0, member.debug.tts_limit - n); }
        renderStatus();
    }
    if (!res.ok) {
        const j = await res.json().catch(() => ({}));
        throw new Error('tts ' + res.status + ' ' + (j.error || ''));
    }
    return URL.createObjectURL(await res.blob());
}

function attachReplay(bubble, text) {
    const msg = bubble.parentElement;
    if (!msg || msg.querySelector('.replay')) return;
    bubble._text = text;
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'replay';
    b.textContent = '▶ 再生';
    b.addEventListener('click', () => {
        stopSpeech();
        pendingAudio = null; pendingSpeech = null;
        if (bubble._audioUrl) {
            const a = new Audio(bubble._audioUrl);
            audioEl = a;
            a.onplaying = () => { audioPlaying = true; };
            a.onended = a.onerror = a.onpause = () => { audioPlaying = false; };
            a.play().catch(() => {});
        } else {
            speakFallback(bubble._text);
        }
    });
    msg.appendChild(b);
}

function playReveal(url, bubble, prefix, raw, esc) {
    return new Promise(async resolve => {
        const a = new Audio(url);
        audioEl = a;
        const chars = Array.from(raw);
        let timer = null;
        const render = n => {
            bubble.innerHTML = esc(prefix + chars.slice(0, n).join(''));
            scrollBottom();
        };
        const done = () => {
            clearInterval(timer);
            audioPlaying = false;
            abortPlay = null;
            render(chars.length);
            resolve();
        };
        abortPlay = done;
        a.onplaying = () => {
            audioPlaying = true;
            clearInterval(timer);
            timer = setInterval(() => {
                const d = a.duration;
                if (d && isFinite(d)) render(Math.floor(chars.length * Math.min(1, a.currentTime / d)));
            }, 40);
        };
        a.onended = a.onerror = done;
        try {
            await a.play();
        } catch (e) {
            if (e.name === 'NotAllowedError') { pendingAudio = a; render(chars.length); } else done();
        }
    });
}

function typewrite(bubble, prefix, text, esc) {
    return new Promise(resolve => {
        const chars = Array.from(text);
        const step  = Math.min(50, 6000 / Math.max(chars.length, 1));
        let i = 0;
        typingActive = true;
        const timer = setInterval(() => {
            i++;
            bubble.innerHTML = esc(prefix + chars.slice(0, i).join(''));
            scrollBottom();
            if (i >= chars.length) { clearInterval(timer); typingActive = false; resolve(); }
        }, step);
    });
}

async function presentAi(bubble, text, esc, mood, isGreeting) {
    try { await presentAiInner(bubble, text, esc, mood, isGreeting); }
    finally { attachReplay(bubble, text); }
}

async function presentAiInner(bubble, text, esc, mood, isGreeting) {
    if (!voiceOn) { await typewrite(bubble, '', text, esc); return; }
    stopSpeech();
    const seq = speakSeq;
    const quotaOut = member.tts_left !== null && member.tts_left <= 0;
    if (member.tts_mode === 'browser' || (!isGreeting && (quotaOut || Date.now() < ttsCooldownUntil))) {
        speakFallback(text);
        await typewrite(bubble, '', text, esc);
        return;
    }
    bubble.innerHTML = '<span style="opacity:.5">…</span>';
    try {
        const url = await fetchTts(text, mood, isGreeting);
        bubble._audioUrl = url;
        if (seq !== speakSeq) { bubble.innerHTML = esc(text); return; }
        await playReveal(url, bubble, '', text, esc);
        if (seq === speakSeq) { bubble.innerHTML = esc(text); scrollBottom(); }
    } catch (e) {
        if (seq !== speakSeq) { bubble.innerHTML = esc(text); return; }
        console.warn('TTS failed, falling back:', e.message);
        if (!isGreeting) ttsCooldownUntil = Date.now() + (/ 429/.test(e.message) ? 30 * 60000 : 60000);
        speakFallback(text);
        await typewrite(bubble, '', text, esc);
    }
}

['pointerdown', 'keydown'].forEach(ev => window.addEventListener(ev, e => {
    if (!voiceOn || (e.target.closest && e.target.closest('.replay'))) return;
    if (pendingAudio) { const a = pendingAudio; pendingAudio = null; a.play().catch(() => {}); }
    else if (pendingSpeech) { const t = pendingSpeech; pendingSpeech = null; speakFallback(t); }
}, {once: false}));

function cleanText(t) { return t.replace(/\[(?:END|MOOD)(?::[^\]]*)?\]/g, '').trim(); }
function extractMood(t) { const m = t.match(/\[MOOD:(\w+)\]/); return m ? m[1] : ''; }

const endCard  = document.getElementById('endCard');
const endNote  = document.getElementById('endNote');
const endNext  = document.getElementById('endNext');
const endRetry = document.getElementById('endRetry');

async function finalizeDialog() {
    endCard.style.display = 'block';
    endNote.textContent = '結果を作成しています…（10〜20秒ほどかかります）';
    endNext.style.display = 'none';
    endRetry.style.display = 'none';
    sendBtn.disabled  = true;
    input.disabled    = true;
    input.placeholder = '診断は終了しました';
    endCard.scrollIntoView({behavior: 'smooth'});
    try {
        const d = await callApi({action: 'finalize'});
        endNote.textContent = 'お疲れさまでした。結果ができました。';
        endNext.href = d.next || endNext.href;
        endNext.style.display = 'block';
    } catch (e) {
        endNote.textContent = '結果の作成に失敗しました。もう一度お試しください。（' + e.message + '）';
        endRetry.style.display = 'block';
    }
}
endRetry.addEventListener('click', finalizeDialog);

async function callApi(params) {
    const res  = await fetch(pageUrl, {
        method:  'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body:    new URLSearchParams(debugOn ? {...params, ctoken: chatToken, debug: '1'} : {...params, ctoken: chatToken}).toString(),
    });
    if (!res.ok) throw new Error('HTTP ' + res.status);
    const data = await res.json();
    if (data.error) throw new Error(data.error + (data.detail ? ': ' + data.detail : ''));
    return data;
}

async function init() {
    if (debugOn && !member.debug) {
        callApi({action: 'status'}).then(d => { member = d.status; renderStatus(); }).catch(() => {});
    }
    const hasHistory = <?= count($existing_history) > 0 ? 'true' : 'false' ?>;
    const endPending = <?= $end_pending ? 'true' : 'false' ?>;

    if (hasHistory) {
        if (endPending) {
            finalizeDialog();
        } else {
            input.disabled   = false;
            sendBtn.disabled = false;
            input.focus();
        }
        return;
    }
    if (voiceOn && !(navigator.userActivation && navigator.userActivation.hasBeenActive)) {
        await new Promise(resolve => {
            const g = document.getElementById('startGate');
            g.style.display = 'flex';
            document.getElementById('startBtn').addEventListener('click', () => { g.style.display = 'none'; resolve(); }, {once: true});
        });
    }
    typing.classList.add('show');
    scrollBottom();
    try {
        const data = await callApi({action: 'init'});
        typing.classList.remove('show');
        addMsg('ai', data.reply, true);
    } catch (e) {
        typing.classList.remove('show');
        addMsg('ai', '（接続エラー: ' + e.message + '）');
    }
    input.disabled   = false;
    sendBtn.disabled = false;
    input.focus();
}

async function send() {
    const text = input.value.trim();
    if (!text) return;
    input.value = '';
    input.style.height = '';
    sendBtn.disabled = true;
    input.disabled   = true;

    addMsg('user', text);
    typing.classList.add('show');
    scrollBottom();

    try {
        const data = await callApi({action: 'message', message: text});
        typing.classList.remove('show');
        if (data.status) { member = data.status; renderStatus(); }
        addMsg('ai', data.reply);
        if (data.end) {
            finalizeDialog();
            return;
        }
    } catch (e) {
        typing.classList.remove('show');
        if (e.message.startsWith('stage')) { location.href = 'flow.php?id=' + encodeURIComponent(applicantId); return; }
        addMsg('ai', '（エラー: ' + e.message + '）');
    }
    sendBtn.disabled = false;
    input.disabled   = false;
    input.focus();
}

document.getElementById('voiceBtn').addEventListener('click', e => {
    voiceOn = !voiceOn;
    e.target.textContent = '音声: ' + (voiceOn ? 'ON' : 'OFF');
    if (!voiceOn) stopSpeech();
});

dbgBtn.addEventListener('click', async () => {
    debugOn = !debugOn;
    try { localStorage.setItem('dbg', debugOn ? '1' : '0'); } catch (e) {}
    if (debugOn) {
        try { member = (await callApi({action: 'status'})).status; } catch (e) {}
    }
    renderStatus();
});

document.getElementById('clearBtn').addEventListener('click', async () => {
    if (!confirm('この会話の履歴を削除します。よろしいですか？')) return;
    stopSpeech();
    try {
        await callApi({action: 'clear'});
        location.reload();
    } catch (e) {
        alert('削除に失敗しました: ' + e.message);
    }
});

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
