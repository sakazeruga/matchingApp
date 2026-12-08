<?php
declare(strict_types=1);
// 届いた最初のメッセージ（受け取った側が、評価と内容を見て、返信するか決める）と、自分が送ったものの状況
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

$st = $pdo->prepare(
    "SELECT ap.*, a.nickname, m.age_range, m.area, m.bio, m.seeking, m.traits
     FROM approaches ap
     JOIN members m ON m.applicant_id = ap.from_id
     JOIN applicants a ON a.id = ap.from_id
     WHERE ap.to_id = :me AND ap.status = 'pending' AND m.suspended = 0" . app_hidden_sql($pdo, $mid, 'ap.from_id') . '
     ORDER BY ap.created_at DESC'
);
$st->execute([':me' => $mid]);
$received = $st->fetchAll();

$st = $pdo->prepare(
    'SELECT ap.*, a.nickname
     FROM approaches ap JOIN applicants a ON a.id = ap.to_id
     WHERE ap.from_id = :me' . app_hidden_sql($pdo, $mid, 'ap.to_id') . '
     ORDER BY ap.created_at DESC LIMIT 30'
);
$st->execute([':me' => $mid]);
$sent = $st->fetchAll();

$partner = member_partner($pdo, $mid);

app_head('届いたメッセージ', $me, 'inbox');
?>
<h1>届いたメッセージ</h1>
<?php app_flash(); ?>
<?php if ($partner !== null): ?>
    <div class="hint" style="margin-bottom:.8rem">交際中のため、新しい方とのマッチはお休みしています。</div>
<?php endif; ?>

<?php if (!$received): ?>
    <div class="card"><p class="sub">
<?php if (approach_can_send($me)): ?>
        いま届いているメッセージはありません。気になる方のプロフィールから、最初のメッセージを送ってみましょう。
<?php else: ?>
        いま届いているメッセージはありません。気になる方には「いいね」を送ると、相手に気持ちが伝わります。届いたメッセージに返信すると、マッチが成立します。
<?php endif; ?>
    </p></div>
<?php endif; ?>

<?php foreach ($received as $r):
    $rating = member_rating($pdo, (int)$r['from_id'], $r); ?>
    <div class="card" id="ap<?= (int)$r['id'] ?>">
        <a class="row" href="profile.php?id=<?= (int)$r['from_id'] ?>" style="color:inherit;text-decoration:none">
            <?= app_avatar((string)$r['nickname'], (int)$r['from_id']) ?>
            <div style="flex:1;min-width:0">
                <div class="name"><?= h($r['nickname']) ?></div>
                <div class="meta"><?= h($r['age_range']) ?>・<?= h($r['area']) ?>・<?= h(date_label((string)$r['created_at'])) ?></div>
                <div style="margin-top:.3rem"><?= rating_badges($rating, true) ?></div>
            </div>
        </a>
<?php if ($rating['strengths']): ?>
        <div style="margin-top:.5rem"><span class="sub">はれるから見た魅力：</span><?php foreach ($rating['strengths'] as $s): ?><span class="tag"><?= h($s) ?></span><?php endforeach; ?></div>
<?php endif; ?>
        <div class="bio" style="background:#f7f5fd;border-radius:10px;padding:.7rem .8rem;margin-top:.6rem;white-space:pre-wrap"><?= h($r['body']) ?></div>
<?php if ($partner === null): ?>
        <form method="post" action="approach.php" style="margin-top:.7rem">
            <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <textarea name="reply" rows="2" maxlength="1000" placeholder="返信すると、マッチが成立します" required></textarea>
            <div style="display:flex;gap:.6rem;margin-top:.5rem">
                <button class="btn" type="submit" name="action" value="accept" style="flex:1">返信してマッチ</button>
                <button class="btn ghost" type="submit" name="action" value="decline" formnovalidate onclick="return confirm('このメッセージを見送ります。お相手には「今回はご縁がありませんでした」とだけ伝わります。')">見送る</button>
            </div>
        </form>
<?php endif; ?>
    </div>
<?php endforeach; ?>

<?php if ($sent): ?>
<h1 style="margin-top:1.4rem">送ったメッセージ</h1>
<?php foreach ($sent as $s): ?>
    <a class="card" href="<?= $s['status'] === 'accepted' ? 'chat.php?with=' . (int)$s['to_id'] : 'profile.php?id=' . (int)$s['to_id'] ?>">
        <div class="row" style="align-items:center">
            <?= app_avatar((string)$s['nickname'], (int)$s['to_id'], 40) ?>
            <div style="flex:1;min-width:0">
                <div class="name"><?= h($s['nickname']) ?>
                    <span class="tag"><?= ['pending' => 'お返事待ち', 'accepted' => 'マッチ成立', 'declined' => '今回はご縁がありませんでした'][$s['status']] ?? '' ?></span>
                </div>
                <div class="bio" style="margin-top:.2rem"><?= h(mb_strimwidth((string)$s['body'], 0, 70, '…')) ?></div>
            </div>
        </div>
    </a>
<?php endforeach; ?>
<?php endif; ?>
<?php app_foot();
