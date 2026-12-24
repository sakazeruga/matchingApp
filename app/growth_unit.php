<?php
declare(strict_types=1);
// 単元の画面：読む → 確認 → 書く（はれるが採点）→ 今週やってみる。スイッチ growth_enabled が off のときは、成長ページへ戻す
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

if (!growth_active($pdo)) { header('Location: growth.php'); exit; }

$uid   = (string)($_GET['u'] ?? $_POST['u'] ?? '');
$units = growth_units();
$unit  = $units[$uid] ?? null;
$prog  = null;
try { $prog = $unit ? (growth_progress($pdo, $mid)[$uid] ?? null) : null; } catch (Throwable $e) { error_log('growth_unit: ' . $e->getMessage()); }
if (!$unit || !$prog) { app_set_flash(false, 'その単元は、いまは開けません。'); header('Location: growth.php#growth'); exit; }

$info   = growth_cat_info()[$unit['cat']] ?? ['name' => '', 'studion' => null];
$result = null; $error = null; $confirm = null; $answer = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        app_verify_csrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'read') {
            growth_mark_read($pdo, $mid, $uid);
            header('Location: growth_unit.php?u=' . urlencode($uid) . '#check'); exit;
        } elseif ($action === 'confirm') {
            $ch = (int)($_POST['pick'] ?? -1);
            if (isset($unit['check']['options'][$ch])) $confirm = ['pick' => $ch, 'ok' => $unit['check']['options'][$ch][1] === true];
        } elseif ($action === 'submit') {
            $answer = (string)($_POST['answer'] ?? '');
            $r = growth_submit_task($pdo, $mid, $unit, $answer);
            if (!$r['ok']) $error = $r['msg']; else $result = $r['result'];
            $prog = growth_progress($pdo, $mid)[$uid] ?? $prog;
        } elseif ($action === 'plan') {
            if (growth_save_action($pdo, $mid, $uid, (string)($_POST['plan'] ?? ''))) app_set_flash(true, '今週やってみることを、保存しました。');
            header('Location: growth_unit.php?u=' . urlencode($uid) . '#plan'); exit;
        } elseif ($action === 'done') {
            growth_mark_action_done($pdo, $mid, $uid, ($_POST['done'] ?? '') === '1');
            app_set_flash(true, '記録しました。');
            header('Location: growth_unit.php?u=' . urlencode($uid) . '#plan'); exit;
        }
        $prog = growth_progress($pdo, $mid)[$uid] ?? $prog;
    }
} catch (Throwable $e) {
    error_log('growth_unit: ' . $e->getMessage());
    $error = 'うまく処理できませんでした。しばらくしてから、もう一度お試しください。';
}

$status = (string)$prog['status'];
app_head($unit['title'], $me, 'growth');
?>
<style>
.check { display: flex; gap: .6rem; align-items: flex-start; padding: .45rem 0; border-top: 1px solid #f0edf8; }
.check input { width: auto; margin-top: .25rem; }
.sec { font-size: .8rem; color: #7a6aa8; font-weight: bold; margin: .7rem 0 .2rem; }
.say { background: #f7f5fd; border-radius: 8px; padding: .4rem .7rem; margin: .25rem 0; font-size: .86rem; line-height: 1.7; }
.say.ng { background: #fff4f2; }
.p { font-size: .88rem; line-height: 1.8; color: #444; }
</style>
<p class="sub"><a href="growth.php#growth">← 成長の記録</a></p>
<h1><?= h($unit['title']) ?> <span class="tag"><?= h($info['name']) ?></span></h1>
<?php app_flash(); ?>
<?php if ($error): ?><div class="flash ng"><?= h($error) ?></div><?php endif; ?>

<div class="panel">
    <h2>1. 読む（3分）</h2>
    <div class="sec">どんな場面で起きるか</div>
    <p class="p"><?= h($unit['when']) ?></p>
    <div class="sec">なぜ、関係に効くか</div>
    <p class="p"><?= h($unit['why']) ?></p>
    <div class="sec">ありがちな言い方</div>
<?php foreach ($unit['phrases'] as $s): ?><div class="say ng"><?= h($s) ?></div><?php endforeach; ?>
    <div class="sec">言い換えの例</div>
<?php foreach ($unit['rewrite'] as $s): ?><div class="say"><?= h($s) ?></div><?php endforeach; ?>
<?php if ($info['studion']): ?>
    <p class="sub" style="margin-top:.6rem">この力に近い練習は、スタディオンの「<?= h(STUDION_POWERS[$info['studion']] ?? '') ?>」です（<a href="practice.php">スタディオンで練習</a>）。</p>
<?php endif; ?>
<?php if ($status === 'assigned'): ?>
    <form method="post" style="margin-top:.8rem">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="u" value="<?= h($uid) ?>">
        <input type="hidden" name="action" value="read">
        <button class="btn" type="submit">読んだ。次へ進む</button>
    </form>
<?php endif; ?>
</div>

<?php if ($status !== 'assigned' && $status !== 'skipped'): ?>
<div class="panel" id="check">
    <h2>2. 確認（点数には入りません）</h2>
    <p class="p"><?= h($unit['check']['scene']) ?></p>
<?php if ($confirm): ?>
<?php foreach ($unit['check']['options'] as $i => $o): ?>
    <div class="say<?= $confirm['pick'] === $i && !$confirm['ok'] ? ' ng' : '' ?>"><?= $confirm['pick'] === $i ? '▶ ' : '' ?><?= h($o[0]) ?></div>
<?php endforeach; ?>
    <p class="hint"><?= $confirm['ok'] ? 'そのとおりです。' : 'ほかの選び方もありますが、こちらが近いです。' ?><?= h($unit['check']['explain']) ?></p>
<?php else: ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="u" value="<?= h($uid) ?>">
        <input type="hidden" name="action" value="confirm">
<?php foreach ($unit['check']['options'] as $i => $o): ?>
        <label class="check"><input type="radio" name="pick" value="<?= (int)$i ?>" required><span><?= h($o[0]) ?></span></label>
<?php endforeach; ?>
        <button class="btn sm" type="submit" style="margin-top:.5rem">答え合わせ</button>
    </form>
<?php endif; ?>
</div>

<div class="panel" id="task">
    <h2>3. 書く（<?= (int)GROWTH_TASK_MIN_CHARS ?>〜<?= (int)GROWTH_TASK_MAX_CHARS ?>字）</h2>
<?php if ($status === 'passed' || $result): ?>
<?php if ($result): ?>
    <div class="reason"><?= h($result['feedback']) ?></div>
<?php if ($result['safety']): ?>
    <div class="hint">書いてくださった中に、つらい状況や、危ないと感じる出来事があるかもしれません。ひとりで抱え込まず、信頼できる人や、次の相談窓口に話してみてください。運営に相談することもできます。<br>
        ・DV相談ナビ <b>#8008</b>（最寄りの相談窓口につながります）<br>
        ・DV相談＋ <b>0120-279-889</b>（24時間・無料）<br>
        ・警察相談専用電話 <b>#9110</b>（ストーカーなど。身の危険があるときは <b>110</b>）<br>
        ・よりそいホットライン <b>0120-279-338</b>（24時間・無料）</div>
<?php endif; ?>
<?php if (!$result['passed']): ?>
    <p class="sub" style="margin-top:.5rem">もう少し書き足して、もう一度送ってみましょう。</p>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<?php if ($status === 'passed' && !$result): ?>
    <p class="p">この課題は、終えています。おつかれさまでした。</p>
<?php elseif ($status === 'passed'): ?>
    <p class="p" style="margin-top:.5rem">この課題を終えました。おつかれさまでした。</p>
<?php else: ?>
    <p class="p"><?= h($unit['prompt']) ?></p>
    <p class="hint">実名・勤務先・連絡先など、個人を特定できる情報は書かないでください。書いた文章は、はれる（AI）が読んで、フィードバックを返します。</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="u" value="<?= h($uid) ?>">
        <input type="hidden" name="action" value="submit">
        <textarea name="answer" rows="9" maxlength="<?= (int)GROWTH_TASK_MAX_CHARS + 100 ?>" required style="margin-top:.5rem"><?= h($answer) ?></textarea>
        <button class="btn" type="submit" style="margin-top:.5rem">送る</button>
    </form>
<?php endif; ?>
</div>
<?php endif; ?>

<?php if ($status === 'passed'): ?>
<div class="panel" id="plan">
    <h2>4. 今週やってみる</h2>
<?php if ($prog['action_plan'] === null): ?>
    <p class="p">今週、やってみることを1つ決めましょう。小さなことで大丈夫です（200字まで）。</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="u" value="<?= h($uid) ?>">
        <input type="hidden" name="action" value="plan">
        <textarea name="plan" rows="3" maxlength="200" required style="margin-top:.4rem"></textarea>
        <button class="btn sm" type="submit" style="margin-top:.5rem">決める</button>
    </form>
<?php else: ?>
    <div class="say"><?= h((string)$prog['action_plan']) ?></div>
<?php if ($prog['action_done'] === null): ?>
    <p class="sub" style="margin-top:.5rem">週末に、やってみたかどうかを教えてください（記録だけで、点数には入りません）。</p>
    <form method="post" style="display:flex;gap:.5rem">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="u" value="<?= h($uid) ?>">
        <input type="hidden" name="action" value="done">
        <button class="btn sm" type="submit" name="done" value="1">やった</button>
        <button class="btn sm ghost" type="submit" name="done" value="0">できなかった</button>
    </form>
<?php else: ?>
    <p class="sub" style="margin-top:.5rem"><?= (int)$prog['action_done'] === 1 ? 'やってみた、と記録しています。' : 'できなかった、と記録しています。できなくても大丈夫です。' ?></p>
<?php endif; ?>
<?php endif; ?>
</div>
<?php endif; ?>
<?php app_foot();
