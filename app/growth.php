<?php
declare(strict_types=1);
// 自分の成長の記録：診断の点数、スタディオンの8つの力、育成の課題、外見・習慣のチェック。ほかの会員に見える評価も確かめられる
require_once __DIR__ . '/lib.php';
require_once dirname(__DIR__) . '/assessment/questions.php';   // CATEGORY_LABELS

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

// 外見・習慣のチェックを保存
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $week  = habit_week_key();
    $items = array_intersect(array_keys(habit_items()), (array)($_POST['items'] ?? []));
    $pdo->prepare('DELETE FROM habit_checks WHERE member_id = :m AND week = :w')->execute([':m' => $mid, ':w' => $week]);
    $ins = $pdo->prepare('INSERT INTO habit_checks (member_id, week, item) VALUES (:m, :w, :i)');
    foreach ($items as $i) $ins->execute([':m' => $mid, ':w' => $week, ':i' => $i]);
    app_set_flash(true, '今週のチェックを保存しました。');
    header('Location: growth.php#habit');
    exit;
}

$rating = member_rating($pdo, $mid, $me);
$habit  = habit_status($pdo, $mid);

// 診断の点数（種類ごとに最新の回）
$scores = [];
try {
    $st = $pdo->prepare(
        "SELECT s.assessment_type, s.category_code, s.category_score, s.total_score, s.calculated_at
         FROM assessment_scores s
         JOIN (SELECT assessment_type, MAX(session_id) AS sid FROM assessment_scores WHERE applicant_id = :a GROUP BY assessment_type) last
           ON last.sid = s.session_id AND last.assessment_type = s.assessment_type
         WHERE s.applicant_id = :a2"
    );
    $st->execute([':a' => $mid, ':a2' => $mid]);
    foreach ($st->fetchAll() as $r) {
        $scores[$r['assessment_type']]['total'] = (float)$r['total_score'];
        $scores[$r['assessment_type']]['at']    = substr((string)$r['calculated_at'], 0, 10);
        $scores[$r['assessment_type']]['cats'][$r['category_code']] = (float)$r['category_score'];
    }
} catch (PDOException $e) {
}

// 女性は簡易版の点数を、本人には見せない（見せ方は未定）
$hide_scores = ($me['gender'] ?? '') === 'female';
if ($hide_scores) $scores = [];

$meters = [];
try {
    $meters = studion_account($pdo, $mid) ? studion_meters($pdo, $mid) : [];
} catch (Throwable $e) {
}

app_head('成長の記録', $me, 'growth');
?>
<style>
.bar { height: 8px; background: #eee9fb; border-radius: 4px; overflow: hidden; margin-top: .2rem; }
.bar i { display: block; height: 100%; background: linear-gradient(90deg,#667eea,#764ba2); }
.grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: .4rem 1rem; }
@media (max-width: 520px) { .grid2 { grid-template-columns: 1fr; } }
.big { font-size: 1.6rem; font-weight: bold; color: #3b2a7a; }
.check { display: flex; gap: .6rem; align-items: flex-start; padding: .45rem 0; border-top: 1px solid #f0edf8; }
.check input { width: auto; margin-top: .25rem; }
</style>
<h1>成長の記録</h1>
<?php app_flash(); ?>

<div class="panel">
    <h2>ほかの会員に見えている、あなたの評価</h2>
    <div><?= rating_badges($rating, true) ?></div>
<?php if ($rating['strengths']): ?>
    <div style="margin-top:.4rem"><span class="sub">はれるから見た魅力：</span><?php foreach ($rating['strengths'] as $s): ?><span class="tag"><?= h($s) ?></span><?php endforeach; ?></div>
<?php endif; ?>
    <div class="hint">「学びLv.」は、スタディオンで解いた問題の数、育成プログラムで合格した課題の数、身だしなみチェックを続けた週の数を足して決まります（1つ以上でLv.2、5でLv.3、10でLv.4、20でLv.5）。「はれる認定」は、審査のAI対話でA判定だった方につきます。診断の点数や、審査で見た内容は、ほかの会員には見せていません。</div>
    <p class="sub" style="margin-top:.5rem">いまの合計：練習 <?= (int)$rating['solved'] ?>問 ／ 育成の課題 <?= (int)$rating['steps'] ?>個 ／ 身だしなみ <?= (int)$rating['habit_streak'] ?>週連続</p>
</div>

<div class="panel" id="habit">
    <h2>今週の身だしなみ・習慣（<?= count($habit['done']) ?>/<?= count(habit_items()) ?>）</h2>
    <p class="sub">3つ以上つけた週が続くと、「身だしなみ◯週連続」として、ほかの会員にも見えるようになります（2週から）。</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
<?php foreach (habit_items() as $k => [$label, $tip]): ?>
        <label class="check">
            <input type="checkbox" name="items[]" value="<?= h($k) ?>" <?= in_array($k, $habit['done'], true) ? 'checked' : '' ?>>
            <span><?= h($label) ?><br><span class="sub"><?= h($tip) ?></span></span>
        </label>
<?php endforeach; ?>
        <button class="btn sm" type="submit" style="margin-top:.6rem">保存する</button>
    </form>
</div>

<div class="panel">
    <h2>スタディオンで育てている8つの力</h2>
<?php if (!$meters): ?>
    <p class="sub">まだ練習を始めていません。<a href="practice.php">スタディオンで練習</a>から始められます。</p>
<?php else: $maxp = max(1, max(array_column($meters, 'points'))); ?>
    <div class="grid2">
<?php foreach ($meters as $k => $m): ?>
        <div><span style="font-size:.85rem"><?= h(STUDION_POWERS[$k] ?? $k) ?></span> <span class="sub"><?= (int)$m['solved'] ?>問・<?= (int)$m['points'] ?>点</span>
            <div class="bar"><i style="width:<?= (int)round($m['points'] / $maxp * 100) ?>%"></i></div></div>
<?php endforeach; ?>
    </div>
    <p style="margin-top:.6rem"><a class="btn ghost sm" href="practice.php">練習をつづける</a></p>
<?php endif; ?>
</div>

<div class="panel">
    <h2>入会のときの診断<?= $hide_scores ? '' : '（あなただけに見えています）' ?></h2>
<?php if ($hide_scores): ?>
    <p class="sub">入会のときの診断は、運営が確認のために使います。</p>
<?php elseif (!$scores): ?>
    <p class="sub">診断の記録がありません。</p>
<?php endif; ?>
<?php foreach (['love_score' => '恋愛偏差値', 'cute_score' => '可愛さ指数'] as $type => $name): if (empty($scores[$type])) continue; $s = $scores[$type]; ?>
    <div style="margin:.6rem 0 .2rem"><?= h($name) ?> <span class="big"><?= (int)round($s['total']) ?></span> <span class="sub">（<?= h($s['at']) ?>）</span></div>
    <div class="grid2">
<?php foreach ($s['cats'] as $code => $v): ?>
        <div><span style="font-size:.82rem"><?= h(CATEGORY_LABELS[$code] ?? $code) ?></span> <span class="sub"><?= (int)round($v) ?></span>
            <div class="bar"><i style="width:<?= max(0, min(100, (int)round($v))) ?>%"></i></div></div>
<?php endforeach; ?>
    </div>
<?php endforeach; ?>
</div>
<?php app_foot();
