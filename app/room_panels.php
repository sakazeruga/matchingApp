<?php
// chat.php から読み込む：はれるの同席、デートの約束、ふたりの関係のパネル
// 使う変数: $pdo, $mid, $tid, $t（相手）, $pair, $h_mine, $h_theirs, $dates, $rel
if (!isset($pdo, $mid, $tid)) exit;
$csrf_field = '<input type="hidden" name="csrf" value="' . h(app_csrf()) . '"><input type="hidden" name="with" value="' . (int)$tid . '">';
$tn = h((string)$t['nickname']);
$now = time();
$upcoming = array_filter($dates, fn($d) => $d['status'] === 'agreed' && strtotime((string)$d['starts_at']) > $now - 12 * 3600);
$waiting  = array_filter($dates, fn($d) => $d['status'] === 'proposed');
?>
<style>
details.panel > summary { cursor: pointer; font-weight: bold; font-size: .9rem; color: #3b2a7a; list-style: none; display: flex; align-items: center; gap: .5rem; }
details.panel > summary::-webkit-details-marker { display: none; }
details.panel > summary::after { content: '＋'; margin-left: auto; color: #9b8fd0; }
details.panel[open] > summary::after { content: '－'; }
details.panel .inner { margin-top: .7rem; }
.chips { display: flex; gap: .4rem; flex-wrap: wrap; }
.chips form { display: inline; }
.datecard { border: 1px solid #eee9fb; border-radius: 10px; padding: .6rem .7rem; margin-top: .5rem; font-size: .86rem; }
.datecard .when { font-weight: bold; color: #3b2a7a; }
.inline-form { display: flex; gap: .5rem; flex-wrap: wrap; margin-top: .5rem; }
.inline-form input, .inline-form select { width: auto; flex: 1 1 140px; }
.badge-s { display: inline-block; font-size: .7rem; border-radius: 8px; padding: .05rem .45rem; background: #eafaf0; color: #1e7a45; margin-left: .3rem; }
</style>

<?php // ---------------------------------------------------------------- はれるの同席 ?>
<details class="panel" id="room" <?= ($h_mine && $h_theirs) ? 'open' : '' ?>>
    <summary>はれるを呼ぶ（3人で話す）<?php if ($h_mine && $h_theirs): ?><span class="badge-s">ふたりともOK</span><?php endif; ?></summary>
    <div class="inner">
<?php if ($h_mine && $h_theirs): ?>
        <p class="sub">はれるの言葉は、ふたりの両方に見えます。はれるは、どちらかの相談の内容は話しません。</p>
        <div class="chips" style="margin-top:.5rem">
<?php foreach (['topic' => '話題をふってもらう', 'common' => 'ふたりの共通点を聞く', 'ease' => '空気をやわらげてもらう'] as $mode => $label): ?>
            <form method="post" action="room.php"><?= $csrf_field ?><input type="hidden" name="action" value="hareru_call"><input type="hidden" name="mode" value="<?= $mode ?>">
                <button class="btn ghost sm" type="submit"><?= h($label) ?></button></form>
<?php endforeach; ?>
        </div>
<?php elseif ($h_mine): ?>
        <p class="sub">あなたはOKにしています。<?= $tn ?>さんもOKにすると、はれるを呼べるようになります。</p>
<?php else: ?>
        <p class="sub">はれるがふたりのトークに入って、話題をふったり、共通点を伝えたりします。ふたりともOKにしたときだけ使えます。<?= $h_theirs ? $tn . 'さんは、すでにOKにしています。' : '' ?></p>
<?php endif; ?>
        <form method="post" action="room.php" style="margin-top:.6rem"><?= $csrf_field ?>
            <input type="hidden" name="action" value="<?= $h_mine ? 'hareru_off' : 'hareru_on' ?>">
            <button class="btn sm <?= $h_mine ? 'ghost' : '' ?>" type="submit"><?= $h_mine ? '同席をやめる' : 'はれるの同席をOKにする' ?></button>
        </form>
    </div>
</details>

<?php // ---------------------------------------------------------------- デート ?>
<details class="panel" id="dates" <?= ($waiting || $upcoming) ? 'open' : '' ?>>
    <summary>デートの約束<?php if ($waiting): ?><span class="badge-s" style="background:#fff2e0;color:#a85d00">お返事待ち <?= count($waiting) ?></span><?php endif; ?></summary>
    <div class="inner">
<?php foreach ($dates as $d):
    $did = (int)$d['id'];
    $start = strtotime((string)$d['starts_at']);
    $mine_prop = (int)$d['proposed_by'] === $mid;
    $ci = $d['status'] === 'agreed' ? date_checkins($pdo, $did) : [];
    $refl = ($d['status'] === 'agreed' && $start <= $now) ? date_reflection($pdo, $did, $mid) : null;
    $their_refl = $refl ? date_reflection($pdo, $did, $tid) : null; ?>
        <div class="datecard">
            <div class="when"><?= h(date_label((string)$d['starts_at'])) ?>／<?= h($d['place']) ?></div>
<?php if ($d['note'] !== ''): ?><div class="sub" style="white-space:pre-wrap"><?= h($d['note']) ?></div><?php endif; ?>
<?php if ($d['status'] === 'proposed'): ?>
            <div class="sub" style="margin-top:.3rem"><?= $mine_prop ? $tn . 'さんのお返事を待っています' : $tn . 'さんからの提案です' ?></div>
            <div class="chips" style="margin-top:.4rem">
<?php if (!$mine_prop): ?>
                <form method="post" action="room.php"><?= $csrf_field ?><input type="hidden" name="date_id" value="<?= $did ?>"><button class="btn sm" name="action" value="date_agree">OK</button></form>
                <form method="post" action="room.php"><?= $csrf_field ?><input type="hidden" name="date_id" value="<?= $did ?>"><button class="btn ghost sm" name="action" value="date_decline">都合が合わない</button></form>
<?php else: ?>
                <form method="post" action="room.php"><?= $csrf_field ?><input type="hidden" name="date_id" value="<?= $did ?>"><button class="btn ghost sm" name="action" value="date_cancel">取り消す</button></form>
<?php endif; ?>
            </div>
<?php elseif ($start > $now): ?>
            <div class="sub" style="margin-top:.3rem">約束が決まっています。</div>
            <div class="hint">はじめて会うときは、人の多い昼間の場所で。帰りの時間を決めておき、家や職場はまだ教えなくて大丈夫です。少しでも怖いと感じたら、その場を離れてかまいません。</div>
            <div class="chips" style="margin-top:.4rem">
                <form method="post" action="room.php" onsubmit="return confirm('この約束を取り消します。よろしいですか？')"><?= $csrf_field ?><input type="hidden" name="date_id" value="<?= $did ?>"><button class="btn ghost sm" name="action" value="date_cancel">取り消す</button></form>
            </div>
<?php else: ?>
            <div class="chips" style="margin-top:.4rem">
<?php if (empty($ci[$mid]['met'])): ?>
                <form method="post" action="room.php"><?= $csrf_field ?><input type="hidden" name="date_id" value="<?= $did ?>"><button class="btn ghost sm" name="action" value="date_met">会えた</button></form>
<?php endif; ?>
<?php if (empty($ci[$mid]['home'])): ?>
                <form method="post" action="room.php"><?= $csrf_field ?><input type="hidden" name="date_id" value="<?= $did ?>"><button class="btn ghost sm" name="action" value="date_home">無事に帰宅した</button></form>
<?php else: ?>
                <span class="sub">帰宅を記録しました</span>
<?php endif; ?>
                <a class="btn warn sm" href="report.php?id=<?= (int)$tid ?>&ctx=chat">困ったことがあった</a>
            </div>
<?php if (!$refl): ?>
            <form method="post" action="room.php" style="margin-top:.6rem"><?= $csrf_field ?>
                <input type="hidden" name="action" value="date_reflect"><input type="hidden" name="date_id" value="<?= $did ?>">
                <div class="sub">ふりかえり（<?= $tn ?>さんには見えません）</div>
                <div class="inline-form">
                    <select name="feeling" aria-label="楽しさ"><?php for ($i = 5; $i >= 1; $i--): ?><option value="<?= $i ?>" <?= $i === 3 ? 'selected' : '' ?>>楽しさ <?= str_repeat('★', $i) ?></option><?php endfor; ?></select>
                    <select name="again" aria-label="また会いたいか"><option value="yes">また会いたい</option><option value="maybe" selected>まだ分からない</option><option value="no">もう会わなくていい</option></select>
                </div>
                <textarea name="note" rows="2" maxlength="1000" placeholder="うれしかったこと、気になったこと（任意）" style="margin-top:.5rem"></textarea>
                <button class="btn sm" type="submit" style="margin-top:.5rem">はれるにふりかえりを渡す</button>
            </form>
<?php else: ?>
            <div style="margin-top:.6rem">
                <div class="sub">あなたのふりかえり：楽しさ <?= str_repeat('★', (int)$refl['feeling']) ?>／<?= h(['yes' => 'また会いたい', 'maybe' => 'まだ分からない', 'no' => 'もう会わなくていい'][$refl['again']] ?? '') ?></div>
<?php if ($refl['advice']): ?><div class="msg hareru" style="max-width:100%;margin-top:.4rem"><b>はれる（あなただけに）</b><?= h($refl['advice']) ?></div><?php endif; ?>
<?php if ($refl['again'] === 'yes' && $their_refl && $their_refl['again'] === 'yes'): ?>
                <div class="hint">ふたりとも「また会いたい」と答えています。次の約束を決めてみましょう。</div>
<?php endif; ?>
            </div>
<?php endif; ?>
<?php endif; ?>
        </div>
<?php endforeach; ?>

        <form method="post" action="room.php" style="margin-top:.8rem"><?= $csrf_field ?>
            <input type="hidden" name="action" value="date_propose">
            <div class="sub">新しくデートを提案する</div>
            <div class="inline-form">
                <input type="datetime-local" name="starts_at" required min="<?= date('Y-m-d\TH:i', $now + 3600) ?>" max="<?= date('Y-m-d\TH:i', $now + 90 * 86400) ?>">
                <input type="text" name="place" maxlength="120" required placeholder="場所（例：渋谷駅の近くのカフェ）">
            </div>
            <input type="text" name="note" maxlength="300" placeholder="ひとこと（任意）" style="margin-top:.5rem">
            <button class="btn sm" type="submit" style="margin-top:.5rem">提案する</button>
        </form>
    </div>
</details>

<?php // ---------------------------------------------------------------- ふたりの関係 ?>
<details class="panel" id="couple" <?= ($pair['pending_status'] || $rel !== 'none') ? 'open' : '' ?>>
    <summary>ふたりの関係<?php if ($rel !== 'none'): ?><span class="badge-s"><?= h(pair_status_label($rel)) ?></span><?php endif; ?></summary>
    <div class="inner">
<?php if ($pair['pending_status']): ?>
<?php if ((int)$pair['pending_by'] === $mid): ?>
        <p class="sub">「<?= h(pair_status_label((string)$pair['pending_status'])) ?>」の報告を、<?= $tn ?>さんが確かめるのを待っています。</p>
<?php else: ?>
        <p class="sub"><?= $tn ?>さんから「<?= h(pair_status_label((string)$pair['pending_status'])) ?>」の報告が届いています。</p>
        <div class="chips" style="margin-top:.4rem">
            <form method="post" action="room.php"><?= $csrf_field ?><button class="btn sm" name="action" value="couple_confirm">そのとおり</button></form>
            <form method="post" action="room.php"><?= $csrf_field ?><button class="btn ghost sm" name="action" value="couple_reject">まだちがう</button></form>
        </div>
<?php endif; ?>
<?php endif; ?>

<?php if ($rel === 'none'): ?>
<?php if (!$pair['pending_status']): ?>
        <p class="sub">お付き合いを始めたら、はれるに教えてください。ふたりとも確かめると「交際中」になり、新しい出会いの一覧はお休みになります。</p>
        <form method="post" action="room.php" style="margin-top:.5rem"><?= $csrf_field ?><input type="hidden" name="status" value="dating">
            <button class="btn sm" name="action" value="couple_propose">交際を始めたことを報告する</button></form>
<?php endif; ?>
<?php else: $mission = ($pair['mission_week'] === couple_week_key()) ? (string)$pair['mission'] : ''; ?>
        <div style="margin-top:.2rem">
            <div class="sub">今週のふたりのミッション</div>
<?php if ($mission !== ''): ?>
            <div class="msg hareru" style="max-width:100%;margin-top:.3rem"><b>はれる</b><?= h($mission) ?></div>
<?php else: ?>
            <form method="post" action="room.php" style="margin-top:.3rem"><?= $csrf_field ?><button class="btn ghost sm" name="action" value="mission">今週のミッションをもらう</button></form>
<?php endif; ?>
        </div>
        <p class="sub" style="margin-top:.7rem">すれ違いや悩みは、右上の「はれるに相談」から、いつでも相談できます（<?= $tn ?>さんには見えません）。</p>
        <div class="chips" style="margin-top:.6rem">
<?php if ($rel === 'dating' && !$pair['pending_status']): ?>
            <form method="post" action="room.php"><?= $csrf_field ?><input type="hidden" name="status" value="married"><button class="btn ghost sm" name="action" value="couple_propose">成婚を報告する</button></form>
<?php endif; ?>
            <form method="post" action="room.php" onsubmit="return confirm('交際の記録を終えます。新しい出会いの一覧が、また表示されるようになります。よろしいですか？')"><?= $csrf_field ?><button class="btn ghost sm" name="action" value="couple_end">交際の記録を終える</button></form>
        </div>
<?php endif; ?>
    </div>
</details>
