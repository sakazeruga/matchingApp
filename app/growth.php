<?php
declare(strict_types=1);
// 自分の成長の記録：診断の点数、スタディオンの8つの力、育成の課題、外見・習慣のチェック。ほかの会員に見える評価も確かめられる
require_once __DIR__ . '/lib.php';
require_once dirname(__DIR__) . '/assessment/questions.php';   // CATEGORY_LABELS

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

// 点数を上げる仕組み（スイッチ growth_enabled が on で、移行済みのときだけ。off のときは、下の既存の動きだけ）
$growth_on = growth_active($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['growth_action'])) {
    app_verify_csrf();
    if ($growth_on) {
        try {
            $ga = (string)$_POST['growth_action'];
            if ($ga === 'replace') {
                $ok = growth_replace_unit($pdo, $mid, (string)($_POST['cat'] ?? ''));
                app_set_flash($ok, $ok ? '今週の一歩を、替えました。' : '今週は、これ以上替えられません。');
            } elseif ($ga === 'badge') {
                $pdo->prepare('UPDATE members SET growth_public = :v WHERE applicant_id = :m')->execute([':v' => ($_POST['public'] ?? '') === '1' ? 1 : 0, ':m' => $mid]);
                app_set_flash(true, '「伸びた力」の見せ方を、変更しました。');
            }
        } catch (Throwable $e) {
            error_log('growth.php action: ' . $e->getMessage());
            app_set_flash(false, 'うまく処理できませんでした。しばらくしてから、もう一度お試しください。');
        }
    }
    header('Location: growth.php#growth');
    exit;
}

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

$g = $growth_on ? growth_page_data($pdo, $mid) : null;   // null のときは（off・エラー）、何も足さない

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

<?php if ($g): $gs = $g['state']; $ginfo = growth_cat_info(); ?>
<div class="panel" id="growth">
    <h2><?= $hide_scores ? '関わり方の力を伸ばす' : '点数を上げる' ?></h2>
<?php if (!$gs): ?>
    <p class="sub">毎週ひとつ、人との関わり方を練習する「今週の一歩」を、あなたに合わせて決めます。まず、ふだんの関わり方を場面で見る「最初の場面チェック」（約5分）から始めます。</p>
    <p style="margin-top:.6rem"><a class="btn" href="growth_check.php"><?= !empty($g['open_baseline']) ? '場面チェックの続きから' : '最初の場面チェックを始める' ?></a></p>
<?php else: $step = $g['step']; $rt = $g['retest']; ?>
    <div class="sub" style="font-weight:bold;color:#3b2a7a">今週の一歩</div>
<?php if ($step && $step['state'] === 'open'): ?>
    <p style="margin:.3rem 0"><span class="tag"><?= h($ginfo[$step['unit']['cat']]['name'] ?? '') ?></span> <?= h($step['unit']['title']) ?>
        <span class="sub">（<?= $step['progress']['status'] === 'read' ? '読みました。課題を書きましょう' : 'これから読みます' ?>）</span></p>
    <p><a class="btn sm" href="growth_unit.php?u=<?= h($step['unit']['id']) ?>"><?= $step['progress']['status'] === 'read' ? '課題へ進む' : '読んで、取り組む' ?></a></p>
<?php if ($step['can_replace']): ?>
    <form method="post" style="margin-top:.5rem">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="growth_action" value="replace">
        <span class="sub">今週は別の力にする（週に1回まで）：</span>
<?php foreach ($step['alternatives'] as $c => $_u): ?>
        <button class="btn ghost sm" type="submit" name="cat" value="<?= h($c) ?>"><?= h($ginfo[$c]['name'] ?? $c) ?></button>
<?php endforeach; ?>
    </form>
<?php endif; ?>
<?php elseif ($step && $step['state'] === 'done'): ?>
    <p class="sub" style="margin:.3rem 0">今週の一歩は、終えました。つぎの一歩は、来週決まります。</p>
<?php elseif ($step && $step['state'] === 'finished'): ?>
    <p class="sub" style="margin:.3rem 0">いま用意している単元は、すべて終えました。新しい単元は、これから増えていきます。</p>
<?php endif; ?>

    <div class="sub" style="font-weight:bold;color:#3b2a7a;margin-top:.9rem">伸びを確かめる</div>
<?php if ($rt && $rt['open']): ?>
    <p class="sub" style="margin:.3rem 0">この期間の伸びを確かめられます（約10分）。</p>
    <p><a class="btn sm" href="growth_check.php"><?= !empty($rt['resume']) ? '続きから' : '伸びを確かめる' ?></a></p>
<?php else: ?>
    <p class="sub" style="margin:.3rem 0"><?php
        $why = $rt['reason'] ?? '';
        if ($why === 'few_tasks') echo '今週の一歩の課題を、あと' . (int)$rt['tasks_left'] . '個終えると、伸びを確かめられます。';
        elseif ($why === 'too_early') echo 'あと' . (int)$rt['days_left'] . '日ほどで、伸びを確かめられます。';
        elseif ($why === 'today_done') echo 'きょうは、すでに始めています。あした、お試しください。';
        else echo 'いまは、お試しいただけません。';
    ?></p>
<?php endif; ?>

    <div class="sub" style="font-weight:bold;color:#3b2a7a;margin-top:.9rem">力ごとの、いま</div>
<?php if ($hide_scores): ?>
    <div style="margin-top:.3rem">
<?php foreach (GROWTH_CATS as $c): ?>
        <div style="padding:.35rem 0;border-top:1px solid #f0edf8"><b style="font-size:.88rem"><?= h($ginfo[$c]['name']) ?></b><br>
            <span class="sub"><?= h(growth_cat_words($c, growth_gain_band($gs['has_retest'], (float)($gs['cats'][$c]['gain'] ?? 0)))) ?></span></div>
<?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="grid2" style="margin-top:.3rem">
<?php foreach (GROWTH_CATS as $c): $cc = $gs['cats'][$c] ?? null; if (!$cc) continue; $gain = max(0.0, (float)$cc['gain']); ?>
        <div><span style="font-size:.85rem"><?= h($ginfo[$c]['name']) ?></span>
            <span class="sub">入会時 <?= (int)round($cc['B']) ?> → いま <?= (int)round($cc['A']) ?><?= $gs['has_retest'] ? '（+' . (int)round($gain) . '）' : '' ?></span>
            <div class="bar"><i style="display:inline-block;width:<?= max(0, min(100, (int)round($cc['B']))) ?>%"></i><i style="display:inline-block;width:<?= max(0, min(100 - (int)round($cc['B']), (int)round($gain))) ?>%;background:#f6b73c"></i></div></div>
<?php endforeach; ?>
    </div>
    <p class="sub" style="margin-top:.5rem">紫が入会時、黄色が伸びた分です。点は、場面での選び方と、書いた課題の両方がそろった分だけ上がります。<?= $gs['has_retest'] ? '' : '最初の「伸びを確かめる」のあとに、点が動きます。' ?></p>
<?php $series = array_map(fn($h2) => (float)$h2['total_accepted'], $g['history']); if (count($series) >= 2): ?>
    <div style="margin-top:.6rem"><div class="sub">総合の推移</div><?= growth_svg_line($series) ?></div>
<?php endif; endif; ?>

<?php if ($g['badges']): ?>
    <div style="margin-top:.8rem"><span class="sub">伸びた力：</span><?php foreach ($g['badges'] as $c): ?><span class="tag"><?= h($ginfo[$c]['name']) ?></span><?php endforeach; ?></div>
    <form method="post" style="margin-top:.4rem">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="growth_action" value="badge">
        <input type="hidden" name="public" value="<?= $g['public'] ? '0' : '1' ?>">
        <span class="sub">この「伸びた力」は、運営が公開を始めると、ほかの会員にも見えます（点数や、これからの課題は見えません）。現在：<?= $g['public'] ? '見せる設定' : '見せない設定' ?></span>
        <button class="btn ghost sm" type="submit"><?= $g['public'] ? '見せないようにする' : '見せるようにする' ?></button>
    </form>
<?php endif; ?>

<?php if ($g['history'] || $g['tasks']): ?>
    <div class="sub" style="font-weight:bold;color:#3b2a7a;margin-top:.9rem">これまでの記録</div>
    <ul style="margin:.3rem 0 0 1.2rem;font-size:.82rem;line-height:1.8;color:#555">
<?php foreach ($g['history'] as $hh): ?>
        <li><?= h(substr((string)$hh['completed_at'], 0, 10)) ?>　<?= $hh['kind'] === 'baseline' ? '最初の場面チェック' : '伸びを確かめた' ?><?= $hide_scores ? '' : '（総合 ' . (int)round((float)$hh['total_accepted']) . '）' ?></li>
<?php endforeach; ?>
<?php foreach ($g['tasks'] as $t): ?>
        <li><?= h($t['at']) ?>　課題を終えた：<?= h($t['title']) ?></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php endif; ?>
</div>
<?php endif; ?>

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
