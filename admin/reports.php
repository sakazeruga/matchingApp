<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

$pdo = get_pdo();

$reasons = [
    'harassment' => 'しつこい・不快な言動', 'threat' => '暴言・脅し・攻撃的な言動', 'sexual' => '性的に不適切な内容',
    'spam' => '勧誘・詐欺・営業目的', 'impersonation' => 'なりすまし・虚偽のプロフィール', 'other' => 'その他',
    'fear' => '【優先】怖い・威圧された', 'dv_sign' => '【優先】DVの兆し（束縛・怒鳴る・お金の要求など）',   // マッチングの新しい流れで追加した区分
];
$status_labels = ['open' => ['未対応', '#c0392b'], 'handled' => ['対応済み', '#27ae60'], 'dismissed' => ['却下', '#7f8c8d']];

// ---- 操作 ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_admin_csrf();
    $rid    = (int)($_POST['report_id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');

    $st = $pdo->prepare('SELECT reported_id FROM reports WHERE id = :id');
    $st->execute([':id' => $rid]);
    $target = $st->fetchColumn();

    if ($target !== false) {
        if ($action === 'handled' || $action === 'dismissed') {
            $pdo->prepare('UPDATE reports SET status = :s, handled_at = NOW() WHERE id = :id')->execute([':s' => $action, ':id' => $rid]);
            $_SESSION['flash'] = ['type' => 'success', 'message' => "通報 #{$rid} を「" . $status_labels[$action][0] . '」にしました。'];
        } elseif ($action === 'suspend') {
            $pdo->prepare('UPDATE members SET suspended = 1 WHERE applicant_id = :t')->execute([':t' => $target]);
            $pdo->prepare("UPDATE reports SET status = 'handled', handled_at = NOW() WHERE reported_id = :t AND status = 'open'")->execute([':t' => $target]);
            $_SESSION['flash'] = ['type' => 'success', 'message' => "会員 #{$target} を停止しました（この会員への未対応の通報は、対応済みにしました）。"];
        } elseif ($action === 'unsuspend') {
            $pdo->prepare('UPDATE members SET suspended = 0 WHERE applicant_id = :t')->execute([':t' => $target]);
            $_SESSION['flash'] = ['type' => 'success', 'message' => "会員 #{$target} の停止を解除しました。"];
        }
    }
    header('Location: reports.php' . (isset($_GET['s']) ? '?s=' . urlencode((string)$_GET['s']) : ''));
    exit;
}

$filter = (string)($_GET['s'] ?? 'open');
if (!in_array($filter, ['open', 'handled', 'dismissed', 'all'], true)) $filter = 'open';

$counts = ['open' => 0, 'handled' => 0, 'dismissed' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) c FROM reports GROUP BY status')->fetchAll() as $r) $counts[$r['status']] = (int)$r['c'];

$sql = 'SELECT r.*, ra.nickname AS reporter_name, ta.nickname AS reported_name, tm.suspended AS reported_suspended,
               (SELECT COUNT(*) FROM reports x WHERE x.reported_id = r.reported_id) AS reported_total
        FROM reports r
        JOIN applicants ra ON ra.id = r.reporter_id
        JOIN applicants ta ON ta.id = r.reported_id
        JOIN members tm ON tm.applicant_id = r.reported_id'
     . ($filter === 'all' ? '' : ' WHERE r.status = :s')
     . " ORDER BY (r.reason IN ('fear','dv_sign')) DESC, r.id DESC LIMIT 200";   // 怖い・DVの兆しは、先に確認する
$st = $pdo->prepare($sql);
$filter === 'all' ? $st->execute() : $st->execute([':s' => $filter]);
$rows = $st->fetchAll();

$msg_st = $pdo->prepare(
    'SELECT from_id, body, created_at FROM messages
     WHERE (from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2) ORDER BY id DESC LIMIT 15'
);

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$token = admin_csrf_token();
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>通報 | 管理画面</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
.topbar { background: #2c3e50; color: #fff; padding: .8rem 1.5rem; display: flex; align-items: center; justify-content: space-between; }
.topbar h1 { font-size: 1rem; }
.topbar a { color: #aab; font-size: .85rem; text-decoration: none; margin-left: 1.2rem; }
.topbar a:hover { color: #fff; }
.container { max-width: 900px; margin: 1.5rem auto; padding: 0 1rem; }
.tabs { display: flex; gap: .5rem; margin-bottom: 1.2rem; flex-wrap: wrap; }
.tab { padding: .4rem 1rem; border-radius: 20px; font-size: .85rem; text-decoration: none; background: #fff; color: #555; border: 1px solid #ddd; }
.tab.active { background: #2c3e50; color: #fff; border-color: #2c3e50; }
.flash { padding: .7rem 1rem; border-radius: 6px; margin-bottom: 1rem; font-size: .9rem; }
.flash.success { background: #eafaf1; border: 1px solid #a9dfbf; color: #1e8449; }
.card { background: #fff; border-radius: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.07); padding: 1.1rem 1.3rem; margin-bottom: 1rem; }
.head { display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap; font-size: .85rem; color: #666; margin-bottom: .6rem; }
.badge { display: inline-block; padding: 2px 9px; border-radius: 12px; font-size: .75rem; font-weight: bold; color: #fff; }
dl { display: grid; grid-template-columns: 90px 1fr; gap: .35rem .8rem; font-size: .88rem; }
dt { color: #888; }
.detail { background: #f8f9fb; border-left: 3px solid #4a90d9; padding: .5rem .8rem; border-radius: 0 4px 4px 0; white-space: pre-wrap; word-break: break-word; }
details { margin-top: .7rem; }
summary { cursor: pointer; color: #2980b9; font-size: .85rem; }
.chat { margin-top: .5rem; background: #fafafa; border: 1px solid #eee; border-radius: 6px; padding: .6rem .8rem; font-size: .82rem; line-height: 1.7; }
.chat b { color: #2c3e50; }
.actions { display: flex; gap: .5rem; flex-wrap: wrap; margin-top: .9rem; }
.actions form { display: inline; }
.btn { padding: .45rem 1rem; border: none; border-radius: 6px; font-size: .85rem; cursor: pointer; color: #fff; }
.b-ok { background: #27ae60; } .b-no { background: #7f8c8d; } .b-sus { background: #c0392b; } .b-un { background: #2980b9; }
.empty { text-align: center; padding: 2rem; color: #999; }
.warn { color: #c0392b; font-weight: bold; }
</style>
</head>
<body>
<div class="topbar">
    <h1>通報</h1>
    <div><a href="index.php">← 申請一覧</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">
<?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>

    <div class="tabs">
        <a class="tab <?= $filter === 'open' ? 'active' : '' ?>" href="reports.php?s=open">未対応 (<?= $counts['open'] ?>)</a>
        <a class="tab <?= $filter === 'handled' ? 'active' : '' ?>" href="reports.php?s=handled">対応済み (<?= $counts['handled'] ?>)</a>
        <a class="tab <?= $filter === 'dismissed' ? 'active' : '' ?>" href="reports.php?s=dismissed">却下 (<?= $counts['dismissed'] ?>)</a>
        <a class="tab <?= $filter === 'all' ? 'active' : '' ?>" href="reports.php?s=all">すべて</a>
    </div>

<?php if (!$rows): ?>
    <div class="empty">該当する通報はありません。</div>
<?php endif; ?>
<?php foreach ($rows as $r): $sl = $status_labels[$r['status']]; ?>
    <div class="card">
        <div class="head">
            <span>通報 #<?= (int)$r['id'] ?>　<?= h((string)$r['created_at']) ?>　<?= $r['context'] === 'chat' ? 'メッセージ画面から' : 'プロフィールから' ?></span>
            <span class="badge" style="background:<?= $sl[1] ?>"><?= h($sl[0]) ?></span>
        </div>
        <dl>
            <dt>通報した人</dt><dd>#<?= (int)$r['reporter_id'] ?> <?= h($r['reporter_name']) ?></dd>
            <dt>通報された人</dt><dd>#<?= (int)$r['reported_id'] ?> <?= h($r['reported_name']) ?>
                <?php if ((int)$r['reported_suspended'] === 1): ?><span class="badge" style="background:#c0392b">停止中</span><?php endif; ?>
                <?php if ((int)$r['reported_total'] >= 2): ?><span class="warn">（この会員への通報は、合計 <?= (int)$r['reported_total'] ?>件）</span><?php endif; ?>
                <a href="detail.php?id=<?= (int)$r['reported_id'] ?>" style="font-size:.8rem;margin-left:.5rem">申請の詳細</a></dd>
            <dt>理由</dt><dd><?= h($reasons[$r['reason']] ?? $r['reason']) ?></dd>
<?php if ($r['detail'] !== ''): ?>
            <dt>詳しい内容</dt><dd><div class="detail"><?= h($r['detail']) ?></div></dd>
<?php endif; ?>
        </dl>
<?php if ($r['context'] === 'chat'):
    $msg_st->execute([':a' => $r['reporter_id'], ':b' => $r['reported_id'], ':b2' => $r['reported_id'], ':a2' => $r['reporter_id']]);
    $msgs = array_reverse($msg_st->fetchAll());
?>
        <details>
            <summary>ふたりの直近のメッセージ（最大15件）</summary>
            <div class="chat">
<?php if (!$msgs): ?>（メッセージはありません）<?php endif; ?>
<?php foreach ($msgs as $m): ?>
                <div><b><?= (int)$m['from_id'] === (int)$r['reporter_id'] ? '通報した人' : '通報された人' ?></b>
                    <span style="color:#aaa"><?= h(substr((string)$m['created_at'], 5, 11)) ?></span>　<?= h((string)$m['body']) ?></div>
<?php endforeach; ?>
            </div>
        </details>
<?php endif; ?>
        <div class="actions">
<?php foreach ([['handled', '対応済みにする', 'b-ok'], ['dismissed', '却下する', 'b-no']] as [$a, $label, $cls]):
    if ($r['status'] !== 'open') continue; ?>
            <form method="post"><input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="<?= $a ?>"><button class="btn <?= $cls ?>" type="submit"><?= $label ?></button></form>
<?php endforeach; ?>
<?php if ((int)$r['reported_suspended'] === 0): ?>
            <form method="post" onsubmit="return confirm('この会員を停止します（ログイン不可、一覧・メッセージに出なくなります）。よろしいですか？')"><input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="suspend"><button class="btn b-sus" type="submit">会員を停止する</button></form>
<?php else: ?>
            <form method="post"><input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="unsuspend"><button class="btn b-un" type="submit">停止を解除する</button></form>
<?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
</div>
</body>
</html>
