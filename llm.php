<?php
declare(strict_types=1);

// テキスト生成。LLM_PROVIDER に、試す順でカンマ区切りで並べる（例: 'cloudflare,openai'）。
// 先頭が失敗したら次へ進む。無料枠切れと分かったプロバイダは、その日のうち（UTC 0時まで）飛ばす。
// キー類は config.local.php の putenv(...) で渡す: OPENAI_API_KEY / CF_ACCOUNT_ID / CF_API_TOKEN
if (!defined('LLM_PROVIDER'))   define('LLM_PROVIDER', getenv('LLM_PROVIDER') ?: 'cloudflare,openai');
if (!defined('OPENAI_API_KEY')) define('OPENAI_API_KEY', getenv('OPENAI_API_KEY') ?: '');
if (!defined('OPENAI_MODEL'))   define('OPENAI_MODEL', getenv('OPENAI_MODEL') ?: 'gpt-6-luna');
if (!defined('CF_ACCOUNT_ID'))  define('CF_ACCOUNT_ID', getenv('CF_ACCOUNT_ID') ?: '');
if (!defined('CF_API_TOKEN'))   define('CF_API_TOKEN', getenv('CF_API_TOKEN') ?: '');
if (!defined('CF_MODEL'))       define('CF_MODEL', getenv('CF_MODEL') ?: '@cf/openai/gpt-oss-120b');
// モデル固有のパラメータ（プロバイダ名 => 配列）。例: ['openai' => ['reasoning_effort' => 'low']]
if (!defined('LLM_EXTRA'))      define('LLM_EXTRA', []);

function llm_skip_path(): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'amagumo_llm_skip.json';
}

function llm_skipped(string $provider): bool
{
    $d = json_decode((string)@file_get_contents(llm_skip_path()), true);
    return is_array($d) && (int)($d[$provider] ?? 0) > time();
}

function llm_skip_mark(string $provider, int $until): void
{
    $d = json_decode((string)@file_get_contents(llm_skip_path()), true);
    if (!is_array($d)) $d = [];
    $d[$provider] = $until;
    @file_put_contents(llm_skip_path(), json_encode($d), LOCK_EX);
}

/** 1つのプロバイダで呼ぶ。戻り値: ['text'] | ['error', 'quota' => bool, 'config' => bool] */
function llm_call_one(string $provider, string $system, array $contents, int $max_tokens, bool $json, int $timeout): array
{
    if ($provider === 'cloudflare') {
        if (CF_ACCOUNT_ID === '' || CF_API_TOKEN === '') return ['error' => 'no_key', 'config' => true];
        $url   = 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode(CF_ACCOUNT_ID) . '/ai/v1/chat/completions';
        $token = CF_API_TOKEN;
        $model = CF_MODEL;
        $cap   = 'max_tokens';
    } elseif ($provider === 'openai') {
        if (OPENAI_API_KEY === '') return ['error' => 'no_key', 'config' => true];
        $url   = 'https://api.openai.com/v1/chat/completions';
        $token = OPENAI_API_KEY;
        $model = OPENAI_MODEL;
        $cap   = 'max_completion_tokens';
    } else {
        return ['error' => "unknown provider: {$provider}", 'config' => true];
    }

    $messages = [['role' => 'system', 'content' => $system]];
    foreach ($contents as $c) {
        $messages[] = [
            'role'    => ($c['role'] ?? 'user') === 'model' ? 'assistant' : 'user',
            'content' => (string)($c['parts'][0]['text'] ?? ''),
        ];
    }

    // 推論モデルは、考える分も上限に含まれるため、余裕を持たせる（出力の長さはプロンプトで指示する）
    $body = ['model' => $model, 'messages' => $messages, $cap => max(1500, $max_tokens * 4)];
    if ($json) $body['response_format'] = ['type' => 'json_object'];
    $body = array_merge($body, LLM_EXTRA[$provider] ?? []);

    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nAuthorization: Bearer {$token}\r\n",
        'content'       => json_encode($body, JSON_UNESCAPED_UNICODE),
        'timeout'       => $timeout,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) return ['error' => 'connection failed'];

    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $status = (int)$m[1];

    $data = json_decode($resp, true);
    $text = trim((string)($data['choices'][0]['message']['content'] ?? ''));
    if ($text !== '') return ['text' => $text];

    $why = (string)($data['error']['message'] ?? ($data['errors'][0]['message'] ?? ('empty (finish_reason=' . ($data['choices'][0]['finish_reason'] ?? '?') . ')')));
    // 無料枠・課金枠が尽きたときのメッセージだけを「枠切れ」とみなす（一時的なレート制限は含めない）
    $quota = (bool)preg_match('/neurons|daily free allocation|insufficient_quota|exceeded your current quota|billing/i', $why);
    return ['error' => $why, 'quota' => $quota, 'status' => $status];
}

/**
 * $contents は Gemini 形式（role: user|model, parts[0].text）のまま受け取る。
 * 戻り値: ['text' => string, 'provider' => string] または ['error' => string]
 * どのプロバイダにも Gemini（無料枠）は含めない。内容が黙って無料枠へ流れないようにする
 */
function llm_call(string $system, array $contents, int $max_tokens, bool $json = false, int $timeout = 30): array
{
    $all = array_values(array_filter(array_map('trim', explode(',', LLM_PROVIDER))));
    if (!$all) $all = ['openai'];
    $active = array_values(array_filter($all, fn($p) => !llm_skipped($p)));
    if (!$active) $active = $all;   // 全部飛ばし状態でも、諦めずに試す

    $last = ['error' => 'no_provider'];
    foreach ($active as $p) {
        $r = llm_call_one($p, $system, $contents, $max_tokens, $json, $timeout);
        if (isset($r['text'])) return ['text' => $r['text'], 'provider' => $p];
        $last = $r;
        if (!empty($r['config'])) {
            error_log("llm_call[{$p}]: {$r['error']}（設定を確認）");
            continue;
        }
        error_log("llm_call[{$p}]: {$r['error']}");
        if (!empty($r['quota'])) {
            // Cloudflare は UTC 0時にリセット。それ以外は1時間後に再試行
            $until = $p === 'cloudflare'
                ? (new DateTime('tomorrow', new DateTimeZone('UTC')))->getTimestamp()
                : time() + 3600;
            llm_skip_mark($p, $until);
        }
    }
    return ['error' => (string)($last['error'] ?? 'failed')];
}
