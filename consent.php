<?php
declare(strict_types=1);
// 同意の取り直し：同意の記録がない既存の会員・申請者が、アプリや審査に入るときに通るページ。
//   consent.php?next=app   … 会員アプリ（app/）に入る前
//   consent.php?next=flow  … 審査の流れ（assessment/）に入る前
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/consent_lib.php';

if (session_status() === PHP_SESSION_NONE) session_start();

$next = (string)($_GET['next'] ?? $_POST['next'] ?? '');
if (!in_array($next, ['app', 'flow'], true)) $next = 'app';

$id = $next === 'app' ? (int)($_SESSION['member_id'] ?? 0) : (int)($_SESSION['applicant_id'] ?? 0);
if (!$id) {
    header('Location: ' . ($next === 'app' ? 'app/login.php' : 'index.php'));
    exit;
}

$pdo = get_pdo();
$dest = $next === 'app' ? 'app/index.php' : 'assessment/flow.php?id=' . $id;

if (consent_has($pdo, $id)) { header('Location: ' . $dest); exit; }

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!consent_all_posted($_POST)) {
        $error = '4つすべてに同意していただく必要があります。同意されない場合は、サービスをご利用いただけません。';
    } else {
        $ok = $pdo->prepare('SELECT 1 FROM applicants WHERE id = :id');
        $ok->execute([':id' => $id]);
        if (!$ok->fetchColumn()) { http_response_code(404); exit('申請が見つかりません。'); }
        consent_record($pdo, $id);
        header('Location: ' . $dest);
        exit;
    }
}

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ご利用にあたっての同意 | YURIERA</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Hiragino Kaku Gothic ProN', 'Meiryo', sans-serif; background: #f0f4f8; color: #333; padding: 2rem 1rem; }
        .container { max-width: 640px; margin: 0 auto; background: #fff; border-radius: 12px; box-shadow: 0 2px 12px rgba(0,0,0,.08); padding: 2rem; }
        h1 { font-size: 1.3rem; color: #4a90d9; margin-bottom: .8rem; }
        p.lead { font-size: .9rem; line-height: 1.7; color: #555; }
        .err { background: #fff0ee; color: #a8321f; border-radius: 8px; padding: .7rem 1rem; font-size: .88rem; margin-top: 1rem; }
        button[type="submit"] { display: block; width: 100%; padding: .9rem; background: #4a90d9; color: #fff; border: none; border-radius: 8px; font-size: 1.05rem; cursor: pointer; }
<?= consent_css() ?>
    </style>
</head>
<body>
<div class="container">
    <h1>ご利用にあたっての同意</h1>
    <p class="lead">個人情報の扱いと、AI の利用について、あらためて同意をいただいています。内容をお読みのうえ、すべてにチェックを入れてください。</p>
<?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
    <form method="post" action="consent.php">
        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
        <input type="hidden" name="next" value="<?= h($next) ?>">
<?php consent_render(''); ?>
        <button type="submit">同意して進む</button>
    </form>
    <p class="lead" style="margin-top:1rem;font-size:.8rem"><a href="<?= $next === 'app' ? 'app/logout.php' : 'index.php' ?>">同意しない（ここで終わる）</a></p>
</div>
</body>
</html>
