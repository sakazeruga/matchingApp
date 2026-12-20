<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

$tid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$tid || $tid === $mid) { header('Location: index.php'); exit; }

$st = $pdo->prepare(
    'SELECT m.*, a.nickname, a.gender FROM members m JOIN applicants a ON a.id = m.applicant_id
     WHERE m.applicant_id = :id AND a.gender <> :g AND m.suspended = 0'
);
$st->execute([':id' => $tid, ':g' => $me['gender']]);
$t = $st->fetch();
if (!$t || app_is_blocked($pdo, $mid, $tid)) { http_response_code(404); exit('会員が見つかりません。'); }

$lk = $pdo->prepare('SELECT COUNT(*) FROM likes WHERE from_id = :f AND to_id = :t');
$lk->execute([':f' => $mid, ':t' => $tid]);
$liked = (int)$lk->fetchColumn() > 0;
$lk->execute([':f' => $tid, ':t' => $mid]);
$liked_me = (int)$lk->fetchColumn() > 0;
$matched  = $liked && $liked_me;

$pk = $pdo->prepare('SELECT score, reason FROM ai_picks WHERE member_id = :m AND target_id = :t');
$pk->execute([':m' => $mid, ':t' => $tid]);
$pick = $pk->fetch();

$traits    = json_decode((string)$t['traits'], true) ?: [];
$strengths = array_slice((array)($traits['strengths'] ?? []), 0, 3);
$rating    = member_rating($pdo, $tid, $t);

// 最初のメッセージ（自分→相手、相手→自分）と、どちらかが交際中か
$ap_out    = approach_between($pdo, $mid, $tid);
$ap_in     = approach_between($pdo, $tid, $mid);
$new_flow  = matching_new_flow($pdo, $mid);   // 新しい流れの中では、ここから最初のメッセージ・いいねは送れない（off なら今までどおり）
$can_send  = approach_can_send($me) && !$new_flow;
$i_taken   = member_partner($pdo, $mid) !== null;
$they_taken = !$matched && member_partner($pdo, $tid) !== null;
$draft     = (string)($_SESSION['approach_draft'][$tid] ?? '');

app_head($t['nickname'], $me);
?>
<a class="sub" href="index.php">← 一覧にもどる</a>
<?php app_flash(); ?>
<div class="card" style="margin-top:.6rem">
    <div class="row">
        <?= app_avatar((string)$t['nickname'], $tid, 64) ?>
        <div>
            <div class="name" style="font-size:1.15rem"><?= h($t['nickname']) ?><?php if ($pick): ?><span class="pick">AIイチオシ</span><?php endif; ?></div>
            <div class="meta"><?= h($t['age_range']) ?>・<?= h($t['area']) ?></div>
            <div style="margin:.25rem 0"><?= rating_badges($rating, true) ?></div>
<?php if ($matched): ?><span class="tag">マッチ成立</span><?php elseif ($liked_me): ?><span class="tag">あなたにいいね</span><?php endif; ?>
        </div>
    </div>
<?php if ($pick): ?>
    <div class="reason">はれるのひとこと：<?= h($pick['reason']) ?></div>
<?php endif; ?>
    <label class="lbl">自己紹介</label>
    <div class="bio" style="margin-top:0"><?= nl2br(h((string)$t['bio'])) ?></div>
<?php if (trim((string)$t['seeking']) !== ''): ?>
    <label class="lbl">望む相手・関係</label>
    <div class="bio" style="margin-top:0"><?= nl2br(h((string)$t['seeking'])) ?></div>
<?php endif; ?>
<?php if ($strengths): ?>
    <label class="lbl">はれるから見た魅力</label>
    <div><?php foreach ($strengths as $s): ?><span class="tag"><?= h($s) ?></span><?php endforeach; ?></div>
<?php endif; ?>
</div>

<?php if ($matched): ?>
    <a class="btn full" href="chat.php?with=<?= $tid ?>">トークをひらく</a>
<?php elseif ($i_taken || $they_taken): ?>
    <div class="hint"><?= $i_taken ? '交際中のため、新しい方とのマッチはお休みしています。' : 'この方は、いまは新しいメッセージを受け付けていません。' ?></div>
<?php elseif ($ap_in && $ap_in['status'] === 'pending'): ?>
    <div class="panel">
        <h2><?= h($t['nickname']) ?>さんから、メッセージが届いています</h2>
        <div class="bio" style="white-space:pre-wrap;margin-top:0"><?= h($ap_in['body']) ?></div>
        <a class="btn full" style="margin-top:.7rem" href="inbox.php#ap<?= (int)$ap_in['id'] ?>">返信するか決める</a>
    </div>
<?php elseif ($ap_out): ?>
    <div class="panel">
        <h2>送った最初のメッセージ</h2>
        <div class="bio" style="white-space:pre-wrap;margin-top:0"><?= h($ap_out['body']) ?></div>
        <p class="sub" style="margin-top:.5rem"><?= ['pending' => 'お返事を待っています。お相手が返信すると、マッチが成立します。', 'accepted' => 'マッチが成立しました。', 'declined' => '今回はご縁がありませんでした。'][$ap_out['status']] ?? '' ?></p>
    </div>
<?php elseif ($can_send): ?>
    <form class="panel" method="post" action="approach.php">
        <h2>最初のメッセージを送る</h2>
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="action" value="send">
        <input type="hidden" name="to" value="<?= $tid ?>">
        <textarea name="body" rows="4" minlength="<?= APPROACH_MIN_CHARS ?>" maxlength="<?= APPROACH_MAX_CHARS ?>" required placeholder="プロフィールで気になったことに触れて、<?= APPROACH_MIN_CHARS ?>〜<?= APPROACH_MAX_CHARS ?>文字で書いてみましょう"><?= h($draft) ?></textarea>
        <div class="hint">お相手は、あなたの「学びLv.」と、はれるから見た魅力を見ながら、このメッセージに返信するか決めます。返信があると、マッチが成立します。1日に<?= APPROACH_DAILY_MAX ?>人まで送れます。</div>
        <button class="btn full" type="submit" style="margin-top:.7rem">送る</button>
    </form>
<?php elseif ($new_flow): ?>
    <p class="sub" style="text-align:center">毎週の「今週の紹介」から選べます。</p>
<?php else: ?>
    <form method="post" action="like.php">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="to" value="<?= $tid ?>">
        <button class="btn full <?= $liked ? 'ghost' : '' ?>" type="submit"><?= $liked ? 'いいねを取り消す' : 'いいね' ?></button>
    </form>
    <p class="sub" style="margin-top:.6rem;text-align:center">いいねを送ると、お相手に「あなたに興味があります」と伝わります。お相手からメッセージが届いたら、返信するとマッチが成立します。</p>
<?php endif; ?>

<div style="display:flex;gap:1.2rem;justify-content:center;margin-top:1.6rem">
    <a class="sub" href="report.php?id=<?= $tid ?>&ctx=profile">通報する</a>
    <form method="post" action="block.php" onsubmit="return confirm('この方をブロックします。おたがいに、一覧やメッセージに表示されなくなります。よろしいですか？')">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="to" value="<?= $tid ?>">
        <input type="hidden" name="action" value="block">
        <button type="submit" class="sub" style="background:none;border:none;cursor:pointer;font-family:inherit;text-decoration:underline">ブロックする</button>
    </form>
</div>
<?php app_foot();
