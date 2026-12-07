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
    <a class="btn full" href="chat.php?with=<?= $tid ?>">メッセージを送る</a>
<?php else: ?>
    <form method="post" action="like.php">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="to" value="<?= $tid ?>">
        <button class="btn full <?= $liked ? 'ghost' : '' ?>" type="submit"><?= $liked ? 'いいねを取り消す' : 'いいね' ?></button>
    </form>
    <p class="sub" style="margin-top:.6rem;text-align:center">おたがいにいいねすると、メッセージが送れるようになります。</p>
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
