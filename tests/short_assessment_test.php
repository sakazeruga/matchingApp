<?php
declare(strict_types=1);
// 女性向け簡易版（25問）の採点の確認。DB・サーバーは使わない。実行: php tests/short_assessment_test.php
require_once dirname(__DIR__) . '/assessment/ScoringEngine.php';
require_once dirname(__DIR__) . '/assessment/short_lib.php';

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $fail++;
}

// 設問数と、全カテゴリが最低1問ある
check('love 16問', count(short_ids('love_score')) === 16);
check('cute 9問', count(short_ids('cute_score')) === 9);
foreach (['love_score', 'cute_score'] as $type) {
    $cats = [];
    $e = new ScoringEngine($type);
    foreach ($e->getQuestionsByIds(short_ids($type)) as $q) $cats[$q['cat']] = true;
    check("$type 全カテゴリあり", array_keys($cats) === array_keys(CATEGORY_WEIGHTS[$type]) || count($cats) === count(CATEGORY_WEIGHTS[$type]));
}

// 全問 最高点 → 100点、フラグなし
$best = ['love_score' => [], 'cute_score' => []];
foreach (['love_score', 'cute_score'] as $type) {
    $e = new ScoringEngine($type);
    foreach ($e->getQuestionsByIds(short_ids($type)) as $q) {
        // 逆転項目は 1 を選ぶと 5 点換算。シナリオは最高点の選択肢（5）、通常は 5
        $best[$type][$q['id']] = $q['q_type'] === 'reverse_likert' ? 1 : 5;
    }
    $r = $e->calculate($best[$type]);
    check("$type 最高点=100", abs($r['total'] - 100.0) < 0.01);
    check("$type 最高点でフラグなし", !$r['has_warning']);
}

// 全問 最低点 → 0点、love 側は K・N のフラグが6つ立つ
foreach (['love_score' => 6, 'cute_score' => 0] as $type => $nflags) {
    $e = new ScoringEngine($type);
    $worst = [];
    foreach ($e->getQuestionsByIds(short_ids($type)) as $q) {
        $worst[$q['id']] = $q['q_type'] === 'reverse_likert' ? 5 : 1;
    }
    $r = $e->calculate($worst);
    check("$type 最低点=0", abs($r['total']) < 0.01);
    check("$type フラグ{$nflags}件", count($r['warnings']) === $nflags);
}

// 振り分けと、設問セットの判別
$all = $best['love_score'] + $best['cute_score'];
$split = short_split_answers($all);
check('振り分け love 16', count($split['love_score']) === 16);
check('振り分け cute 9', count($split['cute_score']) === 9);
check('簡易版と判別（love）', short_detect_set('love_score', array_keys($split['love_score'])) === SHORT_SET_FEMALE);
check('簡易版と判別（cute）', short_detect_set('cute_score', array_keys($split['cute_score'])) === SHORT_SET_FEMALE);
check('1問足りなければ簡易版ではない', short_detect_set('love_score', array_slice(array_keys($split['love_score']), 1)) === null);
check('男性の74問セットは簡易版ではない', short_detect_set('love_score', range(1, 44)) === null);
check('ラベル', short_set_label(SHORT_SET_FEMALE) === '簡易25問' && short_set_label(null) === '');

// B-1 の女性用の文面。点の並びは変わらない
$e = new ScoringEngine('love_score');
$b1 = null;
foreach ($e->getQuestionsByIds(short_ids('love_score')) as $q) if ($q['sub'] === 'B-1') $b1 = $q;
$f = short_apply_female_text($b1);
$scores = array_map(fn($o) => $o['score'], $b1['options']);
check('B-1 点の並びが同じ', $scores === array_map(fn($o) => $o['score'], $f['options']));
check('B-1 女性用の文面', $f['options'][0]['label'] === '相手が全額払うのが当然だと思う' && strpos(implode('', array_column($f['options'], 'label')), '男性') === false);
check('B-1 以外は変わらない', short_apply_female_text(['sub' => 'A-1', 'options' => [['label' => 'x', 'score' => 1]]])['options'][0]['label'] === 'x');

exit($fail ? 1 : 0);
