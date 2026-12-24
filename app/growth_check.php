<?php
declare(strict_types=1);
// 場面チェック（最初の場面チェック／伸びを確かめる再診断）。スイッチ growth_enabled が off のときは、成長ページへ戻す
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

if (!growth_active($pdo)) { header('Location: growth.php'); exit; }

$female = ($me['gender'] ?? '') === 'female';
try {
    $base = growth_baseline($pdo, $mid);
} catch (Throwable $e) {
    error_log('growth_check: ' . $e->getMessage());
    app_set_flash(false, 'うまく開けませんでした。しばらくしてから、もう一度お試しください。');
    header('Location: growth.php'); exit;
}
$kind   = $base ? 'retest' : 'baseline';
$error  = null;
$prefill_c = []; $prefill_s = [];

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        app_verify_csrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'start') {
            $sid = growth_start_check($pdo, $mid, $kind);
            if ($sid === null) app_set_flash(false, $kind === 'retest' ? 'いまは、伸びを確かめることができません。' : '始められませんでした。しばらくしてから、もう一度お試しください。');
            header('Location: ' . ($sid === null ? 'growth.php' : 'growth_check.php'));
            exit;
        }
        if ($action === 'submit') {
            $sid = (int)($_POST['snapshot'] ?? 0);
            $open = growth_open_snapshot($pdo, $mid, $kind);
            $prefill_c = array_map('strval', (array)($_POST['c'] ?? []));
            $prefill_s = array_map('strval', (array)($_POST['s'] ?? []));
            if (!$open || (int)$open['id'] !== $sid) {
                app_set_flash(false, 'この場面チェックは、すでに終わったか、無効になりました。');
                header('Location: growth.php'); exit;
            }
            $self = [];
            foreach ($prefill_s as $q => $v) $self[(int)$q] = (int)$v;
            $error = $kind === 'baseline'
                ? growth_complete_baseline($pdo, $mid, $sid, $prefill_c)
                : growth_complete_retest($pdo, $mid, $sid, $prefill_c, $self);
            if ($error === null) {
                app_set_flash(true, $kind === 'baseline' ? '最初の場面チェックが終わりました。今週の一歩が決まりました。' : '伸びを確かめました。結果を見てみましょう。');
                header('Location: growth.php#growth'); exit;
            }
        }
    }
    $open  = growth_open_snapshot($pdo, $mid, $kind);
    $info  = $kind === 'retest' ? growth_retest_info($pdo, $mid) : null;
    $items = growth_sjt_items();
    $rows  = $open ? growth_answer_rows($pdo, (int)$open['id']) : [];
    $self_ids = [];
    if ($open && $kind === 'retest') $self_ids = array_map('intval', (array)((json_decode((string)$open['self_json'], true) ?: [])['ids'] ?? []));
} catch (Throwable $e) {
    error_log('growth_check: ' . $e->getMessage());
    app_set_flash(false, 'うまく開けませんでした。しばらくしてから、もう一度お試しください。');
    header('Location: growth.php'); exit;
}

$likert = [1 => '全くそう思わない', 2 => 'そう思わない', 3 => 'どちらでもない', 4 => 'そう思う', 5 => 'とてもそう思う'];

app_head($kind === 'baseline' ? '最初の場面チェック' : '伸びを確かめる', $me, 'growth');
?>
<style>
.check { display: flex; gap: .6rem; align-items: flex-start; padding: .45rem 0; border-top: 1px solid #f0edf8; }
.check input { width: auto; margin-top: .25rem; }
.scene { font-weight: bold; color: #3b2a7a; font-size: .92rem; line-height: 1.7; margin-bottom: .3rem; }
</style>
<h1><?= $kind === 'baseline' ? '最初の場面チェック' : '伸びを確かめる' ?></h1>
<?php app_flash(); ?>
<?php if ($error): ?><div class="flash ng"><?= h($error) ?></div><?php endif; ?>

<?php if (!$open): ?>
<div class="panel">
<?php if ($kind === 'baseline'): ?>
    <h2>ふだんの関わり方を、場面で見てみます（約5分）</h2>
    <p class="sub">14の場面について、自分ならどうするかに近いものを選んでください。正解を当てるクイズではありません。いまの自分の選び方を知るためのものです。ここから、あなたに合った「今週の一歩」を決めます。</p>
    <form method="post" style="margin-top:.8rem">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="action" value="start">
        <button class="btn" type="submit">はじめる</button>
    </form>
<?php elseif ($info && $info['open']): ?>
    <h2>この4週間の伸びを確かめます（約10分）</h2>
    <p class="sub">場面の問題（21問）と、いくつかの質問に答えます。始めてから<?= (int)GROWTH_RETEST_EXPIRE_DAYS ?>日以内に終えてください（過ぎると無効になり、回数には数えません）。</p>
    <form method="post" style="margin-top:.8rem">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="action" value="start">
        <button class="btn" type="submit">はじめる</button>
    </form>
<?php else: ?>
    <h2>まだ、伸びを確かめる時期ではありません</h2>
    <p class="sub"><?php
        $r = $info['reason'] ?? '';
        if ($r === 'few_tasks') echo '「今週の一歩」の課題を、あと' . (int)$info['tasks_left'] . '個終えると、伸びを確かめられます。';
        elseif ($r === 'too_early') echo 'あと' . (int)$info['days_left'] . '日ほどで、伸びを確かめられます。それまで、今週の一歩をつづけてください。';
        elseif ($r === 'today_done') echo 'きょうは、すでに始めています。あしたまた、お試しください。';
        else echo 'いまは、お試しいただけません。';
    ?></p>
<?php endif; ?>
    <p style="margin-top:.8rem"><a class="btn ghost sm" href="growth.php#growth">成長の記録へ戻る</a></p>
</div>
<?php else: ?>
<form method="post">
    <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
    <input type="hidden" name="action" value="submit">
    <input type="hidden" name="snapshot" value="<?= (int)$open['id'] ?>">
    <p class="sub" style="margin:.2rem 0 .6rem">それぞれの場面で、自分ならどうするかに近いものを1つ選んでください。<?= $kind === 'retest' ? '' : '正解を当てるクイズではありません。' ?></p>
<?php $n = 0; foreach ($rows as $r): $it = $items[$r['item_id']] ?? null; if (!$it) continue; $n++; ?>
    <div class="panel">
        <div class="scene"><?= $n ?>. <?= h($it['scene']) ?></div>
<?php foreach ($r['order'] as $pos => $oi): if (!isset($it['options'][$oi])) continue; ?>
        <label class="check">
            <input type="radio" name="c[<?= h($r['item_id']) ?>]" value="<?= (int)$pos ?>" <?= (($prefill_c[$r['item_id']] ?? '') === (string)$pos) ? 'checked' : '' ?>>
            <span><?= h($it['options'][$oi][0]) ?></span>
        </label>
<?php endforeach; ?>
    </div>
<?php endforeach; ?>

<?php if ($kind === 'retest' && $self_ids): ?>
    <h1 style="margin-top:1.2rem">いまの自分について</h1>
    <p class="sub" style="margin-bottom:.4rem">あてはまる度合いを選んでください。この質問は、運営が確認のために使うもので、点数や「今週の一歩」には入りません。</p>
<?php $love = growth_love_questions(); $n2 = 0; foreach ($self_ids as $qid): $q = $love[$qid] ?? null; if (!$q) continue; if ($female) $q = short_apply_female_text($q); $n2++; ?>
    <div class="panel">
        <div class="scene"><?= $n2 ?>. <?= h($q['text']) ?></div>
<?php if ($q['q_type'] === 'scenario'): foreach ($q['options'] as $opt): ?>
        <label class="check">
            <input type="radio" name="s[<?= (int)$qid ?>]" value="<?= (int)$opt['score'] ?>" <?= (($prefill_s[$qid] ?? '') === (string)$opt['score']) ? 'checked' : '' ?>>
            <span><?= h($opt['label']) ?></span>
        </label>
<?php endforeach; else: foreach ($likert as $v => $lab): ?>
        <label class="check">
            <input type="radio" name="s[<?= (int)$qid ?>]" value="<?= $v ?>" <?= (($prefill_s[$qid] ?? '') === (string)$v) ? 'checked' : '' ?>>
            <span><?= h($lab) ?></span>
        </label>
<?php endforeach; endif; ?>
    </div>
<?php endforeach; endif; ?>
    <button class="btn full" type="submit" style="margin-top:.8rem">送る</button>
    <p class="sub" style="text-align:center;margin-top:.6rem"><a href="growth.php#growth">あとで続ける</a></p>
</form>
<?php endif; ?>
<?php app_foot();
