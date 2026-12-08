<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

// マッチ成立（おたがいにいいね）した相手と、最後のメッセージ・未読数
$sql = 'SELECT m.applicant_id AS id, a.nickname, m.age_range, m.area,
               (SELECT body FROM messages x WHERE (x.from_id = :a1 AND x.to_id = m.applicant_id) OR (x.from_id = m.applicant_id AND x.to_id = :a2) ORDER BY x.id DESC LIMIT 1) AS last_body,
               (SELECT MAX(x.id) FROM messages x WHERE (x.from_id = :a3 AND x.to_id = m.applicant_id) OR (x.from_id = m.applicant_id AND x.to_id = :a4)) AS last_id,
               (SELECT COUNT(*) FROM messages x WHERE x.from_id = m.applicant_id AND x.to_id = :a5 AND x.read_at IS NULL) AS unread
        FROM members m
        JOIN applicants a ON a.id = m.applicant_id
        WHERE EXISTS (SELECT 1 FROM likes l1 WHERE l1.from_id = :a6 AND l1.to_id = m.applicant_id)
          AND EXISTS (SELECT 1 FROM likes l2 WHERE l2.from_id = m.applicant_id AND l2.to_id = :a7)
          AND m.suspended = 0' . app_hidden_sql($pdo, $mid, 'm.applicant_id') . '
        ORDER BY (last_id IS NULL), last_id DESC';
$st = $pdo->prepare($sql);
$st->execute([':a1' => $mid, ':a2' => $mid, ':a3' => $mid, ':a4' => $mid, ':a5' => $mid, ':a6' => $mid, ':a7' => $mid]);
$list = $st->fetchAll();

app_head('マッチ', $me, 'matches');
?>
<h1>マッチした相手</h1>
<?php app_flash(); ?>
<?php if (!$list): ?>
    <div class="card"><p class="sub">まだマッチはありません。<?= approach_can_send($me) ? '気になる方のプロフィールから、最初のメッセージを送ってみましょう。' : '届いたメッセージに返信すると、マッチが成立します。' ?></p></div>
<?php endif; ?>
<?php foreach ($list as $c): ?>
    <a class="card" href="chat.php?with=<?= (int)$c['id'] ?>">
        <div class="row" style="align-items:center">
            <?= app_avatar((string)$c['nickname'], (int)$c['id']) ?>
            <div style="flex:1;min-width:0">
<?php $pr = pair_get($pdo, $mid, (int)$c['id']); $lbl = pair_status_label((string)$pr['status']); ?>
                <div class="name"><?= h($c['nickname']) ?><?php if ($lbl !== ''): ?><span class="pick"><?= h($lbl) ?></span><?php endif; ?><?= (int)$c['unread'] > 0 ? '<span class="dot">' . (int)$c['unread'] . '</span>' : '' ?></div>
                <div class="meta"><?= h($c['age_range']) ?>・<?= h($c['area']) ?></div>
                <div class="bio" style="margin-top:.2rem"><?= $c['last_body'] !== null ? h(mb_strimwidth((string)$c['last_body'], 0, 60, '…')) : '<span class="sub">まだメッセージはありません</span>' ?></div>
            </div>
        </div>
    </a>
<?php endforeach; ?>
<?php app_foot();
