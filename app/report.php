<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

$tid = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'to', FILTER_VALIDATE_INT);
$ctx = (string)($_GET['ctx'] ?? $_POST['ctx'] ?? 'profile');
if (!in_array($ctx, ['profile', 'chat'], true)) $ctx = 'profile';
if (!$tid || $tid === $mid) { header('Location: index.php'); exit; }

$st = $pdo->prepare('SELECT a.nickname FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id = :id');
$st->execute([':id' => $tid]);
$t = $st->fetch();
if (!$t) { http_response_code(404); exit('会員が見つかりません。'); }

$reasons = app_report_reasons($pdo, $mid);
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $reason = (string)($_POST['reason'] ?? '');
    $detail = trim((string)($_POST['detail'] ?? ''));

    $cnt = $pdo->prepare('SELECT COUNT(*) FROM reports WHERE reporter_id = :m AND created_at > (NOW() - INTERVAL 1 DAY)');
    $cnt->execute([':m' => $mid]);

    if (!isset($reasons[$reason]))               $error = '通報の理由を選んでください。';
    elseif (mb_strlen($detail) > 500)            $error = '詳しい内容は、500文字以内で入力してください。';
    elseif ((int)$cnt->fetchColumn() >= 5)       $error = '通報の回数が多すぎます。時間をおいて、もう一度お試しください。';
    else {
        $pdo->prepare('INSERT INTO reports (reporter_id, reported_id, reason, detail, context) VALUES (:r, :t, :why, :d, :c)')
            ->execute([':r' => $mid, ':t' => $tid, ':why' => $reason, ':d' => $detail, ':c' => $ctx]);
        if (($_POST['also_block'] ?? '') === '1') {
            $pdo->prepare('INSERT IGNORE INTO blocks (blocker_id, blocked_id) VALUES (:a, :b)')->execute([':a' => $mid, ':b' => $tid]);
        }
        app_set_flash(true, '通報を受け付けました。運営が内容を確認します。ご連絡ありがとうございます。');
        header('Location: index.php');
        exit;
    }
}

app_head('通報する', $me);
?>
<a class="sub" href="<?= $ctx === 'chat' ? 'chat.php?with=' . (int)$tid : 'profile.php?id=' . (int)$tid ?>">← もどる</a>
<h1 style="margin-top:.6rem"><?= h($t['nickname']) ?>さんを通報する</h1>
<?php if ($error): ?><div class="flash ng"><?= h($error) ?></div><?php endif; ?>
<div class="card">
    <p class="sub" style="margin-bottom:.6rem">通報の内容は、運営だけが確認します。相手には伝わりません。</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="to" value="<?= (int)$tid ?>">
        <input type="hidden" name="ctx" value="<?= h($ctx) ?>">
        <label class="lbl">理由</label>
<?php foreach ($reasons as $k => $label): ?>
        <label style="display:flex;gap:.6rem;align-items:center;padding:.5rem 0;font-size:.92rem">
            <input type="radio" name="reason" value="<?= h($k) ?>" style="width:auto" required> <?= h($label) ?>
        </label>
<?php endforeach; ?>
        <label class="lbl" for="detail">詳しい内容（任意・500文字まで）</label>
        <textarea id="detail" name="detail" rows="4" maxlength="500" placeholder="いつ、どんなことがあったか、分かる範囲で書いてください"></textarea>
        <label style="display:flex;gap:.6rem;align-items:center;margin-top:1rem;font-size:.9rem">
            <input type="checkbox" name="also_block" value="1" style="width:auto" checked> あわせて、この方をブロックする
        </label>
        <button class="btn full" type="submit" style="margin-top:1.2rem">通報する</button>
    </form>
</div>
<?php app_foot();
