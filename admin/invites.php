<?php
declare(strict_types=1);
// 招待コード（合言葉）の一覧・追加・無効化／有効化
require_once __DIR__ . '/auth.php';

$pdo = get_pdo();
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function invite_redirect(string $type, string $msg): never
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $msg];
    header('Location: invites.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_admin_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        $code = trim(mb_convert_kana((string)($_POST['code'] ?? ''), 'as'));
        $note = trim((string)($_POST['note'] ?? ''));
        if ($code === '') {
            // 空なら、まぎらわしい文字（0/O、1/l/I）を除いた8文字を自動で作る
            $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
            for ($i = 0; $i < 8; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        if (mb_strlen($code) < 4 || mb_strlen($code) > 64 || preg_match('/\s/u', $code)) {
            invite_redirect('error', '合言葉は、空白を含まない4〜64文字にしてください。');
        }
        if (mb_strlen($note) > 255) invite_redirect('error', 'メモは255文字以内にしてください。');
        try {
            $pdo->prepare('INSERT INTO invite_codes (code, note) VALUES (:c, :n)')->execute([':c' => $code, ':n' => $note]);
        } catch (PDOException $e) {
            invite_redirect('error', 'その合言葉は、すでに登録されています。');
        }
        invite_redirect('success', '合言葉を追加しました：' . $code);
    }

    if ($action === 'on' || $action === 'off') {
        $cid = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        if (!$cid) invite_redirect('error', '不正なリクエストです。');
        $pdo->prepare('UPDATE invite_codes SET active = :a WHERE id = :id')->execute([':a' => $action === 'on' ? 1 : 0, ':id' => $cid]);
        invite_redirect('success', $action === 'on' ? '有効にしました。' : '無効にしました。この合言葉では、新しく申し込めなくなります。');
    }

    invite_redirect('error', '不正なリクエストです。');
}

$rows = $pdo->query('SELECT id, code, note, active, used_count, created_at FROM invite_codes ORDER BY id DESC')->fetchAll();
$token = admin_csrf_token();
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>招待コード | 管理画面</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
        .topbar { background: #2c3e50; color: #fff; padding: .8rem 1.5rem; display: flex; align-items: center; justify-content: space-between; }
        .topbar a { color: #aab; font-size: .85rem; text-decoration: none; }
        .topbar a:hover { color: #fff; }
        .topbar h1 { font-size: 1rem; }
        .container { max-width: 820px; margin: 1.5rem auto; padding: 0 1rem; }
        .flash { padding: .7rem 1rem; border-radius: 6px; margin-bottom: 1rem; font-size: .9rem; }
        .flash.success { background: #eafaf1; border: 1px solid #a9dfbf; color: #1e8449; }
        .flash.error   { background: #fdedec; border: 1px solid #f5b7b1; color: #922b21; }
        .card { background: #fff; border-radius: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.07); padding: 1.5rem; margin-bottom: 1.2rem; }
        .card h2 { font-size: 1rem; color: #2c3e50; margin-bottom: 1rem; padding-bottom: .5rem; border-bottom: 2px solid #eee; }
        .form-row { display: flex; gap: .6rem; flex-wrap: wrap; align-items: flex-end; }
        .form-row label { font-size: .82rem; color: #555; display: block; }
        .form-row input { display: block; padding: .45rem .6rem; border: 1px solid #ccc; border-radius: 6px; font-size: .9rem; margin-top: .2rem; }
        .btn { padding: .5rem 1.2rem; border: none; border-radius: 6px; background: #2c3e50; color: #fff; cursor: pointer; font-size: .9rem; }
        .btn.sm { padding: .25rem .8rem; font-size: .8rem; }
        .btn.off { background: #c0392b; }
        .btn.on { background: #27ae60; }
        table { width: 100%; border-collapse: collapse; font-size: .88rem; }
        th { text-align: left; background: #2c3e50; color: #fff; padding: .5rem .7rem; font-size: .8rem; }
        td { padding: .55rem .7rem; border-bottom: 1px solid #eee; vertical-align: middle; }
        code { background: #f3f5f8; padding: 1px 6px; border-radius: 4px; }
        .state-on { color: #1e8449; font-weight: bold; }
        .state-off { color: #999; }
        .hint { font-size: .78rem; color: #888; line-height: 1.6; margin-top: .7rem; }
    </style>
</head>
<body>
<div class="topbar">
    <h1>招待コード（合言葉）</h1>
    <div style="display:flex;gap:1.2rem"><a href="index.php">← 申請一覧へ</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">
    <?php if ($flash): ?>
    <div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
    <?php endif; ?>

    <div class="card">
        <h2>合言葉を追加</h2>
        <form method="post" class="form-row">
            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="add">
            <label>合言葉（空なら自動で作る）<input type="text" name="code" maxlength="64" autocomplete="off"></label>
            <label>メモ（誰に渡すか・どの集まりか）<input type="text" name="note" maxlength="255" style="width:16rem" autocomplete="off"></label>
            <button class="btn" type="submit">追加</button>
        </form>
        <p class="hint">合言葉は、代表が直接お渡しした人だけが知っている形で運用してください。人や集まりごとに分けておくと、漏れたときにその合言葉だけ無効にできます。無効にしても、すでに申し込んだ人には影響しません。</p>
    </div>

    <div class="card">
        <h2>登録済みの合言葉</h2>
        <?php if (!$rows): ?>
        <p style="font-size:.88rem;color:#888">まだありません。</p>
        <?php else: ?>
        <table>
            <thead><tr><th>合言葉</th><th>メモ</th><th>使われた回数</th><th>状態</th><th>追加日</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
            <tr>
                <td><code><?= h($r['code']) ?></code>
                    <?php if ((int)$r['active']): $link = rtrim(APP_BASE_URL, '/') . '/?code=' . rawurlencode((string)$r['code']); ?>
                    <div style="margin-top:4px;font-size:.78rem">
                        <input type="text" readonly value="<?= h($link) ?>" onclick="this.select()" style="width:22em;max-width:100%;font-size:.78rem;padding:2px 4px">
                        <button type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value).then(()=>{this.textContent='コピーしました'})" style="font-size:.78rem">招待リンクをコピー</button>
                    </div>
                    <?php endif; ?>
                </td>
                <td><?= h($r['note']) ?></td>
                <td><?= (int)$r['used_count'] ?></td>
                <td><?= (int)$r['active'] ? '<span class="state-on">有効</span>' : '<span class="state-off">無効</span>' ?></td>
                <td style="white-space:nowrap"><?= h(substr((string)$r['created_at'], 0, 10)) ?></td>
                <td>
                    <form method="post" onsubmit="return confirm('<?= (int)$r['active'] ? '無効にします。この合言葉では、新しく申し込めなくなります。' : '有効にします。' ?>よろしいですか？')">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <input type="hidden" name="action" value="<?= (int)$r['active'] ? 'off' : 'on' ?>">
                        <button class="btn sm <?= (int)$r['active'] ? 'off' : 'on' ?>" type="submit"><?= (int)$r['active'] ? '無効にする' : '有効にする' ?></button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
