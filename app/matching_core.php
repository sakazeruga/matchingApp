<?php
declare(strict_types=1);
// マッチング（今週の3人・気になる・72時間以内の1通）の「決まった式」と判定。DB・設定ファイルを使わない純粋な関数だけ。
// 数値は仮の既定値。代表が決めたらここ（または config.local.php の define）で変える。tests/matching_test.php で確かめる。

// ---------------------------------------------------------------- 既定値（define 済みならそちらが優先）
if (!defined('MATCHING_ENABLED'))        define('MATCHING_ENABLED', false);  // 機能全体のスイッチの既定値。管理画面の設定が、これを上書きする
if (!defined('MATCHING_GENERAL_POOL'))   define('MATCHING_GENERAL_POOL', false); // 関係者でない会員のプールを動かすか（届出・法の確認までオフ）
if (!defined('MATCHING_WEEKLY_COUNT'))   define('MATCHING_WEEKLY_COUNT', 3);    // 毎週、女性に出す人数
if (!defined('MATCHING_PRIORITY_COUNT')) define('MATCHING_PRIORITY_COUNT', 3);  // 「大切にしたい力」の数
if (!defined('MATCHING_WRITE_HOURS'))    define('MATCHING_WRITE_HOURS', 72);    // 「気になる」から、男性が1通書ける時間
if (!defined('MATCHING_EXPOSURE_MAX'))   define('MATCHING_EXPOSURE_MAX', 3);    // 同じ男性を、同じ週に出す女性の数の上限
if (!defined('MATCHING_W_POWER'))        define('MATCHING_W_POWER', 0.50);      // 並べ替えの重み：力の一致
if (!defined('MATCHING_W_CONT'))         define('MATCHING_W_CONT', 0.20);       // 〃：継続（習慣の週数・課題の合格数）
if (!defined('MATCHING_W_AREA'))         define('MATCHING_W_AREA', 0.15);       // 〃：エリア（同じなら満点。違っても除外せず減点だけ）
if (!defined('MATCHING_W_AGE'))          define('MATCHING_W_AGE', 0.15);        // 〃：年代（同上）
if (!defined('MATCHING_STREAK_CAP'))     define('MATCHING_STREAK_CAP', 8);      // 継続の週数：ここで頭打ち
if (!defined('MATCHING_STEPS_CAP'))      define('MATCHING_STEPS_CAP', 10);      // 課題の合格数：ここで頭打ち
if (!defined('MATCHING_REPEAT_PENALTY')) define('MATCHING_REPEAT_PENALTY', 30); // 先週までに出した「あとで」の人を、もう一度出すときの減点
if (!defined('MATCHING_STALL_HOURS'))    define('MATCHING_STALL_HOURS', 72);    // この時間やりとりが無いと、はれるが声をかける
if (!defined('MATCHING_DATE_PROMPT_MSGS')) define('MATCHING_DATE_PROMPT_MSGS', 10); // この数のメッセージ（約5往復）を超えたら、日程の声かけ
if (!defined('MATCHING_ADVICE_DAILY'))   define('MATCHING_ADVICE_DAILY', 5);    // 1通目の助言を頼める回数（1日・1人）

/** 見送りの理由タグ（本人にだけ残る。任意） */
function matching_pass_tags(): array
{
    return ['area' => 'エリア', 'age' => '年代', 'talk' => '話し方', 'other' => 'その他'];
}

/** 週のキー（月曜はじまり。例 2026W52）。紹介は週に1回、この単位で確定する */
function matching_week_key(?int $ts = null): string
{
    return date('o', $ts ?? time()) . 'W' . date('W', $ts ?? time());
}

/**
 * 「大切にしたい力」の入力を整える。正しいキーだけを、重複なし・指定の数ちょうどのときだけ返す（違えば null）
 * @param string[] $valid 使えるキー（8つの力）
 */
function matching_parse_priorities($input, array $valid, int $n): ?array
{
    $list = is_array($input) ? $input : explode(',', (string)$input);
    $out = [];
    foreach ($list as $k) {
        $k = trim((string)$k);
        if ($k === '' || !in_array($k, $valid, true) || in_array($k, $out, true)) continue;
        $out[] = $k;
    }
    return count($out) === $n ? $out : null;
}

/** 値 $v が、全体 $all の中で上位から何割か（0〜100）。練習ゼロ（$v<=0）は 0。同じ値は半分ずつ数える */
function matching_percentile(int $v, array $all): float
{
    if ($v <= 0 || !$all) return 0.0;
    $less = 0; $same = 0;
    foreach ($all as $x) {
        if ($x < $v) $less++;
        elseif ($x === $v) $same++;
    }
    // 自分自身は $all に入っている前提。自分を除いた中での位置
    $others = count($all) - 1;
    if ($others <= 0) return 50.0;
    return round(100.0 * ($less + 0.5 * ($same - 1)) / $others, 2);
}

/** 継続の点（0〜100）：習慣の週数と課題の合格数を、半分ずつ */
function matching_continuity(int $streak_weeks, int $steps_passed): float
{
    $a = min(max($streak_weeks, 0), MATCHING_STREAK_CAP) / MATCHING_STREAK_CAP;
    $b = min(max($steps_passed, 0), MATCHING_STEPS_CAP) / MATCHING_STEPS_CAP;
    return round(50.0 * $a + 50.0 * $b, 2);
}

/**
 * 並べ替えの点（0〜100）と内訳。女性の簡易25問の点は、ここに入れない（引数にも無い）。
 * @param string[] $priorities 女性が選んだ力のキー
 * @param array<string,int> $man_points 男性の力ごとの練習の点（STUDION の points）
 * @param array<string,int[]> $all_points 力ごとの、候補の男性全員の点（順位を出すため。この男性の分も含む）
 */
function matching_score(array $priorities, array $man_points, array $all_points, int $streak, int $steps, bool $same_area, bool $same_age, bool $repeated = false): array
{
    $pw = 0.0;
    if ($priorities) {
        foreach ($priorities as $k) {
            $pw += matching_percentile((int)($man_points[$k] ?? 0), $all_points[$k] ?? []);
        }
        $pw /= count($priorities);
    }
    $cont = matching_continuity($streak, $steps);
    $area = $same_area ? 100.0 : 0.0;
    $age  = $same_age ? 100.0 : 0.0;
    $total = MATCHING_W_POWER * $pw + MATCHING_W_CONT * $cont + MATCHING_W_AREA * $area + MATCHING_W_AGE * $age;
    if ($repeated) $total -= MATCHING_REPEAT_PENALTY;
    return [
        'total' => round(max(0.0, min(100.0, $total)), 2),
        'parts' => ['power' => round($pw, 2), 'continuity' => $cont, 'area' => $area, 'age' => $age, 'repeated' => $repeated],
    ];
}

/**
 * 候補を並べて、紹介する人を選ぶ。同じ点なら ID の小さい順（結果をいつも同じにする）。
 * 露出の上限：すでに $exposure[男性ID] が上限に達している男性は出さない。
 * @param array<int,array{id:int,total:float}> $scored
 * @param array<int,int> $exposure 男性ID => 今週すでに出した女性の数
 * @return int[] 選ばれた男性ID（順位の順）
 */
function matching_pick(array $scored, array $exposure, int $count, int $max_exposure): array
{
    usort($scored, fn($a, $b) => [$b['total'], $a['id']] <=> [$a['total'], $b['id']]);
    $out = [];
    foreach ($scored as $c) {
        if (count($out) >= $count) break;
        if (($exposure[$c['id']] ?? 0) >= $max_exposure) continue;
        $out[] = (int)$c['id'];
    }
    return $out;
}

/**
 * 「気になる」の期限（'Y-m-d H:i:s' の文字列）を過ぎたか。期限が無ければ過ぎていない
 */
function matching_is_expired(?string $expires_at, int $now): bool
{
    if ($expires_at === null || $expires_at === '') return false;
    $t = strtotime($expires_at);
    return $t !== false && $t <= $now;
}

/** 期限までの残り時間の表示（例「あと 12時間」）。過ぎていれば「期限切れ」 */
function matching_remaining_label(?string $expires_at, int $now): string
{
    $t = $expires_at ? strtotime($expires_at) : false;
    if ($t === false || $t <= $now) return '期限切れ';
    $min = (int)ceil(($t - $now) / 60);
    return $min >= 90 ? 'あと ' . (int)ceil($min / 60) . '時間' : 'あと ' . $min . '分';
}

/**
 * マッチングに入れるか。入れない理由を1つ返す（'ok' なら入れる）。
 * 'off' と 'closed' の2つは「新しい流れの外」：今のユーザーテストの動きのまま。それ以外の理由は、新しい流れに入っていて足りない条件がある。
 * $f: enabled(スイッチ), schema_ok(移行済み), is_related, general_open, suspended, age_verified, flag_hold(要注意で運営の確認待ち), reported_hold(通報の確認待ち)
 */
function matching_gate_state(array $f): string
{
    if (empty($f['enabled']) || empty($f['schema_ok'])) return 'off';
    if (empty($f['is_related']) && empty($f['general_open'])) return 'closed';
    if (!empty($f['suspended']))     return 'suspended';
    if (empty($f['age_verified']))   return 'age_unverified';
    if (!empty($f['flag_hold']))     return 'hold';
    if (!empty($f['reported_hold'])) return 'hold';
    return 'ok';
}

/** 会員に見せる、入れない理由の文（要注意・通報の中身は伝えない） */
function matching_gate_message(string $state): string
{
    switch ($state) {
        case 'age_unverified': return '年齢確認が完了すると、紹介が始まります。確認の方法は、運営からご案内します。';
        case 'hold':
        case 'suspended':      return 'いま、紹介をお休みしています。ご不明な点は、運営までお問い合わせください。';
        default:               return '';
    }
}

/**
 * 紹介カードの「学んだ実績」。事実（回数）だけを並べる。「精度」「認定」「保証」と読める言葉は使わない。
 * @param array $r member_rating の結果（solved, steps, habit_streak）
 * @param array<string,int> $solved_by_power 力のキー => 解いた数
 * @param string[] $priorities 女性が選んだ力のキー
 * @param array<string,string> $labels 力のキー => 表示名
 * @return string[] 文のリスト
 */
function matching_fact_lines(array $r, array $solved_by_power, array $priorities, array $labels): array
{
    $lines = [];
    $solved = (int)($r['solved'] ?? 0);
    $steps  = (int)($r['steps'] ?? 0);
    $streak = (int)($r['habit_streak'] ?? 0);
    if ($solved + $steps + $streak === 0) {
        return ['学びを始めたばかりです（練習の記録はまだありません）'];
    }
    $lines[] = '練習 ' . $solved . '回';
    $lines[] = '課題の合格 ' . $steps . '件';
    $lines[] = $streak > 0 ? '身だしなみの習慣 ' . $streak . '週連続' : '身だしなみの習慣 記録なし';
    foreach ($priorities as $k) {
        $n = (int)($solved_by_power[$k] ?? 0);
        $lines[] = 'あなたが大切にしたい「' . ($labels[$k] ?? $k) . '」の練習 ' . $n . '回';
    }
    return $lines;
}

/**
 * マッチ後のはれるの声かけ。$s: msg_count(メッセージ数), last_at(最後のメッセージの時刻 'Y-m-d H:i:s' または null),
 * first_at(最初のメッセージの時刻), has_date(日程の提案が1件でもある), now(時刻)
 * 出さないとき null。返す文は、本人だけに見える。強い督促はしない。
 */
function matching_chat_nudge(array $s): ?array
{
    if (!empty($s['has_date'])) return null;
    $now = (int)($s['now'] ?? time());
    $count = (int)($s['msg_count'] ?? 0);
    $last  = !empty($s['last_at'])  ? strtotime((string)$s['last_at'])  : false;
    $first = !empty($s['first_at']) ? strtotime((string)$s['first_at']) : false;
    if ($count > 0 && $last !== false && $now - $last >= MATCHING_STALL_HOURS * 3600) {
        return ['kind' => 'stall', 'text' => 'しばらくやり取りがありません。短い一言でも大丈夫です。相手のプロフィールで気になったことを、ひとつ聞いてみませんか？'];
    }
    if ($count >= MATCHING_DATE_PROMPT_MSGS && $first !== false && $now - $first <= 3 * 86400) {
        return ['kind' => 'date', 'text' => '話がはずんでいますね。会う日の候補を、出してみませんか？ 場所は人の多い公共の場所、時間は明るい時間帯がおすすめです。'];
    }
    return null;
}
