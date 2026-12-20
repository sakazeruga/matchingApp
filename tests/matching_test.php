<?php
declare(strict_types=1);
// マッチングの決まった式・判定の確認。DB・サーバーは使わない。実行: php tests/matching_test.php
require_once dirname(__DIR__) . '/app/matching_core.php';

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $fail++;
}

$powers = ['listen', 'chat', 'joy-sorrow', 'amae', 'emotion', 'playful', 'lose', 'freedom'];

// ---- 既定値：スイッチは off
check('MATCHING_ENABLED の既定は off', MATCHING_ENABLED === false);
check('一般プールの既定は閉', MATCHING_GENERAL_POOL === false);
check('紹介は週3人', MATCHING_WEEKLY_COUNT === 3);
check('期限は72時間', MATCHING_WRITE_HOURS === 72);
check('重みの合計は1', abs(MATCHING_W_POWER + MATCHING_W_CONT + MATCHING_W_AREA + MATCHING_W_AGE - 1.0) < 0.0001);

// ---- 大切にしたい力の入力
check('3つ・正しいキー → 通る', matching_parse_priorities(['listen', 'chat', 'lose'], $powers, 3) === ['listen', 'chat', 'lose']);
check('カンマ区切りも通る', matching_parse_priorities('listen,chat,lose', $powers, 3) === ['listen', 'chat', 'lose']);
check('2つは通らない', matching_parse_priorities(['listen', 'chat'], $powers, 3) === null);
check('4つは通らない', matching_parse_priorities(['listen', 'chat', 'lose', 'amae'], $powers, 3) === null);
check('重複は1つと数える', matching_parse_priorities(['listen', 'listen', 'chat'], $powers, 3) === null);
check('知らないキーは通らない', matching_parse_priorities(['listen', 'chat', 'xxx'], $powers, 3) === null);
check('空は通らない', matching_parse_priorities('', $powers, 3) === null);

// ---- 週のキー（月曜はじまり）
check('週キー 2026-12-21(月) = 2026W52', matching_week_key(strtotime('2026-12-21 10:00:00')) === '2026W52');
check('同じ週の日曜も同じキー', matching_week_key(strtotime('2026-12-27 23:00:00')) === '2026W52');
check('翌月曜で変わる', matching_week_key(strtotime('2026-12-28 00:30:00')) === '2026W53');

// ---- 順位（パーセンタイル）
$all = [0, 0, 3, 6, 9];
check('練習ゼロは 0', matching_percentile(0, $all) === 0.0);
check('一番多い人は 100', matching_percentile(9, $all) === 100.0);
check('真ん中の人は途中', matching_percentile(3, $all) > 0.0 && matching_percentile(3, $all) < matching_percentile(6, $all));
check('全員同じ点なら 50（ゼロでない場合）', matching_percentile(3, [3, 3, 3]) === 50.0);
check('1人だけなら 50', matching_percentile(3, [3]) === 50.0);

// ---- 継続
check('継続ゼロ', matching_continuity(0, 0) === 0.0);
check('継続の上限で 100', matching_continuity(99, 99) === 100.0);
check('継続は半分ずつ', matching_continuity(MATCHING_STREAK_CAP, 0) === 50.0);

// ---- 並べ替えの点：女性が選んだ力で、男性の実績が高い人が上
$all_points = ['listen' => [0, 6, 12], 'chat' => [0, 3, 0], 'lose' => [0, 0, 0]];
$prio = ['listen', 'chat', 'lose'];
$mA = matching_score($prio, ['listen' => 12, 'chat' => 0, 'lose' => 0], $all_points, 0, 0, false, false);
$mB = matching_score($prio, ['listen' => 6, 'chat' => 3, 'lose' => 0], $all_points, 0, 0, false, false);
$mC = matching_score($prio, ['listen' => 0, 'chat' => 0, 'lose' => 0], $all_points, 0, 0, false, false);
check('練習ゼロの人は力の点が 0', $mC['parts']['power'] === 0.0 && $mC['total'] === 0.0);
check('力の実績が高い人が、ゼロの人より上', $mA['total'] > $mC['total'] && $mB['total'] > $mC['total']);
// 女性が「傾聴」だけ大切にするなら、傾聴が最大のAが上。「くだらない話」を大切にするならBが上
$onlyListen = ['listen', 'amae', 'lose'];
$a1 = matching_score(['listen'], ['listen' => 12], $all_points, 0, 0, false, false);
$b1 = matching_score(['listen'], ['listen' => 6], $all_points, 0, 0, false, false);
check('選んだ力の実績が高い方が上', $a1['total'] > $b1['total']);
$a2 = matching_score(['chat'], ['chat' => 0], $all_points, 0, 0, false, false);
$b2 = matching_score(['chat'], ['chat' => 3], $all_points, 0, 0, false, false);
check('選ぶ力が変われば、順位も変わる', $b2['total'] > $a2['total']);
// エリア・年代は減点だけ（除外ではない）
$same = matching_score($prio, ['listen' => 6], $all_points, 0, 0, true, true);
$diff = matching_score($prio, ['listen' => 6], $all_points, 0, 0, false, false);
check('エリア・年代が合うと加点', $same['total'] > $diff['total']);
check('合わなくても点は 0 以上（除外ではない）', $diff['total'] >= 0.0);
// 「あとで」の再表示は減点
$rep = matching_score($prio, ['listen' => 12], $all_points, 8, 10, true, true, true);
$norep = matching_score($prio, ['listen' => 12], $all_points, 8, 10, true, true, false);
check('「あとで」の再表示は減点', $rep['total'] < $norep['total']);
check('点は 0〜100', $norep['total'] <= 100.0 && $rep['total'] >= 0.0);
check('内訳に点の元が入る', isset($norep['parts']['power'], $norep['parts']['continuity'], $norep['parts']['area'], $norep['parts']['age']));
// 女性の簡易点は引数に無い（シグネチャの確認）
$rf = new ReflectionFunction('matching_score');
$pn = array_map(fn($p) => $p->getName(), $rf->getParameters());
check('並べ替えの引数に、女性の点・フラグが無い', !array_filter($pn, fn($n) => preg_match('/love|cute|short|flag|warn|score_w/', $n) === 1));

// ---- 選ぶ（人数・同点・露出の上限）
$sc = [['id' => 5, 'total' => 50.0], ['id' => 2, 'total' => 80.0], ['id' => 9, 'total' => 80.0], ['id' => 1, 'total' => 10.0], ['id' => 7, 'total' => 60.0]];
check('点の高い順・同点は ID の小さい順で3人', matching_pick($sc, [], 3, 3) === [2, 9, 7]);
check('同じ入力なら、いつも同じ結果', matching_pick($sc, [], 3, 3) === matching_pick(array_reverse($sc), [], 3, 3));
check('露出が上限の男性は出さない', matching_pick($sc, [2 => 3, 9 => 3], 3, 3) === [7, 5, 1]);
check('上限未満なら出す', matching_pick($sc, [2 => 2], 3, 3) === [2, 9, 7]);
check('候補が3人未満でも崩れない', matching_pick([['id' => 4, 'total' => 1.0]], [], 3, 3) === [4]);
check('候補が0人でも崩れない', matching_pick([], [], 3, 3) === []);
// 同じ男性が1週間に4人以上の女性に出ない（女性を順に処理するシミュレーション）
$exposure = []; $men = [['id' => 1, 'total' => 90.0], ['id' => 2, 'total' => 80.0], ['id' => 3, 'total' => 70.0]];
for ($w = 0; $w < 10; $w++) {
    foreach (matching_pick($men, $exposure, 3, MATCHING_EXPOSURE_MAX) as $m) $exposure[$m] = ($exposure[$m] ?? 0) + 1;
}
check('同じ男性は、1週間に' . MATCHING_EXPOSURE_MAX . '人の女性までにしか出ない', max($exposure) <= MATCHING_EXPOSURE_MAX);

// ---- 失効の判定（72時間）
$now = strtotime('2026-12-21 12:00:00');
check('期限前は失効でない', !matching_is_expired('2026-12-21 12:00:01', $now));
check('期限ちょうどは失効', matching_is_expired('2026-12-21 12:00:00', $now));
check('期限後は失効', matching_is_expired('2026-12-20 00:00:00', $now));
check('期限なしは失効でない', !matching_is_expired(null, $now));
check('期限なし（空文字）は失効でない', !matching_is_expired('', $now));
check('残り時間の表示（12時間）', matching_remaining_label('2026-12-22 00:00:00', $now) === 'あと 12時間');
check('残り時間の表示（30分）', matching_remaining_label('2026-12-21 12:30:00', $now) === 'あと 30分');
check('期限切れの表示', matching_remaining_label('2026-12-21 11:00:00', $now) === '期限切れ');
$from = strtotime('2026-12-21 12:00:00') + MATCHING_WRITE_HOURS * 3600;
check('気になる→72時間後に失効', matching_is_expired(date('Y-m-d H:i:s', $from), $from) && !matching_is_expired(date('Y-m-d H:i:s', $from), $from - 1));

// ---- 出し分け（関門）
$base = ['enabled' => true, 'schema_ok' => true, 'is_related' => true, 'general_open' => false, 'suspended' => false,
         'age_verified' => true, 'flag_hold' => false, 'reported_hold' => false];
check('スイッチ off → off（今までどおり）', matching_gate_state(['enabled' => false] + $base) === 'off');
check('未移行 → off', matching_gate_state(['schema_ok' => false] + $base) === 'off');
check('off のときは、年齢未確認でも off', matching_gate_state(['enabled' => false, 'age_verified' => false] + $base) === 'off');
check('関係者・確認済み → ok', matching_gate_state($base) === 'ok');
check('一般の会員は、プールが閉じていれば closed（今までどおり）', matching_gate_state(['is_related' => false] + $base) === 'closed');
check('一般の会員も、プールが開けば ok', matching_gate_state(['is_related' => false, 'general_open' => true] + $base) === 'ok');
check('年齢未確認は入れない', matching_gate_state(['age_verified' => false] + $base) === 'age_unverified');
check('要注意（運営の確認待ち）は入れない', matching_gate_state(['flag_hold' => true] + $base) === 'hold');
check('通報の確認待ちは入れない', matching_gate_state(['reported_hold' => true] + $base) === 'hold');
check('停止中は入れない', matching_gate_state(['suspended' => true] + $base) === 'suspended');
check('空の入力でも off', matching_gate_state([]) === 'off');
check('入れない理由の文に、要注意・通報の中身が出ない', strpos(matching_gate_message('hold'), '要注意') === false && strpos(matching_gate_message('hold'), '通報') === false);
check('年齢未確認の案内がある', matching_gate_message('age_unverified') !== '');
check('off・ok に案内文は無い', matching_gate_message('off') === '' && matching_gate_message('ok') === '');

// ---- 学んだ実績の文言（事実だけ。誤認される言葉を使わない）
$labels = ['listen' => '傾聴', 'chat' => 'くだらない話', 'lose' => '負ける勇気'];
$lines = matching_fact_lines(['solved' => 12, 'steps' => 3, 'habit_streak' => 4], ['listen' => 5, 'chat' => 0, 'lose' => 2], ['listen', 'chat', 'lose'], $labels);
$text = implode("\n", $lines);
check('練習の回数が出る', strpos($text, '練習 12回') !== false);
check('課題の合格数が出る', strpos($text, '課題の合格 3件') !== false);
check('継続の週数が出る', strpos($text, '4週連続') !== false);
check('選んだ力ごとの回数が出る', strpos($text, '「傾聴」の練習 5回') !== false && strpos($text, '「くだらない話」の練習 0回') !== false);
$zero = implode("\n", matching_fact_lines(['solved' => 0, 'steps' => 0, 'habit_streak' => 0], [], ['listen', 'chat', 'lose'], $labels));
check('実績ゼロは「始めたばかり」と事実で書く', strpos($zero, '始めたばかり') !== false);
$all_text = $text . $zero . matching_gate_message('age_unverified') . matching_gate_message('hold');
foreach (['精度', '認定', '保証', '確率', '相性が良い', '相性の点', 'ランキング', '順位'] as $bad) {
    check("会員向けの文に「{$bad}」を使わない", strpos($all_text, $bad) === false);
}

// ---- マッチ後の声かけ
$n = strtotime('2026-12-21 12:00:00');
$ago = fn(int $h) => date('Y-m-d H:i:s', $n - $h * 3600);
check('日程の提案があれば声かけなし', matching_chat_nudge(['has_date' => true, 'msg_count' => 20, 'last_at' => $ago(100), 'first_at' => $ago(120), 'now' => $n]) === null);
check('止まっていれば声かけ（stall）', (matching_chat_nudge(['msg_count' => 4, 'last_at' => $ago(80), 'first_at' => $ago(100), 'now' => $n]) ?? [])['kind'] === 'stall');
check('最近のやり取りがあれば声かけなし', matching_chat_nudge(['msg_count' => 4, 'last_at' => $ago(2), 'first_at' => $ago(5), 'now' => $n]) === null);
check('早く盛り上がっていれば日程の声かけ', (matching_chat_nudge(['msg_count' => 12, 'last_at' => $ago(1), 'first_at' => $ago(40), 'now' => $n]) ?? [])['kind'] === 'date');
check('3日を過ぎていたら日程の声かけは出さない', matching_chat_nudge(['msg_count' => 12, 'last_at' => $ago(1), 'first_at' => $ago(100), 'now' => $n]) === null);
check('メッセージが無ければ声かけなし', matching_chat_nudge(['msg_count' => 0, 'now' => $n]) === null);

echo $fail === 0 ? "\n全部 OK\n" : "\n{$fail} 件 FAIL\n";
exit($fail === 0 ? 0 : 1);
