<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/membership.php';

if (session_status() === PHP_SESSION_NONE) session_start();

function tts_fail(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg]);
    exit;
}

function tts_send_wav(string $wav, ?string $model = null): never
{
    header('X-Tts-Left: ' . tts_quota_left());
    if ($model !== null) header('X-Tts-Model: ' . $model);
    header('Content-Type: audio/wav');
    header('Content-Length: ' . strlen($wav));
    header('Cache-Control: no-store');
    echo $wav;
    exit;
}

function pcm_to_wav(string $pcm, int $rate = 24000): string
{
    $len = strlen($pcm);
    return 'RIFF' . pack('V', 36 + $len) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16) . 'data' . pack('V', $len) . $pcm;
}

// 1モデルに1回リクエストする。成功なら ['wav'=>...]、失敗なら ['err'=>'daily'|'rate'|'bad'|'other', 'detail'=>...]
function tts_call(string $model, array $cfg, string $text, string $style, string $voice): array
{
    $base = 'https://generativelanguage.googleapis.com/v1beta/';
    if ($cfg['api'] === 'interactions') {
        $url  = $base . 'interactions';
        $body = [
            'model' => $model,
            'input' => [[
                'type'    => 'user_input',
                'content' => [[
                    'type'        => 'text',
                    'text'        => $text,
                    'annotations' => [['type' => 'speech_metadata', 'style' => $style]],
                ]],
            ]],
            'response_format'   => ['type' => 'audio'],
            'generation_config' => ['speech_config' => [['voice' => $voice]]],
        ];
    } else {
        $url  = $base . 'models/' . $model . ':generateContent';
        $body = [
            'contents' => [['parts' => [['text' => "Say the following in Japanese, in a {$style} tone: " . $text]]]],
            'generationConfig' => [
                'responseModalities' => ['AUDIO'],
                'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]],
            ],
        ];
    }

    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nx-goog-api-key: " . GEMINI_API_KEY . "\r\n",
        'content'       => json_encode($body, JSON_UNESCAPED_UNICODE),
        'timeout'       => 30,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) return ['err' => 'other', 'detail' => 'connection'];

    $status = 0;
    if (preg_match('#^HTTP/\S+\s+(\d+)#', (string)($http_response_header[0] ?? ''), $m)) $status = (int)$m[1];
    if ($status === 429) {
        return ['err' => stripos($resp, 'perday') !== false ? 'daily' : 'rate', 'detail' => substr($resp, 0, 200)];
    }
    if ($status >= 400 && $status < 500) return ['err' => 'bad', 'detail' => substr($resp, 0, 200)];

    $data = json_decode($resp, true);
    $b64  = null;
    $rate = 24000;
    if ($cfg['api'] === 'interactions') {
        foreach (($data['steps'] ?? []) as $step) {
            if (($step['type'] ?? '') !== 'model_output') continue;
            foreach (($step['content'] ?? []) as $c) {
                if (($c['type'] ?? '') === 'audio' && !empty($c['data'])) $b64 = $c['data'];
            }
        }
    } else {
        $part = $data['candidates'][0]['content']['parts'][0]['inlineData'] ?? null;
        if ($part && !empty($part['data'])) {
            $b64 = $part['data'];
            if (preg_match('/rate=(\d+)/', (string)($part['mimeType'] ?? ''), $m)) $rate = (int)$m[1];
        }
    }
    if ($b64 === null) return ['err' => 'other', 'detail' => substr((string)($data['error']['message'] ?? $resp), 0, 200)];

    $raw = base64_decode($b64, true);
    if ($raw === false) return ['err' => 'other', 'detail' => 'decode'];
    return ['wav' => substr($raw, 0, 4) === 'RIFF' ? $raw : pcm_to_wav($raw, $rate)];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') tts_fail(405, 'method');

$applicant_id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
if (!$applicant_id || (int)($_SESSION['applicant_id'] ?? 0) !== $applicant_id) tts_fail(403, 'forbidden');

$member = $_SESSION["member_{$applicant_id}"] ?? null;
if (!$member || ($member['band'] === 'high' && !$member['paid'])) tts_fail(403, 'browser_only');

$styles = GEMINI_TTS_STYLES;
$greeting_kind = (string)($_POST['greeting'] ?? '');
$is_greeting   = in_array($greeting_kind, ['default', 'female', 'retry'], true);
$voices = ['Kore','Aoede','Leda','Zephyr','Puck','Charon','Fenrir','Orus','Callirrhoe','Autonoe','Despina','Erinome','Laomedeia','Achernar','Sulafat','Vindemiatrix','Gacrux'];
$voice  = (string)($_POST['voice'] ?? '');
if (!in_array($voice, $voices, true)) $voice = GEMINI_TTS_VOICE;

$greeting_file = null;
if ($is_greeting) {
    // 挨拶は固定文・固定の声。初回だけ生成して保存し、以降は保存したファイルを返す
    $text  = trim((string)@file_get_contents(greeting_path($greeting_kind)));
    $voice = GEMINI_TTS_VOICE;
    $style = $styles['bright'] ?? GEMINI_TTS_STYLE;
    $hash  = substr(sha1($voice . '|' . $style . '|' . $text), 0, 10);
    $greeting_file = __DIR__ . '/audio/greeting_' . $hash . '.wav';
    if (is_file($greeting_file)) tts_send_wav((string)file_get_contents($greeting_file));
} else {
    $text  = trim((string)($_POST['text'] ?? ''));
    $text  = trim(preg_replace('/\[(?:END|MOOD)(?::[^\]]*)?\]/u', '', $text));
    $mood  = (string)($_POST['mood'] ?? '');
    $style = $styles[$mood] ?? GEMINI_TTS_STYLE;
}
if ($text === '' || mb_strlen($text) > 500) tts_fail(400, 'invalid');

$candidates = tts_pick_models((bool)$member['paid']);
if (!$candidates) {
    header('X-Tts-Left: 0');
    tts_fail(429, 'quota');
}

$used = $_SESSION['tts_count'] ?? 0;
if ($used >= GEMINI_TTS_MAX_PER_SESSION) tts_fail(429, 'limit');
$_SESSION['tts_count'] = $used + 1;
session_write_close();

if (GEMINI_API_KEY === '') tts_fail(500, 'no_key');

$wav = null;
$used_model = null;
$saw_rate = false;
$last_detail = '';
foreach ($candidates as $model => $cfg) {
    $r = tts_call($model, $cfg, $text, $style, $voice);
    if (isset($r['wav'])) {
        tts_note_success($model);
        $wav = $r['wav'];
        $used_model = $model;
        break;
    }
    $last_detail = $model . ': ' . ($r['detail'] ?? '');
    error_log("tts[{$model}] {$r['err']} " . ($r['detail'] ?? ''));
    if ($r['err'] === 'daily') tts_mark_exhausted($model);
    elseif ($r['err'] === 'bad') tts_mark_dead($model);
    elseif ($r['err'] === 'rate') $saw_rate = true;
}

if ($wav === null) {
    if ($saw_rate) tts_fail(503, 'busy');
    if (!tts_pick_models((bool)$member['paid'])) {
        header('X-Tts-Left: 0');
        tts_fail(429, 'quota');
    }
    tts_fail(502, 'failed: ' . $last_detail);
}

if ($greeting_file !== null) {
    @mkdir(dirname($greeting_file), 0755, true);
    if (@file_put_contents($greeting_file, $wav) === false) error_log('tts: could not save greeting file');
}

tts_send_wav($wav, $used_model);
