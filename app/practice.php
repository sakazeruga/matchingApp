<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
require_once dirname(__DIR__) . '/studion.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

$issued = null;
$error  = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    if (!studion_enabled()) {
        $error = 'ただいま準備中です。';
    } else {
        $r = studion_issue($pdo, $mid);
        if (isset($r['error'])) {
            error_log("studion issue [{$mid}]: {$r['error']}");
            $error = $r['error'] === 'disabled'
                ? 'いまは、スタディオンの練習を使えない状態です。'
                : '発行できませんでした。しばらくしてから、もう一度お試しください。';
        } else {
            $issued = $r;
        }
    }
}

$acc    = studion_account($pdo, $mid);
$meters = $acc ? studion_meters($pdo, $mid) : [];
$solved = array_sum(array_column($meters, 'solved'));

app_head('スタディオンで練習', $me, 'settings');
?>
<h1>スタディオンで練習</h1>
<?php if ($error): ?><div class="flash ng"><?= h($error) ?></div><?php endif; ?>

<?php if (!studion_enabled()): ?>
<div class="card"><p class="sub">スタディオンでの練習は、ただいま準備中です。</p></div>
<?php else: ?>

<?php if ($issued): ?>
<div class="card">
    <div class="name" style="margin-bottom:.5rem">ログイン情報</div>
    <p class="bio">スタディオンのアプリで「組織にログイン」を選び、次の3つを入れてください。<b>パスワードは、この画面でしか表示しません。</b>控えてから閉じてください。</p>
    <div class="reason">組織名：<?= h(STUDION_NORN) ?><br>ログインID：<?= h($issued['loginId']) ?><br>パスワード：<?= h($issued['password']) ?></div>
</div>
<?php endif; ?>

<div class="card">
    <div class="name" style="margin-bottom:.5rem">はじめ方</div>
    <p class="bio">1. スタディオンのアプリを入れる<br>2. 「組織にログイン」で、組織名・ログインID・パスワードを入れる<br>3. 組織への参加に同意する（同意しないと、練習の記録が、はれるに届きません）<br>4. 恋愛のダンジョンで練習する</p>
<?php if ($acc && !$issued): ?>
    <p class="sub" style="margin-top:.6rem">組織名：<?= h(STUDION_NORN) ?>　ログインID：<?= h($acc['login_id']) ?></p>
<?php endif; ?>
<?php if (!$acc || $acc['status'] === 'active'): ?>
    <form method="post" style="margin-top:.8rem" <?= $acc ? 'onsubmit="return confirm(\'パスワードを新しくします。今のパスワードは使えなくなります。よろしいですか？\')"' : '' ?>>
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <button class="btn" type="submit"><?= $acc ? 'パスワードを再発行する' : 'ログイン情報を発行する' ?></button>
    </form>
<?php else: ?>
    <p class="sub" style="margin-top:.6rem">いまは、スタディオンの練習を使えない状態です。</p>
<?php endif; ?>
</div>

<?php if ($acc): ?>
<div class="card">
    <div class="name" style="margin-bottom:.5rem">練習の記録</div>
<?php if ($solved === 0): ?>
    <p class="sub">まだ記録がありません。記録は、スタディオンで解いてから、しばらくして届きます。</p>
<?php else: ?>
<?php foreach (STUDION_POWERS as $key => $label): ?>
    <div class="row" style="justify-content:space-between;padding:.35rem 0;border-top:1px solid #eee"><span><?= h($label) ?></span><span class="sub"><?= (int)$meters[$key]['solved'] ?>問</span></div>
<?php endforeach; ?>
<?php endif; ?>
</div>
<?php endif; ?>

<?php endif; ?>
<p><a href="settings.php" class="sub">← 設定に戻る</a></p>
<?php app_foot();
