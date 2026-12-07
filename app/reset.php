<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();

$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$row = null;
if (preg_match('/^[0-9a-f]{64}$/', $token)) {
    $st = $pdo->prepare('SELECT id, applicant_id FROM password_resets WHERE token_hash = :h AND used_at IS NULL AND expires_at > NOW() LIMIT 1');
    $st->execute([':h' => hash('sha256', $token)]);
    $row = $st->fetch() ?: null;
}

$error = null;
if ($row && $_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $pw  = (string)($_POST['password'] ?? '');
    $pw2 = (string)($_POST['password2'] ?? '');
    if (strlen($pw) < 8)      $error = 'パスワードは8文字以上にしてください。';
    elseif ($pw !== $pw2)     $error = 'パスワードが一致しません。';
    else {
        $pdo->prepare('UPDATE members SET password_hash = :h WHERE applicant_id = :id')
            ->execute([':h' => password_hash($pw, PASSWORD_DEFAULT), ':id' => $row['applicant_id']]);
        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE applicant_id = :id AND used_at IS NULL')
            ->execute([':id' => $row['applicant_id']]);
        unset($_SESSION['member_id']);
        session_regenerate_id(true);
        app_set_flash(true, 'パスワードを変更しました。新しいパスワードでログインしてください。');
        header('Location: login.php');
        exit;
    }
}

app_head('パスワードの再設定');
?>
<div class="card" style="margin-top:2rem">
    <h1>新しいパスワードの設定</h1>
<?php if (!$row): ?>
    <div class="flash ng">このURLは、無効か、期限切れです。お手数ですが、もう一度やり直してください。</div>
    <a class="btn full" href="forgot.php" style="margin-top:1rem">再設定のメールを送りなおす</a>
<?php else: ?>
<?php if ($error): ?><div class="flash ng"><?= h($error) ?></div><?php endif; ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="token" value="<?= h($token) ?>">
        <label class="lbl" for="password">新しいパスワード（8文字以上）</label>
        <input type="password" id="password" name="password" minlength="8" required autocomplete="new-password">
        <label class="lbl" for="password2">新しいパスワード（確認）</label>
        <input type="password" id="password2" name="password2" minlength="8" required autocomplete="new-password">
        <button class="btn full" type="submit" style="margin-top:1.2rem">パスワードを変更する</button>
    </form>
<?php endif; ?>
</div>
<?php app_foot();
