<?php
declare(strict_types=1);
// 点数向上の仕組み（育成プログラム第1弾）の「決まった式」と判定。DB・設定ファイルを使わない純粋な関数だけ。
// 設計: docs/plan/score-growth-design.md ／ 確認: tests/growth_test.php
// 数値は、設計書の既定値（「仮」のもの）。代表が決めたら、ここ（または config.local.php の define、管理画面の設定）で変える。
// 管理画面で変えられるのは、GROWTH_RETEST_DAYS・GROWTH_TASK_POINTS・GROWTH_AI_DAILY_CAP・GROWTH_AI_MEMBER_CAP と、2つのスイッチ。

// ---------------------------------------------------------------- 既定値（define 済みならそちらが優先）
if (!defined('GROWTH_ENABLED'))          define('GROWTH_ENABLED', false);        // 機能全体のスイッチ（既定 off）。管理画面の設定が、これを上書きする
if (!defined('GROWTH_BADGES_PUBLIC'))    define('GROWTH_BADGES_PUBLIC', false);  // 伸びバッジを、ほかの会員にも見せるか（既定 off。ON は代表判断）
if (!defined('GROWTH_RETEST_DAYS'))      define('GROWTH_RETEST_DAYS', 28);       // 再診断が開くまでの間隔（日）【仮】
if (!defined('GROWTH_TASK_POINTS'))      define('GROWTH_TASK_POINTS', 5);        // 合格した課題1つで増える、伸びの許容【仮】
if (!defined('GROWTH_AI_DAILY_CAP'))     define('GROWTH_AI_DAILY_CAP', 300);     // AI採点の全体の1日上限【仮】
if (!defined('GROWTH_AI_MEMBER_CAP'))    define('GROWTH_AI_MEMBER_CAP', 5);      // 1人の1日上限【仮】
if (!defined('GROWTH_EVIDENCE_COEF'))    define('GROWTH_EVIDENCE_COEF', 0.5);    // 場面点の伸びに掛ける係数（1回の測定のぶれを減らす）【仮】
if (!defined('GROWTH_REPEAT_COEF'))      define('GROWTH_REPEAT_COEF', 0.5);      // 再出題の問題が混ざるとき、証拠にさらに掛ける係数
if (!defined('GROWTH_WEEK_COUNT_MAX'))   define('GROWTH_WEEK_COUNT_MAX', 2);     // 伸びの許容に数える課題は、1週に最大いくつか
if (!defined('GROWTH_RETEST_MIN_TASKS')) define('GROWTH_RETEST_MIN_TASKS', 2);   // 再診断が開くのに必要な、合格した課題の数
if (!defined('GROWTH_RETEST_EXPIRE_DAYS')) define('GROWTH_RETEST_EXPIRE_DAYS', 7); // 再診断は、始めてからこの日数で無効
if (!defined('GROWTH_SJT_FIRST'))        define('GROWTH_SJT_FIRST', 2);          // 最初の場面チェック：1つの力あたりの問題数
if (!defined('GROWTH_SJT_RETEST'))       define('GROWTH_SJT_RETEST', 3);         // 再診断：1つの力あたりの問題数
if (!defined('GROWTH_SELF_PER_CAT'))     define('GROWTH_SELF_PER_CAT', 2);       // 再診断の自己申告：1つの力あたりの最大問数
if (!defined('GROWTH_TASK_MIN_CHARS'))   define('GROWTH_TASK_MIN_CHARS', 100);   // 課題の文字数
if (!defined('GROWTH_TASK_MAX_CHARS'))   define('GROWTH_TASK_MAX_CHARS', 400);
if (!defined('GROWTH_TASK_TRIES'))       define('GROWTH_TASK_TRIES', 3);         // 1課題あたりの提出回数の上限
if (!defined('GROWTH_TASK_TRIES_DAYS'))  define('GROWTH_TASK_TRIES_DAYS', 7);    // 〃 を数える期間（日）
if (!defined('GROWTH_PASS_MIN'))         define('GROWTH_PASS_MIN', 3);           // 観点4つのうち、いくつで合格か
if (!defined('GROWTH_BADGE_MIN_GAIN'))   define('GROWTH_BADGE_MIN_GAIN', 5);     // バッジ：そのカテゴリの伸びの下限
if (!defined('GROWTH_BADGE_MIN_TASKS'))  define('GROWTH_BADGE_MIN_TASKS', 2);    // バッジ：そのカテゴリで合格した課題の数

// 伸ばす対象の7つの力（恋愛偏差値のカテゴリ）。K（自己認識の客観性）と N（誠実さ）は、伸びの対象にしない（点は基準のまま）
if (!defined('GROWTH_CATS'))       define('GROWTH_CATS', ['A', 'B', 'C', 'D', 'E', 'L', 'M']);
if (!defined('GROWTH_FIXED_CATS')) define('GROWTH_FIXED_CATS', ['K', 'N']);

// ---------------------------------------------------------------- 点の計算

/** 場面点 T（0〜100）：選択肢の点（0〜3）の平均 / 3 × 100。問題が無ければ null */
function growth_sjt_score(array $item_scores): ?float
{
    if (!$item_scores) return null;
    $sum = 0.0;
    foreach ($item_scores as $s) $sum += max(0, min(3, (int)$s));
    return round($sum / count($item_scores) / 3 * 100, 2);
}

/**
 * 基準点 B：診断が全問の人は、入会時の点を複写する。簡易25問・診断が無い人は、基準が薄いので、最初の場面点を使う（basis = short25 / sjt）。
 * @param ?float $copied 入会時の診断のカテゴリ点（無ければ null）
 * @param ?float $t0 最初の場面点
 */
function growth_base_score(string $basis, ?float $copied, ?float $t0): float
{
    if ($basis === 'full' && $copied !== null) return round($copied, 2);
    return round($t0 ?? 0.0, 2);
}

/**
 * 証拠 E：場面点の伸び（最初の場面チェックからの差）× 係数。下がったときは 0。
 * 再出題の問題が混ざる回は、さらに係数を掛ける
 */
function growth_evidence(float $t_now, float $t_first, bool $has_repeat = false): float
{
    $e = GROWTH_EVIDENCE_COEF * max(0.0, $t_now - $t_first);
    if ($has_repeat) $e *= GROWTH_REPEAT_COEF;
    return round($e, 2);
}

/** 許容 L：数える課題の数 × 1課題あたりの許容 */
function growth_allowance(int $counted_tasks, float $points): float
{
    return round(max(0, $counted_tasks) * max(0.0, $points), 2);
}

/** 伸び G：証拠と許容の小さいほう */
function growth_gain(float $e, float $l): float
{
    return round(min(max(0.0, $e), max(0.0, $l)), 2);
}

/** 認定点 A：min(100, B + G)。ただし前回の認定点を下回らない（表示のみ。測定値は履歴に残る） */
function growth_accepted(float $b, float $g, ?float $prev = null): float
{
    $a = min(100.0, $b + max(0.0, $g));
    if ($prev !== null) $a = max($a, $prev);
    return round($a, 2);
}

/**
 * 総合の認定点：Σ A × 正規化ウェイト。
 * @param array<string,float> $acc カテゴリ => 認定点（K・N は基準のまま）
 * @param array<string,float> $weights カテゴリ => ウェイト（ScoringEngine::getNormWeights。合計 100）。acc に無いカテゴリは外し、残りで割り直す
 */
function growth_total(array $acc, array $weights): float
{
    $sum = 0.0; $wsum = 0.0;
    foreach ($weights as $c => $w) {
        if (!isset($acc[$c])) continue;
        $sum += (float)$acc[$c] * (float)$w;
        $wsum += (float)$w;
    }
    return $wsum > 0 ? round($sum / $wsum, 2) : 0.0;
}

/**
 * 伸びの許容に数える課題の数。週ごとに、最大 $cap 個まで（まとめ打ち対策）
 * @param string[] $pass_weeks 合格した課題ごとの、合格した週のキー
 */
function growth_counted_cap(array $pass_weeks, int $cap = GROWTH_WEEK_COUNT_MAX): int
{
    $by = [];
    foreach ($pass_weeks as $w) $by[(string)$w] = ($by[(string)$w] ?? 0) + 1;
    $n = 0;
    foreach ($by as $c) $n += min($c, $cap);
    return $n;
}

/** その週に、まだ許容に数えられるか（すでに数えた数が上限未満か） */
function growth_week_slot_free(int $already_counted_in_week, int $cap = GROWTH_WEEK_COUNT_MAX): bool
{
    return $already_counted_in_week < $cap;
}

// ---------------------------------------------------------------- 今週の一歩

/**
 * 優先度の高い順にカテゴリを並べる。P = (100 − A) × 正規化ウェイト（対象の7つの中で割り直す）。同じ P はカテゴリの並び順
 * @param array<string,float> $acc カテゴリ => 認定点
 * @param array<string,float> $weights カテゴリ => ウェイト
 * @return string[]
 */
function growth_priority(array $acc, array $weights, array $cats = GROWTH_CATS): array
{
    $wsum = 0.0;
    foreach ($cats as $c) $wsum += (float)($weights[$c] ?? 0);
    $p = [];
    foreach ($cats as $i => $c) {
        $w = $wsum > 0 ? (float)($weights[$c] ?? 0) / $wsum : 1.0 / count($cats);
        $p[$c] = [(100.0 - (float)($acc[$c] ?? 0)) * $w, $i];
    }
    uasort($p, fn($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
    return array_keys($p);
}

/**
 * 優先順の中で、まだ終えていない単元を1つ選ぶ。単元が尽きたカテゴリは飛ばす。
 * @param string[] $order_cats 優先順のカテゴリ
 * @param array<string,string[]> $units_by_cat カテゴリ => 単元IDの並び
 * @param string[] $done 合格した単元ID
 * @param string[] $exclude 今は選ばない単元ID（今週見送ったもの）
 * @return ?array{0:string,1:string} [カテゴリ, 単元ID]
 */
function growth_next_unit(array $order_cats, array $units_by_cat, array $done, array $exclude = []): ?array
{
    foreach ($order_cats as $c) {
        foreach ($units_by_cat[$c] ?? [] as $u) {
            if (in_array($u, $done, true) || in_array($u, $exclude, true)) continue;
            return [$c, $u];
        }
    }
    return null;
}

/** 週のキー（月曜はじまり。例 2026W52）。habit_week_key() と同じ形 */
function growth_week_key(?int $ts = null): string
{
    return date('o', $ts ?? time()) . 'W' . date('W', $ts ?? time());
}

// ---------------------------------------------------------------- 再診断

/**
 * 再診断（伸びを確かめる）を開始・再開できるか。
 * $s: now(時刻), last_at(前回の完了したスナップショットの時刻。基準が無ければ null), days(間隔の日数), passed_tasks(合格した課題の合計),
 *     min_tasks, started_today(今日すでに始めたか), open_since(途中の再診断を始めた時刻。無ければ null)
 * 返り値: ['open'=>bool, 'resume'=>bool, 'reason'=>'ok'|'resume'|'no_baseline'|'few_tasks'|'too_early'|'today_done']
 */
function growth_retest_state(array $s): array
{
    $now = (int)$s['now'];
    $open_since = $s['open_since'] ?? null;
    if ($open_since !== null && !growth_retest_expired((int)$open_since, $now)) {
        return ['open' => true, 'resume' => true, 'reason' => 'resume'];
    }
    if (($s['last_at'] ?? null) === null) return ['open' => false, 'resume' => false, 'reason' => 'no_baseline'];
    if ((int)$s['passed_tasks'] < (int)($s['min_tasks'] ?? GROWTH_RETEST_MIN_TASKS)) return ['open' => false, 'resume' => false, 'reason' => 'few_tasks'];
    $days = (int)floor(($now - (int)$s['last_at']) / 86400);
    if ($days < (int)($s['days'] ?? GROWTH_RETEST_DAYS)) return ['open' => false, 'resume' => false, 'reason' => 'too_early'];
    if (!empty($s['started_today'])) return ['open' => false, 'resume' => false, 'reason' => 'today_done'];
    return ['open' => true, 'resume' => false, 'reason' => 'ok'];
}

/** 始めてから、期限（日数）を過ぎて無効になったか */
function growth_retest_expired(int $started_at, int $now, int $days = GROWTH_RETEST_EXPIRE_DAYS): bool
{
    return $now - $started_at > $days * 86400;
}

/**
 * 出題する問題を選ぶ。見たことのない問題を先に使い、足りなければ、見た問題から再出題する（再出題の印をつける）。
 * 順番は、呼び出し側が並べた $candidates の順（本番では、先にシャッフルしておく）
 * @param string[] $candidates 候補の問題ID
 * @param string[] $seen すでに出した問題ID（答えなかったものも含む）
 * @return array{ids:string[],repeat:string[]}
 */
function growth_pick_items(array $candidates, array $seen, int $n): array
{
    $fresh = []; $old = [];
    foreach ($candidates as $id) {
        if (in_array($id, $seen, true)) $old[] = $id; else $fresh[] = $id;
    }
    $ids = array_slice($fresh, 0, $n);
    $repeat = [];
    if (count($ids) < $n) {
        foreach (array_slice($old, 0, $n - count($ids)) as $id) { $ids[] = $id; $repeat[] = $id; }
    }
    return ['ids' => $ids, 'repeat' => $repeat];
}

/** 選択肢の並び（0..n-1 の順列）。$avoid と同じ並びは避ける（再出題のとき、順を入れ替える） */
function growth_shuffle_order(int $n, ?array $avoid = null): array
{
    $order = range(0, $n - 1);
    for ($i = 0; $i < 20; $i++) {
        shuffle($order);
        if ($avoid === null || $n < 2 || array_values($avoid) !== $order) return $order;
    }
    return array_reverse(range(0, $n - 1));
}

// ---------------------------------------------------------------- 課題

/** 文章の正規化：空白・句読点・記号を除く（同じ文章の判定用） */
function growth_normalize_answer(string $s): string
{
    $s = preg_replace('/[\s\p{P}\p{S}]+/u', '', $s) ?? '';
    return mb_strtolower($s);
}

function growth_answer_hash(string $s): string
{
    return sha1(growth_normalize_answer($s));
}

/** 課題文の丸写しか。課題文を丸ごと含む、または、回答の2文字ずつの並びの大半が課題文にある */
function growth_is_copy(string $answer, string $prompt): bool
{
    $a = growth_normalize_answer($answer);
    $p = growth_normalize_answer($prompt);
    if ($a === '' || $p === '') return false;
    if (mb_strpos($a, $p) !== false) return true;
    $pa = mb_str_split($p);
    $aa = mb_str_split($a);
    if (count($aa) < 4) return false;
    $set = [];
    for ($i = 0; $i + 1 < count($pa); $i++) $set[$pa[$i] . $pa[$i + 1]] = true;
    $hit = 0; $all = 0;
    for ($i = 0; $i + 1 < count($aa); $i++) {
        $all++;
        if (isset($set[$aa[$i] . $aa[$i + 1]])) $hit++;
    }
    return $all > 0 && $hit / $all >= 0.8;
}

/** 回答の文字数（前後の空白を除く）。範囲内なら null、外なら会員に見せる文 */
function growth_answer_length_error(string $answer): ?string
{
    $n = mb_strlen(trim($answer));
    if ($n < GROWTH_TASK_MIN_CHARS) return GROWTH_TASK_MIN_CHARS . '文字以上で書いてください（いまは ' . $n . '文字です）。';
    if ($n > GROWTH_TASK_MAX_CHARS) return GROWTH_TASK_MAX_CHARS . '文字以内にしてください（いまは ' . $n . '文字です）。';
    return null;
}

/** 観点（4つの はい/いいえ）から、合格か。観点の数が足りない・正しくないときは不合格 */
function growth_rubric_passed(array $rubric): bool
{
    if (count($rubric) !== 4) return false;
    return count(array_filter($rubric, fn($v) => $v === true)) >= GROWTH_PASS_MIN;
}

// ---------------------------------------------------------------- バッジ・見せ方

/**
 * 「◯◯の力が伸びた」バッジを出せるカテゴリか。再診断を1回終え、伸びが下限以上で、そのカテゴリの合格した課題が必要数以上
 */
function growth_badge_ok(bool $has_retest, float $gain, int $passed_tasks): bool
{
    return $has_retest && $gain >= GROWTH_BADGE_MIN_GAIN && $passed_tasks >= GROWTH_BADGE_MIN_TASKS;
}

/** 伸びの段階：'none'=まだ（再診断前・伸びなし）／'some'=少し伸びた／'clear'=はっきり伸びた */
function growth_gain_band(bool $has_retest, float $gain): string
{
    if (!$has_retest || $gain <= 0) return 'none';
    return $gain >= GROWTH_BADGE_MIN_GAIN ? 'clear' : 'some';
}

/** 設定値を範囲に収める */
function growth_clamp_int($v, int $min, int $max, int $default): int
{
    if (!is_numeric($v)) return $default;
    return max($min, min($max, (int)$v));
}
