<?php
declare(strict_types=1);
// マッチしたふたりのトークでの操作：はれるの同席、デートの約束と当日の確認・ふりかえり、交際・成婚の報告
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: matches.php'); exit; }
app_verify_csrf();

$other  = (int)($_POST['with'] ?? 0);
$action = (string)($_POST['action'] ?? '');
if (!$other || $other === $mid || !app_is_match($pdo, $mid, $other)) {
    app_set_flash(false, 'マッチしている相手とのトークでだけ使えます。');
    header('Location: matches.php');
    exit;
}
$back = 'chat.php?with=' . $other;
[$a, $b] = pair_ids($mid, $other);
pair_touch($pdo, $mid, $other);
$pair = pair_get($pdo, $mid, $other);
$my_col = $a === $mid ? 'hareru_a' : 'hareru_b';

function room_done(string $back, bool $ok, string $msg, string $anchor = ''): never
{
    app_set_flash($ok, $msg);
    header('Location: ' . $back . ($anchor !== '' ? '#' . $anchor : ''));
    exit;
}

$name_st = $pdo->prepare('SELECT nickname FROM applicants WHERE id = :id');
$name_st->execute([':id' => $other]);
$other_name = (string)$name_st->fetchColumn();

switch ($action) {

// ---- はれるの同席
case 'hareru_on':
case 'hareru_off':
    $on = $action === 'hareru_on' ? 1 : 0;
    $pdo->prepare("UPDATE pairs SET {$my_col} = :v WHERE a_id = :a AND b_id = :b")->execute([':v' => $on, ':a' => $a, ':b' => $b]);
    [, $theirs] = pair_hareru(pair_get($pdo, $mid, $other), $mid);
    room_done($back, true, $on
        ? ($theirs ? 'はれるが、ふたりのトークに入れるようになりました。' : "同席をOKにしました。{$other_name}さんもOKにすると、はれるを呼べるようになります。")
        : 'はれるの同席をやめました。', 'room');

case 'hareru_call':
    [$mine, $theirs] = pair_hareru($pair, $mid);
    if (!$mine || !$theirs) room_done($back, false, 'はれるを呼ぶには、ふたりとも同席をOKにする必要があります。', 'room');
    $mode = (string)($_POST['mode'] ?? 'topic');
    $st = $pdo->prepare('SELECT COUNT(*) AS n, TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) AS gap FROM hareru_posts WHERE a_id = :a AND b_id = :b AND created_at >= CURDATE()');
    $st->execute([':a' => $a, ':b' => $b]);
    $u = $st->fetch();
    if ((int)$u['n'] >= HARERU_ROOM_DAILY) room_done($back, false, '今日は、はれるがたくさん話しました。また明日呼んでください。', 'room');
    if ($u['gap'] !== null && (int)$u['gap'] < HARERU_ROOM_GAP_SEC) room_done($back, false, 'はれるは少し前に話したところです。まずはふたりで話してみてください。', 'room');
    $text = hareru_room_post($pdo, $mid, $other, $mode);
    if ($text === null) room_done($back, false, 'はれるが、うまく話せませんでした。少ししてから、もう一度呼んでください。', 'room');
    $pdo->prepare('INSERT INTO hareru_posts (a_id, b_id, requested_by, body) VALUES (:a, :b, :r, :t)')
        ->execute([':a' => $a, ':b' => $b, ':r' => $mid, ':t' => $text]);
    header('Location: ' . $back);
    exit;

// ---- デート
case 'date_propose':
    $when  = (string)($_POST['starts_at'] ?? '');
    $place = trim((string)($_POST['place'] ?? ''));
    $note  = trim((string)($_POST['note'] ?? ''));
    $t = strtotime($when);
    if ($t === false || $t < time() + 3600 || $t > time() + 90 * 86400) room_done($back, false, '日時は、1時間後から90日以内で選んでください。', 'dates');
    if ($place === '' || mb_strlen($place) > 120) room_done($back, false, '場所を120文字以内で入れてください。', 'dates');
    if (mb_strlen($note) > 300) room_done($back, false, 'ひとことは300文字以内にしてください。', 'dates');
    $st = $pdo->prepare("SELECT COUNT(*) FROM dates WHERE a_id = :a AND b_id = :b AND status = 'proposed' AND starts_at > NOW()");
    $st->execute([':a' => $a, ':b' => $b]);
    if ((int)$st->fetchColumn() >= 3) room_done($back, false, 'お返事待ちの約束が3つあります。先にそちらを決めましょう。', 'dates');
    $pdo->prepare('INSERT INTO dates (a_id, b_id, proposed_by, starts_at, place, note) VALUES (:a, :b, :p, :s, :pl, :n)')
        ->execute([':a' => $a, ':b' => $b, ':p' => $mid, ':s' => date('Y-m-d H:i:00', $t), ':pl' => $place, ':n' => $note]);
    $pdo->prepare('INSERT INTO messages (from_id, to_id, body) VALUES (:f, :t, :b)')
        ->execute([':f' => $mid, ':t' => $other, ':b' => '【デートの提案】' . date_label(date('Y-m-d H:i:00', $t)) . '／' . $place . ($note !== '' ? "\n" . $note : '')]);
    room_done($back, true, "デートを提案しました。{$other_name}さんが OK すると、約束が決まります。", 'dates');

case 'date_agree':
case 'date_decline':
case 'date_cancel':
case 'date_met':
case 'date_home':
case 'date_reflect':
    $did = (int)($_POST['date_id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM dates WHERE id = :id AND a_id = :a AND b_id = :b');
    $st->execute([':id' => $did, ':a' => $a, ':b' => $b]);
    $d = $st->fetch();
    if (!$d) room_done($back, false, 'その約束が見つかりませんでした。', 'dates');
    $label = date_label((string)$d['starts_at']);

    if ($action === 'date_agree' || $action === 'date_decline') {
        if ($d['status'] !== 'proposed' || (int)$d['proposed_by'] === $mid) room_done($back, false, 'この約束には、いまは答えられません。', 'dates');
        if ($action === 'date_agree' && strtotime((string)$d['starts_at']) <= time()) room_done($back, false, 'この日時は、もう過ぎています。新しく提案しなおしてください。', 'dates');
        $new = $action === 'date_agree' ? 'agreed' : 'declined';
        $pdo->prepare('UPDATE dates SET status = :s WHERE id = :id')->execute([':s' => $new, ':id' => $did]);
        $pdo->prepare('INSERT INTO messages (from_id, to_id, body) VALUES (:f, :t, :b)')
            ->execute([':f' => $mid, ':t' => $other, ':b' => $new === 'agreed' ? "【デート決定】{$label}／{$d['place']}、楽しみにしています。" : "【デートの提案】{$label} は、ごめんなさい、都合が合いませんでした。"]);
        room_done($back, true, $new === 'agreed' ? 'デートの約束が決まりました。' : 'お断りしました。', 'dates');
    }
    if ($action === 'date_cancel') {
        if (!in_array($d['status'], ['proposed', 'agreed'], true)) room_done($back, false, 'この約束は、取り消せません。', 'dates');
        $pdo->prepare("UPDATE dates SET status = 'cancelled' WHERE id = :id")->execute([':id' => $did]);
        $pdo->prepare('INSERT INTO messages (from_id, to_id, body) VALUES (:f, :t, :b)')
            ->execute([':f' => $mid, ':t' => $other, ':b' => "【デートの取り消し】{$label} の約束を取り消しました。"]);
        room_done($back, true, '約束を取り消しました。', 'dates');
    }
    if ($d['status'] !== 'agreed') room_done($back, false, '決まった約束でだけ使えます。', 'dates');
    if ($action === 'date_met' || $action === 'date_home') {
        $kind = $action === 'date_met' ? 'met' : 'home';
        $pdo->prepare('INSERT IGNORE INTO date_checkins (date_id, member_id, kind) VALUES (:d, :m, :k)')->execute([':d' => $did, ':m' => $mid, ':k' => $kind]);
        room_done($back, true, $kind === 'met' ? '会えたことを記録しました。楽しんでください。' : 'おかえりなさい。帰宅を記録しました。', 'dates');
    }
    // ふりかえり（本人だけが見る。はれるの助言つき）
    if (strtotime((string)$d['starts_at']) > time()) room_done($back, false, 'ふりかえりは、デートの時間が過ぎてから書けます。', 'dates');
    $feeling = max(1, min(5, (int)($_POST['feeling'] ?? 3)));
    $again   = in_array($_POST['again'] ?? '', ['yes', 'maybe', 'no'], true) ? $_POST['again'] : 'maybe';
    $note    = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 1000);
    $again_label = ['yes' => 'また会いたい', 'maybe' => 'まだ分からない', 'no' => 'もう会わなくていい'][$again];
    $system = <<<SYS
あなたは「雨雲はれる」というAIキャラクターです（自分のことは「わたし」）。会員がデートのあとに書いたふりかえりを読んで、本人だけに助言します。
友だちのような標準語、敬語なし、絵文字なし。4文以内、200字以内。
よかった点を1つ具体的にみとめ、次に会うとき（または、会わないと決めたとき）に役立つことを1つ伝える。
相手を責めたり、決めつけたりしない。怖い思いや、いやな思いをした様子があれば、無理をしなくてよいこと、ブロックや通報も選べることを伝える。
SYS;
    $user = "相手：{$other_name}さん／日時：{$label}／場所：{$d['place']}\n楽しさ（5段階）：{$feeling}\nまた会いたいか：{$again_label}\nメモ：" . ($note !== '' ? $note : '（なし）');
    $advice = llm_text($system, [['role' => 'user', 'parts' => [['text' => $user]]]], 400);
    $pdo->prepare('INSERT INTO date_reflections (date_id, member_id, feeling, again, note, advice) VALUES (:d, :m, :f, :a, :n, :ad)
                   ON DUPLICATE KEY UPDATE feeling = VALUES(feeling), again = VALUES(again), note = VALUES(note), advice = VALUES(advice)')
        ->execute([':d' => $did, ':m' => $mid, ':f' => $feeling, ':a' => $again, ':n' => $note, ':ad' => $advice]);
    room_done($back, true, 'ふりかえりを保存しました。' . ($advice === null ? '（はれるの助言は、いまは作れませんでした）' : ''), 'dates');

// ---- 交際・成婚の報告（ふたりとも確かめたら決まる）
case 'couple_propose':
    $want = (string)($_POST['status'] ?? '');
    if (!in_array($want, ['dating', 'married'], true)) room_done($back, false, '不正な操作です。', 'couple');
    if ($want === 'married' && $pair['status'] !== 'dating') room_done($back, false, '成婚の報告は、交際中のふたりだけができます。', 'couple');
    if ($want === 'dating' && $pair['status'] !== 'none') room_done($back, false, 'すでに報告済みです。', 'couple');
    if ($want === 'dating' && (member_partner($pdo, $mid) !== null || member_partner($pdo, $other) !== null)) room_done($back, false, 'どちらかが、ほかの方と交際中になっています。', 'couple');
    $pdo->prepare('UPDATE pairs SET pending_status = :s, pending_by = :m WHERE a_id = :a AND b_id = :b')
        ->execute([':s' => $want, ':m' => $mid, ':a' => $a, ':b' => $b]);
    room_done($back, true, "{$other_name}さんが確かめると、" . pair_status_label($want) . 'として記録されます。', 'couple');

case 'couple_confirm':
case 'couple_reject':
    if (!$pair['pending_status'] || (int)$pair['pending_by'] === $mid) room_done($back, false, '確かめる報告はありません。', 'couple');
    if ($action === 'couple_reject') {
        $pdo->prepare('UPDATE pairs SET pending_status = NULL, pending_by = NULL WHERE a_id = :a AND b_id = :b')->execute([':a' => $a, ':b' => $b]);
        room_done($back, true, '今回は見送りました。', 'couple');
    }
    if ($pair['pending_status'] === 'dating' && (member_partner($pdo, $mid) !== null || member_partner($pdo, $other) !== null)) room_done($back, false, 'どちらかが、ほかの方と交際中になっています。', 'couple');
    $new = (string)$pair['pending_status'];
    $pdo->prepare('UPDATE pairs SET status = :s, status_at = NOW(), pending_status = NULL, pending_by = NULL WHERE a_id = :a AND b_id = :b')
        ->execute([':s' => $new, ':a' => $a, ':b' => $b]);
    if ($new === 'dating') {
        // 交際を始めたら、お返事待ちの最初のメッセージは、どちらも見送りにする
        $pdo->prepare("UPDATE approaches SET status = 'declined', decided_at = NOW() WHERE status = 'pending' AND (to_id IN (:x, :y) OR from_id IN (:x2, :y2))")
            ->execute([':x' => $mid, ':y' => $other, ':x2' => $mid, ':y2' => $other]);
    }
    room_done($back, true, $new === 'dating' ? 'おめでとうございます。交際中になりました。新しい出会いの一覧は、お休みになります。' : 'ご成婚、おめでとうございます。', 'couple');

case 'couple_end':
    if ($pair['status'] === 'none') room_done($back, false, '交際中ではありません。', 'couple');
    $pdo->prepare("UPDATE pairs SET status = 'none', status_at = NOW(), pending_status = NULL, pending_by = NULL WHERE a_id = :a AND b_id = :b")
        ->execute([':a' => $a, ':b' => $b]);
    room_done($back, true, '交際の記録を終えました。新しい出会いの一覧が、また表示されます。', 'couple');

case 'mission':
    $m = couple_mission($pdo, $mid, $other);
    room_done($back, $m !== null, $m !== null ? '今週のミッションが届きました。' : 'ミッションを作れませんでした。少ししてから、もう一度お試しください。', 'couple');
}

room_done($back, false, '不正な操作です。');
