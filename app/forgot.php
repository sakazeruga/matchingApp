<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
require_once dirname(__DIR__) . '/mailer.php';

$pdo = get_pdo();
if (app_member($pdo)) { header('Location: index.php'); exit; }

$done  = false;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $now = time();
    $_SESSION['forgot_times'] = array_values(array_filter($_SESSION['forgot_times'] ?? [], fn($t) => $now - $t < 600));
    $email = trim((string)($_POST['email'] ?? ''));

    if (count($_SESSION['forgot_times']) >= 3) {
        $error = '依頼の回数が多すぎます。10分ほど待ってから、もう一度お試しください。';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'メールアドレスの形式が正しくありません。';
    } else {
        $_SESSION['forgot_times'][] = $now;

        $st = $pdo->prepare('SELECT m.applicant_id, m.password_hash, a.nickname FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE a.email = :e LIMIT 1');
        $st->execute([':e' => $email]);
        $m = $st->fetch();

        // 登録の有無は、画面では分からないようにする（常に同じ表示）
        if ($m && $m['password_hash'] !== '') {
            $cnt = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE applicant_id = :id AND created_at > (NOW() - INTERVAL 1 HOUR)');
            $cnt->execute([':id' => $m['applicant_id']]);
            if ((int)$cnt->fetchColumn() < 3) {
                $token = bin2hex(random_bytes(32));
                $pdo->prepare('INSERT INTO password_resets (applicant_id, token_hash, expires_at) VALUES (:id, :h, DATE_ADD(NOW(), INTERVAL 30 MINUTE))')
                    ->execute([':id' => $m['applicant_id'], ':h' => hash('sha256', $token)]);
                $url = rtrim(APP_BASE_URL, '/') . '/app/reset.php?token=' . $token;
                if (!mail_password_reset($email, (string)$m['nickname'], $url)) {
                    error_log('password reset mail failed for member ' . $m['applicant_id']);
                }
            }
        }
        $done = true;
    }
}

app_head('パスワードの再設定');
?>
<div class="card" style="margin-top:2rem">
    <h1>パスワードの再設定</h1>
<?php if ($done): ?>
    <div class="flash">ご入力のメールアドレスが登録されている場合、再設定用のURLをお送りしました。30分以内に、メールのURLからお手続きください。</div>
    <p class="sub">メールが届かないときは、迷惑メールフォルダもご確認ください。</p>
    <a class="btn ghost full" href="login.php" style="margin-top:1rem">ログイン画面へ戻る</a>
<?php else: ?>
<?php if ($error): ?><div class="flash ng"><?= h($error) ?></div><?php endif; ?>
    <p class="sub" style="margin-bottom:.4rem">登録したメールアドレスを入力してください。再設定用のURLをお送りします。</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <label class="lbl" for="email">メールアドレス</label>
        <input type="email" id="email" name="email" required autocomplete="username">
        <button class="btn full" type="submit" style="margin-top:1.2rem">再設定のメールを送る</button>
    </form>
    <p class="sub" style="margin-top:1rem"><a href="login.php">← ログイン画面へ戻る</a></p>
<?php endif; ?>
</div>
<?php app_foot();
