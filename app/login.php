<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
if (app_member($pdo)) { header('Location: index.php'); exit; }

/**
 * ログイン失敗の記録（サーバー側。Cookie を消しても回避できないように、IP とメールアドレスの両方で数える）
 * 保存先は data/ratelimit（.htaccess で外から見えない）。書けなければ一時ディレクトリ。
 */
function login_fail_path(string $key): string
{
    $dir = dirname(__DIR__) . '/data/ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (!is_dir($dir) || !is_writable($dir)) $dir = sys_get_temp_dir();
    return $dir . DIRECTORY_SEPARATOR . 'amagumo_login_fail_' . hash('sha256', $key) . '.json';
}
function login_fails(string $key, int $window): array
{
    $p = login_fail_path($key);
    if (!is_file($p)) return [];
    $now = time();
    return array_values(array_filter((array)json_decode((string)@file_get_contents($p), true), fn($t) => $now - (int)$t < $window));
}
function login_fail_add(string $key, int $window): void
{
    $list = login_fails($key, $window);
    $list[] = time();
    @file_put_contents(login_fail_path($key), json_encode($list), LOCK_EX);
}
function login_fail_clear(string $key): void
{
    @unlink(login_fail_path($key));
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $email  = trim((string)($_POST['email'] ?? ''));
    $ip_key = 'ip:' . (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $em_key = 'email:' . mb_strtolower($email);
    // 10分のあいだに、同じIPから20回、同じメールアドレスに5回失敗したら止める
    if (count(login_fails($ip_key, 600)) >= 20 || count(login_fails($em_key, 600)) >= 5) {
        $error = '試行回数が多すぎます。10分ほど待ってから、もう一度お試しください。';
    } else {
        $pw    = (string)($_POST['password'] ?? '');
        // 同じメールの会員が複数いても（管理者のテスト用）、パスワードが合うアカウントに入る
        $st = $pdo->prepare('SELECT m.applicant_id, m.password_hash, m.suspended FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE a.email = :e ORDER BY m.applicant_id LIMIT 20');
        $st->execute([':e' => $email]);
        $row = null;
        foreach ($st->fetchAll() as $cand) {
            if ($cand['password_hash'] !== '' && password_verify($pw, $cand['password_hash'])) { $row = $cand; break; }
        }
        if ($row && $row['password_hash'] !== '' && password_verify($pw, $row['password_hash']) && !empty($row['suspended'])) {
            $error = 'このアカウントは、現在ご利用いただけません。ご不明な点は、運営までお問い合わせください。';
        } elseif ($row && $row['password_hash'] !== '' && password_verify($pw, $row['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['member_id'] = (int)$row['applicant_id'];
            login_fail_clear($em_key);
            header('Location: index.php');
            exit;
        }
        if ($error === null) {
            login_fail_add($ip_key, 600);
            login_fail_add($em_key, 600);
            $error = 'メールアドレスまたはパスワードが正しくありません。';
        }
    }
}

app_head('ログイン');
?>
<div class="card" style="margin-top:2rem">
    <h1>ログイン</h1>
<?php app_flash(); ?>
<?php if ($error): ?><div class="flash ng"><?= h($error) ?></div><?php endif; ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <label class="lbl" for="email">メールアドレス</label>
        <input type="email" id="email" name="email" required autocomplete="username">
        <label class="lbl" for="password">パスワード</label>
        <input type="password" id="password" name="password" required autocomplete="current-password">
        <button class="btn full" type="submit" style="margin-top:1.2rem">ログイン</button>
    </form>
    <p class="sub" style="margin-top:1rem"><a href="forgot.php">パスワードを忘れた方はこちら</a></p>
    <p class="sub" style="margin-top:.6rem">まだ会員でない方は <a href="../index.php">入会審査（仮登録）</a> からどうぞ。</p>
</div>
<?php app_foot();
