<?php
declare(strict_types=1);
// 点数向上の仕組み（育成プログラム第1弾）の、決まった式・判定・文面の確認。DB・サーバーは使わない。実行: php tests/growth_test.php
// DB まわり（growth_lib.php）の流れは、移行（migration_v5_growth.sql）を流したあとの実機で確かめる（docs/journey_tasks.md 2-3 を参照）
require_once dirname(__DIR__) . '/app/growth_core.php';
require_once dirname(__DIR__) . '/app/growth_content.php';
require_once dirname(__DIR__) . '/assessment/ScoringEngine.php';

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $fail++;
}
function near(float $a, float $b, float $eps = 0.01): bool { return abs($a - $b) <= $eps; }

// ---- 既定値：スイッチは off
check('GROWTH_ENABLED の既定は off', GROWTH_ENABLED === false);
check('バッジの公開の既定は off', GROWTH_BADGES_PUBLIC === false);
check('再診断の間隔は28日（仮）', GROWTH_RETEST_DAYS === 28);
check('1課題の許容は+5（仮）', GROWTH_TASK_POINTS === 5);
check('伸ばす対象は7つの力で、K・N を含まない', GROWTH_CATS === ['A', 'B', 'C', 'D', 'E', 'L', 'M'] && !in_array('K', GROWTH_CATS, true) && !in_array('N', GROWTH_CATS, true));

// ---- 1. 場面点
check('全問3点 → 100', growth_sjt_score([3, 3]) === 100.0);
check('全問0点 → 0', growth_sjt_score([0, 0, 0]) === 0.0);
check('2問で(3,1) → 66.7', near((float)growth_sjt_score([3, 1]), 66.67));
check('問題が無ければ null', growth_sjt_score([]) === null);

// ---- 2. 伸び
check('E=10・L=5 → G=5', growth_gain(10.0, 5.0) === 5.0);
check('E=0・L=10 → G=0', growth_gain(0.0, 10.0) === 0.0);
check('E=30・L=10 → G=10（小さいほう）', growth_gain(30.0, 10.0) === 10.0);
check('B=95・G=10 → A=100', growth_accepted(95.0, 10.0) === 100.0);
check('証拠：場面点が20上がると E=10', growth_evidence(70.0, 50.0) === 10.0);
check('証拠：場面点が下がったら E=0', growth_evidence(40.0, 50.0) === 0.0);
check('証拠：再出題が混ざる回は、さらに半分', growth_evidence(70.0, 50.0, true) === 5.0);
check('許容：合格した課題2つで +10', growth_allowance(2, 5.0) === 10.0);
check('許容：課題が無ければ 0', growth_allowance(0, 5.0) === 0.0);

// ---- 3. 認定点は前回を下回らない
check('測定値が下がっても A は前回のまま', growth_accepted(60.0, 0.0, 65.0) === 65.0);
check('伸びが前回より大きければ、上がる', growth_accepted(60.0, 8.0, 65.0) === 68.0);
check('前回が無ければ B + G', growth_accepted(60.0, 3.0, null) === 63.0);
check('伸びがマイナスでも、B を下回らない', growth_accepted(60.0, -5.0) === 60.0);

// ---- 4. K・N は B のまま、総合は正規化ウェイト
$w = (new ScoringEngine('love_score'))->getNormWeights();
check('ウェイトの合計は100', near(array_sum($w), 100.0, 0.05));
$acc = ['A' => 60, 'B' => 60, 'C' => 60, 'D' => 60, 'E' => 60, 'L' => 60, 'M' => 60, 'K' => 40, 'N' => 80];
$t0 = growth_total($acc, $w);
$expect = 0.0; foreach ($w as $c => $x) $expect += $acc[$c] * $x / 100;
check('総合 = Σ A × 正規化ウェイト', near($t0, $expect, 0.05));
$acc2 = $acc; $acc2['A'] = 70;
check('A が10上がると、総合は A のウェイトぶんだけ上がる', near(growth_total($acc2, $w) - $t0, 10 * $w['A'] / 100, 0.05));
$acc3 = $acc; $acc3['K'] = 100;
check('K を変えれば総合は変わる（だから K は B のまま固定して渡す）', growth_total($acc3, $w) > $t0);
check('K・N が無い人（診断なし）は、7つで割り直す', near(growth_total(['A' => 50, 'B' => 50, 'C' => 50, 'D' => 50, 'E' => 50, 'L' => 50, 'M' => 50], $w), 50.0, 0.01));

// ---- 5. 基準の取り方
check('全問の人は、入会時の点を複写', growth_base_score('full', 72.5, 40.0) === 72.5);
check('簡易25問の人は、B = 最初の場面点', growth_base_score('short25', 72.5, 40.0) === 40.0);
check('診断なしの人も、B = 最初の場面点', growth_base_score('sjt', null, 55.0) === 55.0);
check('全問でも、そのカテゴリの点が無ければ場面点', growth_base_score('full', null, 55.0) === 55.0);

// ---- 6. 再診断の出題
$cands = ['S-A01', 'S-A02', 'S-A03', 'S-A04', 'S-A05'];
$p = growth_pick_items($cands, ['S-A01', 'S-A02'], 3);
check('見たことのない問題を使う', $p['ids'] === ['S-A03', 'S-A04', 'S-A05'] && $p['repeat'] === []);
$p = growth_pick_items($cands, ['S-A01', 'S-A02', 'S-A03', 'S-A04'], 3);
check('足りなければ再出題（印つき）', $p['ids'] === ['S-A05', 'S-A01', 'S-A02'] && $p['repeat'] === ['S-A01', 'S-A02']);
$p = growth_pick_items($cands, ['S-A03'], 2);
check('見た問題は、新しい問題があるうちは出さない', !in_array('S-A03', $p['ids'], true));
$o = growth_shuffle_order(4);
$sorted = $o; sort($sorted);
check('選択肢の順は、0〜3 の入れ替え', $sorted === [0, 1, 2, 3]);
$ok = true;
for ($i = 0; $i < 50; $i++) { if (growth_shuffle_order(4, [0, 1, 2, 3]) === [0, 1, 2, 3]) $ok = false; }
check('再出題では、前と同じ並びにならない', $ok);

// ---- 7. 再診断が開く条件
$now = strtotime('2026-12-23 12:00:00');
$base = ['now' => $now, 'last_at' => $now - 28 * 86400, 'days' => 28, 'passed_tasks' => 2, 'min_tasks' => 2, 'started_today' => false, 'open_since' => null];
check('28日で開く', growth_retest_state($base)['open'] === true);
check('27日では閉じる', growth_retest_state(['last_at' => $now - 27 * 86400] + $base)['reason'] === 'too_early');
check('合格した課題が1つでは閉じる', growth_retest_state(['passed_tasks' => 1] + $base)['reason'] === 'few_tasks');
check('基準が無ければ閉じる', growth_retest_state(['last_at' => null] + $base)['reason'] === 'no_baseline');
check('今日すでに始めていれば、2回目は始められない', growth_retest_state(['started_today' => true] + $base)['reason'] === 'today_done');
check('途中のものがあれば、再開できる', growth_retest_state(['open_since' => $now - 2 * 86400, 'started_today' => true, 'passed_tasks' => 0] + $base)['resume'] === true);
check('7日以内は有効', !growth_retest_expired($now - 7 * 86400, $now));
check('7日をすぎたら無効', growth_retest_expired($now - 7 * 86400 - 1, $now));
check('無効になった途中のものは、再開にならない（条件を満たせば新しく始められる）',
    growth_retest_state(['open_since' => $now - 8 * 86400] + $base)['resume'] === false && growth_retest_state(['open_since' => $now - 8 * 86400] + $base)['open'] === true);
check('間隔は設定で変えられる（1日）', growth_retest_state(['days' => 1, 'last_at' => $now - 86400] + $base)['open'] === true);

// ---- 8. 週の上限
check('同じ週に3つ合格しても、数えるのは2つ', growth_counted_cap(['2026W52', '2026W52', '2026W52']) === 2);
check('週をまたげば、それぞれ数える', growth_counted_cap(['2026W51', '2026W51', '2026W52', '2026W52', '2026W52']) === 4);
check('すでに2つ数えた週は、スロットが空いていない', !growth_week_slot_free(2) && growth_week_slot_free(1) && growth_week_slot_free(0));
check('週のキー（月曜はじまり）', growth_week_key(strtotime('2026-12-21 10:00:00')) === '2026W52' && growth_week_key(strtotime('2026-12-27 23:00:00')) === '2026W52' && growth_week_key(strtotime('2026-12-28 00:30:00')) === '2026W53');

// ---- 9. 今週の一歩
$wt = ['A' => 25, 'B' => 25, 'C' => 20, 'K' => 15, 'D' => 15, 'E' => 10, 'L' => 10, 'M' => 10, 'N' => 10];
$accp = ['A' => 80, 'B' => 80, 'C' => 80, 'D' => 80, 'E' => 80, 'L' => 80, 'M' => 80];
$order = growth_priority($accp, $wt);
check('同じ点なら、ウェイトの大きい力が先', $order[0] === 'A' && $order[1] === 'B' && $order[2] === 'C');
$accp['M'] = 20;
check('点が低い力が先になる（優先度 = (100−A) × ウェイト）', growth_priority($accp, $wt)[0] === 'M');
$accp2 = ['A' => 90, 'B' => 90, 'C' => 90, 'D' => 30, 'E' => 90, 'L' => 90, 'M' => 90];
check('D だけ低ければ D が先頭', growth_priority($accp2, $wt)[0] === 'D');
check('優先順に K・N は入らない', count(growth_priority($accp2, $wt)) === 7 && !in_array('K', growth_priority($accp2, $wt), true));
$by = growth_units_by_cat();
$pick = growth_next_unit(['D', 'A'], $by, []);
check('優先順の先頭の力の、最初の単元', $pick === ['D', 'D1']);
check('終えた単元は飛ばす', growth_next_unit(['D', 'A'], $by, ['D1']) === ['D', 'D2']);
check('単元が尽きた力は飛ばす', growth_next_unit(['D', 'A'], $by, ['D1', 'D2']) === ['A', 'A1']);
check('今週見送った単元は選ばない', growth_next_unit(['D', 'A'], $by, [], ['D1']) === ['D', 'D2']);
check('すべて終えたら null', growth_next_unit(['D'], $by, ['D1', 'D2']) === null);
check('同じ入力なら、何度でも同じ結果', growth_next_unit(['D', 'A'], $by, []) === growth_next_unit(['D', 'A'], $by, []));

// ---- 11. 課題
check('同じ文章（空白・句読点だけ違う）は同じハッシュ', growth_answer_hash('今日は、 ありがとうと言えた。') === growth_answer_hash("今日は ありがとうと言えた"));
check('ちがう文章は、ちがうハッシュ', growth_answer_hash('今日はありがとうと言えた') !== growth_answer_hash('今日はごめんと言えた'));
check('ハッシュは40桁', strlen(growth_answer_hash('あ')) === 40);
$prompt = growth_units()['A1']['prompt'];
check('課題文の丸写しは却下', growth_is_copy($prompt, $prompt));
check('課題文を含む長い文章も、却下', growth_is_copy('私の答えは、' . $prompt . 'です。', $prompt));
check('自分の言葉で書いた文章は、却下しない', !growth_is_copy('先週、友人との待ち合わせに遅れてきた相手に、つい強い口調で言い返してしまいました。あとから、本当は心配していただけだと気づきました。次は一呼吸おいて伝えたいです。', $prompt));
check('文字数が足りない（99字）', growth_answer_length_error(str_repeat('あ', 99)) !== null);
check('文字数がちょうど100字なら通る', growth_answer_length_error(str_repeat('あ', 100)) === null);
check('文字数が多すぎる（401字）', growth_answer_length_error(str_repeat('あ', 401)) !== null);
check('観点3つ以上で合格', growth_rubric_passed([true, true, true, false]) && growth_rubric_passed([true, true, true, true]));
check('観点2つでは合格しない', !growth_rubric_passed([true, true, false, false]));
check('観点の数が4つでなければ不合格', !growth_rubric_passed([true, true, true]));

// ---- 12. バッジ
check('バッジ：再診断済み・伸び5・課題2つで出る', growth_badge_ok(true, 5.0, 2));
check('バッジ：再診断前は出ない', !growth_badge_ok(false, 9.0, 2));
check('バッジ：伸びが4.9なら出ない', !growth_badge_ok(true, 4.9, 2));
check('バッジ：課題が1つなら出ない', !growth_badge_ok(true, 9.0, 1));
check('伸びの段階', growth_gain_band(false, 9.0) === 'none' && growth_gain_band(true, 0.0) === 'none' && growth_gain_band(true, 3.0) === 'some' && growth_gain_band(true, 5.0) === 'clear');
check('設定値の範囲', growth_clamp_int('999', 1, 180, 28) === 180 && growth_clamp_int('x', 1, 180, 28) === 28 && growth_clamp_int('0', 1, 180, 28) === 1);

// ---- 文面（growth_content.php）の整合
$items = growth_sjt_items();
check('場面問題は56問', count($items) === 56);
$ok = true; $per = [];
foreach ($items as $id => $it) {
    $per[$it['cat']] = ($per[$it['cat']] ?? 0) + 1;
    $sc = array_column($it['options'], 1); sort($sc);
    if ($id !== $it['id'] || $sc !== [0, 1, 2, 3] || trim($it['scene']) === '') $ok = false;
    foreach ($it['options'] as $o) if (trim($o[0]) === '') $ok = false;
}
check('場面問題：ID一致・選択肢は0〜3点が1つずつ・空の文が無い', $ok);
check('場面問題：7つの力 × 8問', count($per) === 7 && count(array_unique(array_values($per))) === 1 && reset($per) === 8 && array_keys($per) === GROWTH_CATS);
$units = growth_units();
check('単元は14', count($units) === 14);
$ok = true; $cu = [];
foreach ($units as $id => $u) {
    $cu[$u['cat']][] = $id;
    $trues = count(array_filter($u['check']['options'], fn($o) => $o[1] === true));
    if ($id !== $u['id'] || $trues !== 1 || trim($u['prompt']) === '' || trim($u['rubric4']) === '' || !$u['phrases'] || !$u['rewrite']) $ok = false;
}
check('単元：確認問題の正解は1つ・課題文と観点がある', $ok);
check('単元：7つの力 × 2つ', count($cu) === 7 && array_keys($cu) === GROWTH_CATS && count(array_filter($cu, fn($x) => count($x) === 2)) === 7);
$all = '';
foreach ($units as $u) $all .= $u['title'] . $u['when'] . $u['why'] . implode('', $u['phrases']) . implode('', $u['rewrite']) . $u['prompt'] . $u['rubric4'] . $u['check']['explain'];
foreach ($items as $it) { $all .= $it['scene']; foreach ($it['options'] as $o) $all .= $o[0]; }
foreach (['保証', '絶対', '必ず', '確実', '効果があ', '治る', '治す', '診断結果'] as $bad) {
    check("文面に「{$bad}」を使わない", strpos($all, $bad) === false);
}
$prompts = ''; foreach ($units as $u) $prompts .= $u['prompt'];
check('課題文に、点数・偏差値・スコアの話を出さない', strpos($prompts, '点数') === false && strpos($prompts, '偏差値') === false && strpos($prompts, 'スコア') === false);
$src = (string)file_get_contents(dirname(__DIR__) . '/app/growth_content.php');
check('文面ファイルの先頭に「下書き・代表確認前」と明記', strpos(substr($src, 0, 1200), '下書き・代表確認前') !== false);
$ok = true;
foreach (GROWTH_CATS as $c) { $i = growth_cat_info()[$c] ?? null; if (!$i || growth_cat_words($c, 'clear') === '' || growth_cat_words($c, 'none') === '') $ok = false; }
check('女性向けの言葉が、7つの力ぶんある（数字を含まない）', $ok && !preg_match('/\d/', growth_cat_words('A', 'clear') . growth_cat_words('A', 'some') . growth_cat_words('A', 'none')));

echo $fail === 0 ? "\n全部 OK\n" : "\n{$fail} 件 FAIL\n";
exit($fail === 0 ? 0 : 1);
