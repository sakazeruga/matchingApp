<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');

function api_fail(int $code, string $msg): never
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

$pdo = get_pdo();
$me  = app_member($pdo);
if (!$me) api_fail(401, 'login');
if (!consent_has($pdo, (int)$me['applicant_id'])) api_fail(403, 'consent');
$mid = (int)$me['applicant_id'];

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : (string)($_GET['action'] ?? '');
$other  = (int)($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['to'] ?? 0) : ($_GET['with'] ?? 0));
if (!$other || $other === $mid) api_fail(400, 'invalid');
if (!app_is_match($pdo, $mid, $other)) api_fail(403, 'not_matched');
$sus = $pdo->prepare('SELECT suspended FROM members WHERE applicant_id = :o');
$sus->execute([':o' => $other]);
if ((int)$sus->fetchColumn() === 1) api_fail(403, 'unavailable');

$row = fn(array $m) => [
    'id'      => (int)$m['id'],
    'mine'    => (int)$m['from_id'] === $mid,
    'body'    => $m['body'],
    'created' => substr((string)$m['created_at'], 11, 5),
];

if ($action === 'send') {
    app_verify_csrf();
    $body = trim((string)($_POST['body'] ?? ''));
    if ($body === '' || mb_strlen($body) > 1000) api_fail(400, 'invalid_body');

    $recent = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE from_id = :f AND created_at > (NOW() - INTERVAL 1 MINUTE)');
    $recent->execute([':f' => $mid]);
    if ((int)$recent->fetchColumn() >= 20) api_fail(429, 'rate');

    $pdo->prepare('INSERT INTO messages (from_id, to_id, body) VALUES (:f, :t, :b)')->execute([':f' => $mid, ':t' => $other, ':b' => $body]);
    $id = (int)$pdo->lastInsertId();
    $st = $pdo->prepare('SELECT * FROM messages WHERE id = :id');
    $st->execute([':id' => $id]);
    echo json_encode(['message' => $row($st->fetch())]);
    exit;
}

if ($action === 'fetch') {
    $after = (int)($_GET['after'] ?? 0);
    $st = $pdo->prepare(
        'SELECT * FROM messages WHERE id > :after
           AND ((from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2)) ORDER BY id'
    );
    $st->execute([':after' => $after, ':a' => $mid, ':b' => $other, ':b2' => $other, ':a2' => $mid]);
    $msgs = $st->fetchAll();
    // はれるが同席して書いたメッセージ
    [$pa, $pb] = pair_ids($mid, $other);
    $hs = $pdo->prepare('SELECT id, body, created_at FROM hareru_posts WHERE a_id = :a AND b_id = :b AND id > :h ORDER BY id');
    $hs->execute([':a' => $pa, ':b' => $pb, ':h' => (int)($_GET['hafter'] ?? 0)]);
    $hareru = array_map(fn($p) => ['id' => (int)$p['id'], 'hareru' => true, 'mine' => false, 'body' => $p['body'], 'created' => substr((string)$p['created_at'], 11, 5)], $hs->fetchAll());
    if ($msgs) {
        $pdo->prepare('UPDATE messages SET read_at = NOW() WHERE from_id = :o AND to_id = :m AND read_at IS NULL')
            ->execute([':o' => $other, ':m' => $mid]);
    }
    echo json_encode(['messages' => array_map($row, $msgs), 'hareru' => $hareru]);
    exit;
}

api_fail(400, 'unknown_action');
