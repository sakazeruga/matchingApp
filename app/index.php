<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];
$partner = member_partner($pdo, $mid);
$new_flow = matching_new_flow($pdo, $mid);   // マッチングの新しい流れ（off・プール外なら false で、今までどおり）

// AIイチオシの更新（初回・24時間経過・手動更新）
$st = $pdo->prepare('SELECT MAX(generated_at) FROM ai_picks WHERE member_id = :m');
$st->execute([':m' => $mid]);
$last = $st->fetchColumn();
$stale = !$last || (time() - strtotime((string)$last)) > 86400;
$manual = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($manual) {
    app_verify_csrf();
    if (time() - (int)($_SESSION['picks_manual_at'] ?? 0) < 60) {
        app_set_flash(false, 'イチオシの更新は、1分に1回までです。');
        $manual = false;
    } else {
        $_SESSION['picks_manual_at'] = time();
    }
}
if ($partner === null && !$new_flow && ($stale || $manual) && time() >= (int)($_SESSION['picks_retry_after'] ?? 0)) {
    $ok = refresh_ai_picks($pdo, $me);
    if (!$ok) $_SESSION['picks_retry_after'] = time() + 300;
    if ($manual) app_set_flash($ok, $ok ? 'AIイチオシを更新しました。' : 'イチオシを作れませんでした。しばらくしてからもう一度お試しください。');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') { header('Location: index.php'); exit; }

// 異性の会員一覧（イチオシ → 新着順）
$sql = 'SELECT m.applicant_id AS id, a.nickname, m.age_range, m.area, m.bio, m.traits,
               p.score AS pick_score, p.reason AS pick_reason,
               (SELECT COUNT(*) FROM likes l WHERE l.from_id = :me1 AND l.to_id = m.applicant_id) AS liked,
               (SELECT COUNT(*) FROM likes l WHERE l.from_id = m.applicant_id AND l.to_id = :me2) AS liked_me,
               (SELECT x.status FROM approaches x WHERE x.from_id = :me5 AND x.to_id = m.applicant_id) AS ap_out,
               (SELECT x.status FROM approaches x WHERE x.from_id = m.applicant_id AND x.to_id = :me6) AS ap_in
        FROM members m
        JOIN applicants a ON a.id = m.applicant_id
        LEFT JOIN ai_picks p ON p.target_id = m.applicant_id AND p.member_id = :me3
        WHERE a.gender <> :g AND m.applicant_id <> :me4 AND m.suspended = 0' . app_hidden_sql($pdo, $mid, 'm.applicant_id') . app_taken_sql($pdo, $mid, 'm.applicant_id') . '
        ORDER BY (p.score IS NULL), p.score DESC, m.created_at DESC
        LIMIT 60';
$st = $pdo->prepare($sql);
$st->execute([':me1' => $mid, ':me2' => $mid, ':me3' => $mid, ':me4' => $mid, ':me5' => $mid, ':me6' => $mid, ':g' => $me['gender']]);
$list = ($partner === null && !$new_flow) ? $st->fetchAll() : [];

app_head('ホーム', $me, 'home');
?>
<h1><?= h($me['nickname']) ?>さん、こんにちは</h1>
<?php app_flash(); ?>
<?php if ($new_flow): ?>
    <div class="card"><p class="sub"><?= $me['gender'] === 'female'
        ? '毎週、「今週の紹介」で、あなたが大切にしたい力に合う方をご紹介します。' : '女性から「気になる」が届くと、「届いた」にお知らせが表示されます。72時間以内に、1通だけ送れます。' ?></p>
<?php if ($me['gender'] === 'female'): ?><a class="btn full" style="margin-top:.7rem" href="intro.php">今週の紹介を見る</a><?php endif; ?></div>
<?php endif; ?>
<?php if ($partner === null && !$new_flow): ?>
<form method="post" style="margin-bottom:.9rem;display:flex;gap:.6rem;align-items:center">
    <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
    <button class="btn ghost" type="submit">AIイチオシを更新</button>
    <span class="sub">はれるが、あなたとの相性で選んでいます（顔写真はありません）</span>
</form>
<?php endif; ?>

<?php if ($partner !== null): ?>
    <div class="card"><p class="sub">交際中のため、新しい出会いはお休みしています。お相手とのトークは「マッチ」から開けます。</p></div>
<?php elseif (!$list && !$new_flow): ?>
    <div class="card"><p class="sub">まだ表示できる会員がいません。新しい会員が登録されるまで、お待ちください。</p></div>
<?php endif; ?>
<?php foreach ($list as $c): ?>
    <a class="card" href="profile.php?id=<?= (int)$c['id'] ?>">
        <div class="row">
            <?= app_avatar((string)$c['nickname'], (int)$c['id']) ?>
            <div style="flex:1;min-width:0">
                <div class="name"><?= h($c['nickname']) ?><?php if ($c['pick_score'] !== null): ?><span class="pick">AIイチオシ</span><?php endif; ?></div>
                <div class="meta"><?= h($c['age_range']) ?>・<?= h($c['area']) ?></div>
                <div style="margin-top:.2rem">
                    <?= rating_badges(member_rating($pdo, (int)$c['id'], $c)) ?>
<?php if ((int)$c['liked'] && (int)$c['liked_me']): ?><span class="tag">マッチ成立</span>
<?php elseif ($c['ap_in'] === 'pending'): ?><span class="tag">メッセージが届いています</span>
<?php elseif ($c['ap_out'] === 'pending'): ?><span class="tag">お返事待ち</span>
<?php elseif ((int)$c['liked']): ?><span class="tag">いいね済み</span>
<?php elseif ((int)$c['liked_me']): ?><span class="tag">あなたに興味あり</span><?php endif; ?>
                </div>
                <div class="bio"><?= h(mb_strimwidth((string)$c['bio'], 0, 100, '…')) ?></div>
<?php if ($c['pick_reason']): ?>
                <div class="reason">はれるのひとこと：<?= h($c['pick_reason']) ?></div>
<?php endif; ?>
            </div>
        </div>
    </a>
<?php endforeach; ?>
<?php app_foot();
