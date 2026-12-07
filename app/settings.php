<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

$st = $pdo->prepare(
    'SELECT b.blocked_id AS id, a.nickname, b.created_at
     FROM blocks b JOIN applicants a ON a.id = b.blocked_id
     WHERE b.blocker_id = :m ORDER BY b.created_at DESC'
);
$st->execute([':m' => $mid]);
$blocked = $st->fetchAll();

app_head('設定', $me, 'settings');
?>
<h1>設定</h1>
<?php app_flash(); ?>
<a class="card" href="practice.php"><div class="name">スタディオンで練習</div><div class="meta">恋愛のケースを、スタディオンのアプリで練習します</div></a>
<div class="card">
    <div class="name" style="margin-bottom:.5rem">ブロックしている相手</div>
<?php if (!$blocked): ?>
    <p class="sub">ブロックしている相手はいません。</p>
<?php endif; ?>
<?php foreach ($blocked as $b): ?>
    <div class="row" style="align-items:center;padding:.5rem 0;border-top:1px solid #eee">
        <?= app_avatar((string)$b['nickname'], (int)$b['id'], 40) ?>
        <div style="flex:1"><div class="name"><?= h($b['nickname']) ?></div><div class="meta"><?= h(substr((string)$b['created_at'], 0, 10)) ?> にブロック</div></div>
        <form method="post" action="block.php">
            <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
            <input type="hidden" name="to" value="<?= (int)$b['id'] ?>">
            <input type="hidden" name="action" value="unblock">
            <button class="btn ghost" type="submit" style="padding:.4rem .9rem;font-size:.82rem">解除</button>
        </form>
    </div>
<?php endforeach; ?>
</div>
<?php app_foot();
