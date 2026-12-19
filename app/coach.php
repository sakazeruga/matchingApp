<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');

function coach_fail(int $code, string $msg): never
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

$pdo = get_pdo();
$me  = app_member($pdo);
if (!$me) coach_fail(401, 'login');
if (!consent_has($pdo, (int)$me['applicant_id'])) coach_fail(403, 'consent');
$mid = (int)$me['applicant_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') coach_fail(405, 'method');
app_verify_csrf();

$other  = (int)($_POST['with'] ?? 0);
$action = (string)($_POST['action'] ?? '');
if (!$other || $other === $mid || !in_array($action, ['opener', 'questions', 'chat', 'couple', 'date'], true)) coach_fail(400, 'invalid');
if (!app_is_match($pdo, $mid, $other)) coach_fail(403, 'not_matched');

$st = $pdo->prepare('SELECT m.bio, m.seeking, m.age_range, m.area, m.traits, m.suspended, a.nickname FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id = :id');
$st->execute([':id' => $other]);
$p = $st->fetch();
if (!$p || (int)$p['suspended'] === 1) coach_fail(403, 'unavailable');

// 1日の利用回数の上限（セッション単位）
$day_key = 'coach_n_' . date('Ymd');
$n = (int)($_SESSION[$day_key] ?? 0);
if ($n >= 60) coach_fail(429, 'limit');
$_SESSION[$day_key] = $n + 1;

// 直近のやり取り
$recent = [];
$st2 = $pdo->prepare('SELECT from_id, body FROM messages WHERE (from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2) ORDER BY id DESC LIMIT 12');
$st2->execute([':a' => $mid, ':b' => $other, ':b2' => $other, ':a2' => $mid]);
foreach (array_reverse($st2->fetchAll()) as $m) {
    $recent[] = ((int)$m['from_id'] === $mid ? 'あなた' : $p['nickname']) . '：' . mb_substr((string)$m['body'], 0, 200);
}
$talk = $recent ? implode("\n", $recent) : '（まだメッセージはありません）';

$traits    = json_decode((string)$p['traits'], true) ?: [];
$strengths = implode('／', array_slice((array)($traits['strengths'] ?? []), 0, 3));

$mine = mb_substr((string)$me['bio'], 0, 300);

// ふたりの関係と、最近のデート（交際後の相談でも使う）
$pair_row = pair_get($pdo, $mid, $other);
$rel_label = pair_status_label((string)$pair_row['status']);
$rel_line  = $rel_label !== '' ? "ふたりは{$rel_label}です（" . substr((string)$pair_row['status_at'], 0, 10) . 'から）。交際後の関係づくりの相談にも乗ります。' : 'ふたりはマッチしたところで、まだ交際はしていません。';
$date_lines = [];
foreach (dates_for_pair($pdo, $mid, $other, 3) as $d) {
    $date_lines[] = date_label((string)$d['starts_at']) . '／' . $d['place'] . '（' . ($d['status'] === 'agreed' ? '決定' : '提案中') . '）';
}
$dates_text = $date_lines ? implode("\n", $date_lines) : '（まだありません）';
$nick = $me['nickname'];
$pn   = $p['nickname'];

$system = <<<SYS
あなたは「雨雲はれる」という名のAIカウンセラーです（読み：あまぐも はれる。名前を変形しない。自分のことは「わたし」と呼ぶ）。
マッチングアプリの会員の{$nick}さんが、マッチしたお相手の{$pn}さんとのやり取りで迷ったときに、横で相談に乗ります。

【守ること】
- 友だちのような標準語、敬語なし、絵文字なし。短く、具体的に
- 相手を操る・駆け引きする・嫉妬をあおる・追い詰める助言は、絶対にしない。誠実さと安全を最優先にする
- お相手のプロフィールと、実際の会話にあることだけをもとに話す。会話にないことを、推測で断定しない
- 住所・勤務先・連絡先を、早く教えるようには勧めない。会うなら、人の多い昼間の場所を勧める
- 攻撃的・危険な様子があれば、無理をしなくてよいと伝え、ブロックや通報も選べることを添える
- 返信の文面は「案」として出し、「自分の言葉に直してね」と添える（代筆ではない）

【{$nick}さんのプロフィール】
{$mine}

【お相手：{$pn}さん（{$p['age_range']}・{$p['area']}）】
自己紹介: {$p['bio']}
望む相手: {$p['seeking']}
魅力: {$strengths}

【ふたりの関係】
{$rel_line}
デートの約束：
{$dates_text}

【これまでのやり取り（古い順）】
{$talk}
SYS;

if ($action === 'opener') {
    $user = "最初の一言の案を3つ、番号つきで出して。お相手のプロフィールに触れて、1案は60字以内、質問で終わる形にして。";
    $contents = [['role' => 'user', 'parts' => [['text' => $user]]]];
} elseif ($action === 'questions') {
    $user = "会う前に聞いておくと良い質問を、3つ、番号つきで出して。お相手のプロフィールと、ここまでの会話に合わせて、価値観・関係の進め方・安心して会えるか、が自然に分かるものにして。1つ60字以内。";
    $contents = [['role' => 'user', 'parts' => [['text' => $user]]]];
} elseif ($action === 'couple') {
    $user = "ふたりの関係を、もっと良くするためにできることを聞きたい。最近のやり取りから、うまくいっている点を1つと、すれ違いが起きそうな点を1つ、やさしく教えて。最後に、今週ためせる小さな行動を1つ。";
    $contents = [['role' => 'user', 'parts' => [['text' => $user]]]];
} elseif ($action === 'date') {
    $user = "次のデートの行き先と過ごし方の案を3つ、番号つきで出して。ふたりのプロフィールと会話に合わせて、はじめてなら人の多い昼間の場所、2時間くらいで終われるものにして。1つ60字以内。";
    $contents = [['role' => 'user', 'parts' => [['text' => $user]]]];
} else {
    $msg = trim((string)($_POST['message'] ?? ''));
    if ($msg === '' || mb_strlen($msg) > 500) coach_fail(400, 'invalid_message');
    $hkey = "coach_h_{$mid}_{$other}";
    $hist = array_slice($_SESSION[$hkey] ?? [], -10);
    $contents = $hist;
    $contents[] = ['role' => 'user', 'parts' => [['text' => $msg]]];
}

$reply = llm_text($system, $contents, 600);
if ($reply === null) coach_fail(502, 'api_error');

if ($action === 'chat') {
    $hist[] = ['role' => 'user', 'parts' => [['text' => $msg]]];
    $hist[] = ['role' => 'model', 'parts' => [['text' => $reply]]];
    $_SESSION[$hkey] = $hist;
}
echo json_encode(['reply' => $reply]);
