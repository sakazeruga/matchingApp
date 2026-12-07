<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_lib.php';

$pdo = get_pdo();
$msg = null;
$ok  = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_admin_csrf();
    $cur  = (string)($_POST['current'] ?? '');
    $new  = (string)($_POST['new'] ?? '');
    $new2 = (string)($_POST['new2'] ?? '');
    $hash = admin_current_hash($pdo);

    if ($hash === '' || !password_verify($cur, $hash)) {
        $msg = '現在のパスワードが正しくありません。';
    } elseif (strlen($new) < 8) {
        $msg = '新しいパスワードは、8文字以上にしてください。';
    } elseif ($new !== $new2) {
        $msg = '新しいパスワード（確認）が一致しません。';
    } elseif ($new === $cur) {
        $msg = '現在と同じパスワードは設定できません。';
    } else {
        try {
            $pdo->prepare(
                "INSERT INTO admin_settings (k, v) VALUES ('admin_pass_hash', :v)
                 ON DUPLICATE KEY UPDATE v = VALUES(v)"
            )->execute([':v' => password_hash($new, PASSWORD_DEFAULT)]);
            session_regenerate_id(true);
            $ok  = true;
            $msg = 'パスワードを変更しました。次回から、新しいパスワードでログインしてください。';
        } catch (Throwable $e) {
            error_log('admin password change error: ' . $e->getMessage());
            $msg = '保存に失敗しました。（DBのテーブルが未作成の可能性があります）';
        }
    }
}

$token = admin_csrf_token();
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>パスワード変更 | 管理画面</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
.topbar { background: #2c3e50; color: #fff; padding: .8rem 1.5rem; display: flex; align-items: center; justify-content: space-between; }
.topbar h1 { font-size: 1rem; }
.topbar a { color: #aab; font-size: .85rem; text-decoration: none; margin-left: 1.2rem; }
.topbar a:hover { color: #fff; }
.container { max-width: 480px; margin: 1.5rem auto; padding: 0 1rem; }
.card { background: #fff; border-radius: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.07); padding: 1.5rem; }
.card h2 { font-size: 1rem; color: #2c3e50; margin-bottom: 1rem; }
label { display: block; font-size: .85rem; font-weight: bold; margin: 1rem 0 .3rem; color: #2c3e50; }
input { width: 100%; padding: .6rem .8rem; border: 1px solid #ccc; border-radius: 6px; font-size: .95rem; }
button { margin-top: 1.4rem; width: 100%; padding: .75rem; border: none; border-radius: 6px; background: #2c3e50; color: #fff; font-size: .95rem; cursor: pointer; }
.flash { padding: .7rem 1rem; border-radius: 6px; margin-bottom: 1rem; font-size: .88rem; }
.flash.ok { background: #eafaf1; border: 1px solid #a9dfbf; color: #1e8449; }
.flash.ng { background: #fdedec; border: 1px solid #f5b7b1; color: #922b21; }
.hint { font-size: .78rem; color: #888; margin-top: .3rem; }
</style>
</head>
<body>
<div class="topbar">
    <h1>パスワード変更</h1>
    <div><a href="index.php">← 申請一覧</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">
<?php if ($msg): ?><div class="flash <?= $ok ? 'ok' : 'ng' ?>"><?= h($msg) ?></div><?php endif; ?>
    <div class="card">
        <h2>管理者パスワードを変更する</h2>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
            <label for="current">現在のパスワード</label>
            <input type="password" id="current" name="current" required autocomplete="current-password">
            <label for="new">新しいパスワード（8文字以上）</label>
            <input type="password" id="new" name="new" minlength="8" required autocomplete="new-password">
            <p class="hint">推測されにくいよう、12文字以上で、名前などを含まないものをおすすめします。</p>
            <label for="new2">新しいパスワード（確認）</label>
            <input type="password" id="new2" name="new2" minlength="8" required autocomplete="new-password">
            <button type="submit">変更する</button>
        </form>
    </div>
</div>
</body>
</html>
