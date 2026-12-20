<?php
declare(strict_types=1);
// 女性向けの簡易版アセスメント（25問）。love_score と cute_score をひと続きで答える
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/ScoringEngine.php';
require_once __DIR__ . '/short_lib.php';
require_once __DIR__ . '/flow_lib.php';

const SHORT_PER_PAGE = 5;

$applicant_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT)
             ?: filter_input(INPUT_POST, 'applicant_id', FILTER_VALIDATE_INT);
if (!$applicant_id) { http_response_code(400); exit('申請IDが必要です。'); }
flow_require_applicant($applicant_id);

$pdo = get_pdo();
$scr = screening_get($pdo, $applicant_id);
// 簡易版は女性の「査定中」だけ。それ以外（男性、すでに対話へ進んだ人）は、いまの段階の画面へ戻す
if ($scr['gender'] !== 'female' || $scr['stage'] !== 'assessment') {
    header('Location: ' . flow_url($scr['stage'], $applicant_id));
    exit;
}

// 設問（固定の25問。love_score → cute_score の順、それぞれ表示順）
$questions = [];
foreach (['love_score', 'cute_score'] as $type) {
    $engine = new ScoringEngine($type);
    foreach ($engine->getQuestionsByIds(short_ids($type)) as $q) {
        $questions[] = short_apply_female_text($q);
    }
}
$total_q     = count($questions);
$total_pages = (int)ceil($total_q / SHORT_PER_PAGE);

$sess_key = "assessment_short_{$applicant_id}";
if (!isset($_SESSION[$sess_key])) $_SESSION[$sess_key] = ['answers' => []];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $page    = max(1, min($total_pages, (int)($_POST['page'] ?? 1)));
    $page_qs = array_slice($questions, ($page - 1) * SHORT_PER_PAGE, SHORT_PER_PAGE);
    foreach ($page_qs as $q) {
        $val = filter_input(INPUT_POST, 'q' . $q['id'], FILTER_VALIDATE_INT);
        if ($val && $val >= 1 && $val <= 5) $_SESSION[$sess_key]['answers'][$q['id']] = $val;
    }
    if ($page < $total_pages) {
        header("Location: short.php?id={$applicant_id}&page=" . ($page + 1));
        exit;
    }

    // 最後のページ：全部答えていなければ、答えていない最初のページへ戻す
    $answers = $_SESSION[$sess_key]['answers'];
    foreach ($questions as $i => $q) {
        if (!isset($answers[$q['id']])) {
            header("Location: short.php?id={$applicant_id}&page=" . (intdiv($i, SHORT_PER_PAGE) + 1));
            exit;
        }
    }

    // 採点（ScoringEngine は変えず、種類ごとにそのまま使う）して保存
    try {
        $pdo->beginTransaction();
        $done = $pdo->prepare("SELECT COUNT(*) FROM assessment_sessions WHERE applicant_id = :id AND assessment_type = :t AND status IN ('completed','flagged')");
        foreach (short_split_answers($answers) as $type => $ans) {
            $done->execute([':id' => $applicant_id, ':t' => $type]);
            if ((int)$done->fetchColumn() > 0) continue;   // 二重送信で重複して保存しない
            $result = (new ScoringEngine($type))->calculate($ans);
            short_save_session($pdo, $applicant_id, $type, $ans, $result);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Short assessment save error: ' . $e->getMessage());
        http_response_code(500);
        exit('保存中にエラーが発生しました。');
    }
    unset($_SESSION[$sess_key]);
    // 本人にはスコアを見せない。flow.php が、はれるとの対話へ進める
    header('Location: flow.php?id=' . $applicant_id);
    exit;
}

$current_page = max(1, min((int)($_GET['page'] ?? 1), $total_pages));
$start        = ($current_page - 1) * SHORT_PER_PAGE;
$page_qs      = array_slice($questions, $start, SHORT_PER_PAGE);
$answered     = count($_SESSION[$sess_key]['answers']);
$progress     = (int)round($answered / $total_q * 100);

$likert_labels = [1 => '全くそう思わない', 2 => 'そう思わない', 3 => 'どちらでもない', 4 => 'そう思う', 5 => 'とてもそう思う'];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>かんたんな質問 | YURIERA</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f4f6fb; color: #333; padding: 0 0 3rem; }
        .topbar { background: #fff; border-bottom: 1px solid #e8edf2; padding: 1rem 1.5rem; position: sticky; top: 0; z-index: 10; }
        .topbar-inner { max-width: 680px; margin: 0 auto; display: flex; align-items: center; gap: 1rem; }
        .topbar h1 { font-size: 1rem; color: #2c3e50; flex: 1; }
        .progress-wrap { flex: 2; }
        .progress-bar { height: 8px; background: #e8edf2; border-radius: 4px; overflow: hidden; }
        .progress-fill { height: 100%; background: linear-gradient(90deg,#667eea,#764ba2); border-radius: 4px; transition: width .3s; }
        .progress-text { font-size: .75rem; color: #888; margin-top: .2rem; }
        .container { max-width: 680px; margin: 1.5rem auto; padding: 0 1rem; }
        .lead { font-size: .85rem; color: #666; line-height: 1.7; margin-bottom: 1rem; }
        .page-indicator { font-size: .85rem; color: #888; margin-bottom: 1.2rem; }
        .q-card { background: #fff; border-radius: 10px; box-shadow: 0 1px 4px rgba(0,0,0,.06); padding: 1.5rem; margin-bottom: 1rem; }
        .q-header { display: flex; align-items: flex-start; gap: .7rem; margin-bottom: 1rem; }
        .q-num { min-width: 28px; height: 28px; border-radius: 50%; background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; font-size: .8rem; display: flex; align-items: center; justify-content: center; font-weight: bold; flex-shrink: 0; }
        .q-text { font-size: .97rem; line-height: 1.6; }
        .likert { display: flex; gap: .4rem; flex-wrap: wrap; }
        .likert-opt { flex: 1; min-width: 52px; }
        .likert-opt input[type="radio"] { display: none; }
        .likert-opt label { display: flex; flex-direction: column; align-items: center; padding: .5rem .3rem; border: 1px solid #ddd; border-radius: 8px; cursor: pointer; font-size: .72rem; color: #888; text-align: center; line-height: 1.3; transition: all .12s; gap: .3rem; }
        .likert-opt label .dot { width: 20px; height: 20px; border-radius: 50%; border: 2px solid #ddd; display: flex; align-items: center; justify-content: center; font-size: .8rem; font-weight: bold; color: #bbb; transition: all .12s; }
        .likert-opt input:checked + label { background: #f3f0ff; border-color: #667eea; color: #5a4fcf; }
        .likert-opt input:checked + label .dot { background: #667eea; border-color: #667eea; color: #fff; }
        .scenario { display: flex; flex-direction: column; gap: .5rem; }
        .scenario-opt input[type="radio"] { display: none; }
        .scenario-opt label { display: flex; align-items: center; gap: .7rem; padding: .7rem 1rem; border: 1px solid #ddd; border-radius: 8px; cursor: pointer; font-size: .9rem; transition: all .12s; }
        .scenario-opt label::before { content: ''; min-width: 18px; height: 18px; border-radius: 50%; border: 2px solid #ddd; transition: all .12s; }
        .scenario-opt input:checked + label { background: #f3f0ff; border-color: #667eea; }
        .scenario-opt input:checked + label::before { background: #667eea; border-color: #667eea; }
        .nav { display: flex; gap: 1rem; margin: 1.5rem 0; }
        .btn-next { flex: 1; padding: .85rem; background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border: none; border-radius: 10px; font-size: 1rem; cursor: pointer; transition: opacity .15s; }
        .btn-next:hover { opacity: .88; }
        .required-note { font-size: .78rem; color: #f39c12; text-align: center; margin-top: .5rem; display: none; }
        .required-note.show { display: block; }
    </style>
</head>
<body>
<div class="topbar">
    <div class="topbar-inner">
        <h1>かんたんな質問（全<?= (int)$total_q ?>問）</h1>
        <div class="progress-wrap">
            <div class="progress-bar"><div class="progress-fill" style="width:<?= $progress ?>%"></div></div>
            <div class="progress-text"><?= $answered ?> / <?= $total_q ?> 回答済み</div>
        </div>
    </div>
</div>

<div class="container">
    <?php if ($current_page === 1): ?>
    <p class="lead">あなたの人との関わり方について、直感で答えてください。正解はありません。5〜6分ほどで終わります。この後、雨雲はれると少しお話しします。</p>
    <?php endif; ?>
    <p class="page-indicator">ページ <?= $current_page ?> / <?= $total_pages ?>（設問 <?= $start + 1 ?>〜<?= min($start + SHORT_PER_PAGE, $total_q) ?>）</p>

    <form method="post" id="stepForm">
        <input type="hidden" name="applicant_id" value="<?= (int)$applicant_id ?>">
        <input type="hidden" name="page" value="<?= $current_page ?>">

        <?php foreach ($page_qs as $idx => $q):
            $q_num = $start + $idx + 1;
            $saved = $_SESSION[$sess_key]['answers'][$q['id']] ?? null;
            $input_name = 'q' . $q['id'];
        ?>
        <div class="q-card" data-required="1">
            <div class="q-header">
                <div class="q-num"><?= $q_num ?></div>
                <div class="q-text"><?= h($q['text']) ?></div>
            </div>
            <?php if ($q['q_type'] === 'scenario'): ?>
            <div class="scenario">
                <?php foreach ($q['options'] as $oi => $opt): ?>
                <div class="scenario-opt">
                    <input type="radio" id="<?= $input_name ?>_<?= $oi ?>" name="<?= $input_name ?>" value="<?= (int)$opt['score'] ?>"
                           <?= $saved == $opt['score'] ? 'checked' : '' ?> required>
                    <label for="<?= $input_name ?>_<?= $oi ?>"><?= h($opt['label']) ?></label>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="likert">
                <?php for ($v = 1; $v <= 5; $v++): ?>
                <div class="likert-opt">
                    <input type="radio" id="<?= $input_name ?>_<?= $v ?>" name="<?= $input_name ?>" value="<?= $v ?>"
                           <?= $saved == $v ? 'checked' : '' ?> required>
                    <label for="<?= $input_name ?>_<?= $v ?>"><span class="dot"><?= $v ?></span><?= h($likert_labels[$v]) ?></label>
                </div>
                <?php endfor; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <div class="nav">
            <button type="submit" class="btn-next"><?= $current_page < $total_pages ? '次へ →' : '回答を終えて、はれるのところへ' ?></button>
        </div>
        <p class="required-note" id="reqNote">未回答の設問があります。すべて選択してください。</p>
    </form>
</div>

<script>
document.getElementById('stepForm').addEventListener('submit', function(e) {
    let ok = true;
    document.querySelectorAll('[data-required]').forEach(card => {
        const name = card.querySelector('input[type="radio"]')?.name;
        if (name && !document.querySelector(`input[name="${name}"]:checked`)) {
            ok = false; card.style.borderLeft = '3px solid #e74c3c';
        } else if (name) { card.style.borderLeft = ''; }
    });
    if (!ok) {
        e.preventDefault();
        document.getElementById('reqNote').classList.add('show');
        document.querySelector('[data-required]').scrollIntoView({behavior:'smooth'});
    }
});
</script>
</body>
</html>
