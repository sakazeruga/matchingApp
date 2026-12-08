<?php
declare(strict_types=1);

// デモIDは、管理画面にログインしている人だけが使える（誰でも使えると、デモ会員の乗っ取りやリセットができてしまう）
function member_demo(int $id): ?array
{
    if (empty($_SESSION['admin_logged_in'])) return null;
    return MEMBER_DEMO[$id] ?? null;
}

function member_band(array $totals, bool $has_warning): string
{
    if ($has_warning) return 'low';
    $avg = (($totals['love_score'] ?? 0) + ($totals['cute_score'] ?? 0)) / 2;
    if ($avg >= MEMBER_HIGH_MIN) return 'high';
    if ($avg >= MEMBER_MID_MIN)  return 'mid';
    return 'low';
}

// 挨拶の定型文ファイル（default / female / retry）
function greeting_path(string $kind): string
{
    $name = ['female' => 'greeting_female.txt', 'retry' => 'greeting_retry.txt'][$kind] ?? 'greeting.txt';
    return __DIR__ . '/' . $name;
}

function member_sync_session(int $id, string $band, bool $paid): void
{
    $_SESSION["member_{$id}"] = ['band' => $band, 'paid' => $paid];
}

function member_status(string $plan, string $band, bool $paid, int $turn, int $turn_max, string $greeting): array
{
    $browser  = $band === 'high' && !$paid;   // 有料会員になったら、スコア帯に関わらず Gemini の音声
    $free_tts = !$paid && $band !== 'high';
    $next = $browser ? [] : array_keys(tts_pick_models($paid));
    $want_debug = !empty($_SESSION['admin_logged_in']) && (isset($_GET['debug']) || ($_POST['debug'] ?? '') === '1');
    return [
        'plan'      => $plan,
        'turn'      => $turn,
        'turn_max'  => $turn_max,
        'greeting'  => $greeting,
        'tts_mode'  => $browser ? 'browser' : 'gemini',
        'tts_model' => $next ? $next[0] : null,
        'tts_left'  => $free_tts ? tts_quota_left() : null,
        'tts_limit' => tts_daily_limit(),
        'debug'     => $want_debug ? usage_snapshot() : null,
    ];
}

// ---- Gemini 無料枠の日次カウンタ（モデル別。太平洋時間で日付切替。サーバーの一時ファイルに保存） ----

function usage_mutate(?callable $fn = null): array
{
    $path  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'amagumo_usage.json';
    $today = (new DateTime('now', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    $blank = ['date' => $today, 'models' => [], 'dead' => [], 'chat' => 0];
    $f = @fopen($path, 'c+');
    if (!$f) return $blank;
    flock($f, LOCK_EX);
    $d = json_decode((string)stream_get_contents($f), true);
    if (!is_array($d) || ($d['date'] ?? '') !== $today) {
        $dead = (is_array($d) && is_array($d['dead'] ?? null)) ? $d['dead'] : [];
        $d = $blank;
        $d['dead'] = $dead;
    }
    $d += $blank;
    if ($fn) {
        $fn($d);
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode($d));
    }
    flock($f, LOCK_UN);
    fclose($f);
    return $d;
}

function tts_daily_limit(): int
{
    $n = 0;
    foreach (GEMINI_TTS_MODELS as $m) $n += $m['rpd'];
    return $n;
}

// 今使えるモデルを優先順に返す。$ignore_limit=true なら日次上限を無視（有料用）
function tts_pick_models(bool $ignore_limit = false): array
{
    $d   = usage_mutate();
    $now = time();
    $out = [];
    foreach (GEMINI_TTS_MODELS as $id => $cfg) {
        if (($d['dead'][$id] ?? 0) > $now) continue;
        if (!$ignore_limit && ($d['models'][$id] ?? 0) >= $cfg['rpd']) continue;
        $out[$id] = $cfg;
    }
    return $out;
}

function tts_note_success(string $model): void
{
    usage_mutate(function (array &$d) use ($model) { $d['models'][$model] = ($d['models'][$model] ?? 0) + 1; });
}

function tts_mark_exhausted(string $model): void
{
    $rpd = GEMINI_TTS_MODELS[$model]['rpd'] ?? 0;
    usage_mutate(function (array &$d) use ($model, $rpd) { $d['models'][$model] = max($d['models'][$model] ?? 0, $rpd); });
}

function tts_mark_dead(string $model, int $seconds = 3600): void
{
    usage_mutate(function (array &$d) use ($model, $seconds) { $d['dead'][$model] = time() + $seconds; });
}

function chat_usage_bump(): void
{
    usage_mutate(function (array &$d) { $d['chat'] = ($d['chat'] ?? 0) + 1; });
}

function tts_quota_left(): int
{
    $d    = usage_mutate();
    $now  = time();
    $left = 0;
    foreach (GEMINI_TTS_MODELS as $id => $cfg) {
        if (($d['dead'][$id] ?? 0) > $now) continue;
        $left += max(0, $cfg['rpd'] - ($d['models'][$id] ?? 0));
    }
    return $left;
}

// デバッグ用: アプリ全体の本日の使用状況
function usage_snapshot(): array
{
    $d    = usage_mutate();
    $now  = time();
    $used = 0;
    $rows = [];
    foreach (GEMINI_TTS_MODELS as $id => $cfg) {
        $c = (int)($d['models'][$id] ?? 0);
        $used += $c;
        $rows[] = [
            'model' => $id,
            'used'  => $c,
            'rpd'   => $cfg['rpd'],
            'dead'  => ($d['dead'][$id] ?? 0) > $now,
        ];
    }
    $reset = new DateTime('tomorrow midnight', new DateTimeZone('America/Los_Angeles'));
    $reset->setTimezone(new DateTimeZone('Asia/Tokyo'));
    return [
        'tts_used'  => $used,
        'tts_limit' => tts_daily_limit(),
        'tts_left'  => tts_quota_left(),
        'models'    => $rows,
        'chat_used' => (int)($d['chat'] ?? 0),
        'reset_jst' => $reset->format('H:i'),
    ];
}
