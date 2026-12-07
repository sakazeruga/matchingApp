<?php
declare(strict_types=1);

// スタディオン連携（仕様: tools/studion/integration_spec.md）。
// 署名の鍵は config.local.php の putenv('STUDION_SECRET=...') で渡す（64桁の16進を、文字列のまま HMAC の鍵に使う）
if (!defined('STUDION_API_BASE')) define('STUDION_API_BASE', rtrim((string)(getenv('STUDION_API_BASE') ?: 'https://studion-analytics.sakazeruga.workers.dev'), '/'));
if (!defined('STUDION_NORN'))     define('STUDION_NORN', getenv('STUDION_NORN') ?: '雨雲はれる');
if (!defined('STUDION_SECRET'))   define('STUDION_SECRET', getenv('STUDION_SECRET') ?: '');
if (!defined('STUDION_PATH_ACCOUNTS')) define('STUDION_PATH_ACCOUNTS', '/partner/org/accounts');
if (!defined('STUDION_PATH_RECORDS'))  define('STUDION_PATH_RECORDS', '/partner/org/records');
define('STUDION_CASES_FILE', __DIR__ . '/data/studion_cases.json');
define('STUDION_POINTS', ['ok' => 3, 'near' => 1, 'ng' => 0]);
define('STUDION_POWERS', [
    'listen'     => '傾聴',
    'chat'       => 'くだらない話',
    'joy-sorrow' => '喜びと悲しみ',
    'amae'       => '甘えを手放す',
    'emotion'    => '感情を整える',
    'playful'    => '可愛げと余裕',
    'lose'       => '負ける勇気',
    'freedom'    => '相手の自由を尊重',
]);

function studion_enabled(): bool
{
    return STUDION_API_BASE !== '' && STUDION_NORN !== '' && STUDION_SECRET !== '';
}

/**
 * 署名つきでスタディオンを呼ぶ。戻り値: ['status' => int, 'data' => array|null, 'error' => ?string]
 * 通信の失敗と 500 番台は、同じリクエストIDと本文で送り直す（スタディオンは同じIDを二重に実行しない）
 */
function studion_request(string $path, array $body, int $timeout = 20): array
{
    if (!studion_enabled()) return ['status' => 0, 'data' => null, 'error' => 'not_configured'];
    $json = json_encode($body, JSON_UNESCAPED_UNICODE);
    $b    = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $rid  = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    for ($try = 0; ; $try++) {
        $r = studion_send($path, $json, $rid, $timeout);
        if ($try >= 2 || ($r['status'] !== 0 && $r['status'] < 500)) return $r;
        usleep(500000 * ($try + 1));
    }
}

function studion_send(string $path, string $json, string $rid, int $timeout): array
{
    $ts   = (string)(int)floor(microtime(true) * 1000);
    $sig  = hash_hmac('sha256', implode("\n", [$ts, $rid, 'POST', $path, hash('sha256', $json)]), STUDION_SECRET);

    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nX-Partner-Org: " . rawurlencode(STUDION_NORN)
                         . "\r\nX-Timestamp: {$ts}\r\nX-Request-Id: {$rid}\r\nX-Signature: {$sig}\r\n",
        'content'       => $json,
        'timeout'       => $timeout,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents(STUDION_API_BASE . $path, false, $ctx);
    if ($resp === false) return ['status' => 0, 'data' => null, 'error' => 'connection_failed'];
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\b/', $http_response_header[0], $m)) $status = (int)$m[1];
    $data = json_decode($resp, true);
    $err  = $status === 200 && is_array($data) ? null : (string)(is_array($data) ? ($data['error'] ?? "http_{$status}") : "http_{$status}");
    return ['status' => $status, 'data' => is_array($data) ? $data : null, 'error' => $err];
}

/** 名簿の操作を1件。戻り値: エラーコード、成功なら null */
function studion_account_call(array $op): ?string
{
    $r = studion_request(STUDION_PATH_ACCOUNTS, ['accounts' => [$op]]);
    if ($r['error'] !== null) return $r['error'];
    $res = $r['data']['results'][0] ?? null;
    if (!is_array($res)) return 'bad_response';
    return isset($res['error']) ? (string)$res['error'] : null;
}

function studion_random(string $chars, int $len): string
{
    $s = '';
    $max = strlen($chars) - 1;
    for ($i = 0; $i < $len; $i++) $s .= $chars[random_int(0, $max)];
    return $s;
}

function studion_account(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM studion_accounts WHERE applicant_id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: null;
}

/**
 * ログイン情報を発行する（初回は作成、2回目以降はパスワードの差し替え）。
 * パスワードは保存しない。戻り値: ['loginId', 'password'] または ['error']
 */
function studion_issue(PDO $pdo, int $id): array
{
    $acc = studion_account($pdo, $id);
    $password = studion_random('ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789', 16);
    if ($acc) {
        if ($acc['status'] !== 'active') return ['error' => 'disabled'];
        $err = studion_account_call(['action' => 'reset_password', 'loginId' => $acc['login_id'], 'password' => $password]);
        return $err === null ? ['loginId' => $acc['login_id'], 'password' => $password] : ['error' => $err];
    }
    for ($i = 0; $i < 3; $i++) {
        $login = 'hr' . studion_random('abcdefghijkmnpqrstuvwxyz23456789', 8);
        $err = studion_account_call(['action' => 'create', 'loginId' => $login, 'password' => $password]);
        if ($err !== 'already_exists') break;
    }
    if ($err !== null) return ['error' => $err];
    $pdo->prepare('INSERT INTO studion_accounts (applicant_id, login_id) VALUES (:id, :l)')->execute([':id' => $id, ':l' => $login]);
    return ['loginId' => $login, 'password' => $password];
}

/** 停止（解約）・再開（再契約）。戻り値: エラーコード、成功なら null */
function studion_set_active(PDO $pdo, int $id, bool $active): ?string
{
    $acc = studion_account($pdo, $id);
    if (!$acc) return null;
    $err = studion_account_call(['action' => $active ? 'enable' : 'disable', 'loginId' => $acc['login_id']]);
    if ($err !== null) return $err;
    $pdo->prepare('UPDATE studion_accounts SET status = :s WHERE applicant_id = :id')
        ->execute([':s' => $active ? 'active' : 'disabled', ':id' => $id]);
    return null;
}

/** 退会: スタディオン側の学習者と記録を消してから、こちらの記録を消す */
function studion_delete(PDO $pdo, int $id): ?string
{
    $acc = studion_account($pdo, $id);
    if (!$acc) return null;
    $err = studion_account_call(['action' => 'delete', 'loginId' => $acc['login_id']]);
    if ($err !== null && $err !== 'not_found') return $err;
    $pdo->prepare('DELETE FROM case_results WHERE applicant_id = :id')->execute([':id' => $id]);
    $pdo->prepare('DELETE FROM studion_accounts WHERE applicant_id = :id')->execute([':id' => $id]);
    return null;
}

/** 問題のマスターを、caseId => ['power', 'grades'] で返す */
function studion_case_map(): array
{
    $d = json_decode((string)@file_get_contents(STUDION_CASES_FILE), true);
    $map = [];
    foreach ($d['cases'] ?? [] as $c) {
        $map[(string)$c['caseId']] = [
            'power'  => (string)$c['power'],
            'grades' => array_map(fn($x) => (string)$x['grade'], $c['choices']),
        ];
    }
    return $map;
}

/** 回答の記録を取り込む。戻り値: 取り込んだ件数、または ['error'] */
function studion_sync(PDO $pdo, int $max_pages = 20)
{
    $cases = studion_case_map();
    $logins = [];
    foreach ($pdo->query('SELECT applicant_id, login_id FROM studion_accounts')->fetchAll() as $r) {
        $logins[$r['login_id']] = (int)$r['applicant_id'];
    }
    $since = (int)($pdo->query("SELECT v FROM admin_settings WHERE k = 'studion_since'")->fetchColumn() ?: 0);
    $ins = $pdo->prepare(
        'INSERT IGNORE INTO case_results (record_id, applicant_id, case_id, power, choice_index, grade, answered_ms)
         VALUES (:r, :a, :c, :p, :i, :g, :t)'
    );
    $save = $pdo->prepare("INSERT INTO admin_settings (k, v) VALUES ('studion_since', :v) ON DUPLICATE KEY UPDATE v = VALUES(v)");

    $count = 0;
    for ($page = 0; $page < $max_pages; $page++) {
        $r = studion_request(STUDION_PATH_RECORDS, ['sinceRecordId' => $since, 'limit' => 500]);
        if ($r['error'] !== null) return ['error' => $r['error']];
        foreach ($r['data']['records'] ?? [] as $e) {
            $case = $cases[(string)($e['caseId'] ?? '')] ?? null;
            $aid  = $logins[(string)($e['loginId'] ?? '')] ?? null;
            $idx  = $e['choiceIndex'] ?? null;
            if (!$case || !$aid || !empty($e['timeout']) || !is_int($idx) || !isset($case['grades'][$idx])) continue;
            $ins->execute([
                ':r' => (int)$e['recordId'], ':a' => $aid, ':c' => (string)$e['caseId'], ':p' => $case['power'],
                ':i' => $idx, ':g' => $case['grades'][$idx], ':t' => (int)($e['ts'] ?? 0),
            ]);
            $count += $ins->rowCount();
        }
        $next = (int)($r['data']['nextSinceRecordId'] ?? $since);
        if ($next > $since) {
            $since = $next;
            $save->execute([':v' => (string)$since]);
        }
        if (empty($r['data']['hasMore'])) break;
    }
    return $count;
}

/** 8つの力のメーター。同じ問題は、最新の1回だけを数える */
function studion_meters(PDO $pdo, int $id): array
{
    $st = $pdo->prepare(
        'SELECT r.power, r.grade FROM case_results r
         JOIN (SELECT case_id, MAX(record_id) AS rid FROM case_results WHERE applicant_id = :a GROUP BY case_id) last
           ON last.rid = r.record_id'
    );
    $st->execute([':a' => $id]);
    $out = array_fill_keys(array_keys(STUDION_POWERS), ['points' => 0, 'solved' => 0]);
    foreach ($st->fetchAll() as $row) {
        if (!isset($out[$row['power']])) continue;
        $out[$row['power']]['points'] += STUDION_POINTS[$row['grade']] ?? 0;
        $out[$row['power']]['solved']++;
    }
    return $out;
}
