<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

$tid = filter_input(INPUT_GET, 'with', FILTER_VALIDATE_INT);
if (!$tid || $tid === $mid || !app_is_match($pdo, $mid, $tid)) {
    app_set_flash(false, 'マッチが成立していない相手には、メッセージを送れません。');
    header('Location: matches.php');
    exit;
}

$st = $pdo->prepare('SELECT a.nickname, m.age_range, m.area FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id = :id AND m.suspended = 0');
$st->execute([':id' => $tid]);
$t = $st->fetch();
if (!$t) { header('Location: matches.php'); exit; }

$pdo->prepare('UPDATE messages SET read_at = NOW() WHERE from_id = :o AND to_id = :m AND read_at IS NULL')->execute([':o' => $tid, ':m' => $mid]);

$st = $pdo->prepare(
    'SELECT * FROM (SELECT * FROM messages WHERE (from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2) ORDER BY id DESC LIMIT 200) x ORDER BY id'
);
$st->execute([':a' => $mid, ':b' => $tid, ':b2' => $tid, ':a2' => $mid]);
$msgs = $st->fetchAll();
$last_id = $msgs ? (int)end($msgs)['id'] : 0;

// はれるが同席して書いたメッセージを、時刻の順に混ぜる
[$pa, $pb] = pair_ids($mid, $tid);
$since = $msgs ? (string)$msgs[0]['created_at'] : '1970-01-01 00:00:00';   // 読み込んだメッセージより前の、はれるの発言は出さない
$st = $pdo->prepare('SELECT * FROM (SELECT * FROM hareru_posts WHERE a_id = :a AND b_id = :b AND created_at >= :s ORDER BY id DESC LIMIT 50) x ORDER BY id');
$st->execute([':a' => $pa, ':b' => $pb, ':s' => $since]);
$hposts = $st->fetchAll();
$last_hid = $hposts ? (int)end($hposts)['id'] : 0;
$timeline = [];
foreach ($msgs as $m)   $timeline[] = ['t' => (string)$m['created_at'], 'k' => 'm' . str_pad((string)$m['id'], 10, '0', STR_PAD_LEFT), 'm' => $m];
foreach ($hposts as $p) $timeline[] = ['t' => (string)$p['created_at'], 'k' => 'h' . str_pad((string)$p['id'], 10, '0', STR_PAD_LEFT), 'h' => $p];
usort($timeline, fn($x, $y) => [$x['t'], $x['k']] <=> [$y['t'], $y['k']]);

$pair = pair_get($pdo, $mid, $tid);
[$h_mine, $h_theirs] = pair_hareru($pair, $mid);
$dates = dates_for_pair($pdo, $mid, $tid);
$rel = (string)$pair['status'];

app_head($t['nickname'], $me, 'matches');
?>
<style>
.thread { display: flex; flex-direction: column; gap: .5rem; margin: .8rem 0; min-height: 40vh; }
.msg { max-width: 78%; padding: .55rem .85rem; border-radius: 14px; font-size: .9rem; line-height: 1.6; white-space: pre-wrap; word-break: break-word; }
.msg.theirs { align-self: flex-start; background: #fff; border-radius: 0 14px 14px 14px; box-shadow: 0 1px 6px rgba(60,30,120,.1); }
.msg.mine { align-self: flex-end; background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border-radius: 14px 0 14px 14px; }
.msg small { display: block; font-size: .65rem; opacity: .6; margin-top: .15rem; }
.msg.hareru { align-self: center; max-width: 88%; background: #fff8e6; color: #5a4520; border: 1px solid #f3e2b5; border-radius: 14px; }
.msg.hareru b { display: block; font-size: .72rem; color: #b07a1c; margin-bottom: .1rem; }
.compose { position: sticky; bottom: 0; background: #f1eefb; padding: .6rem 0 .8rem; display: flex; gap: .6rem; }
.compose textarea { min-height: 44px; max-height: 120px; resize: none; }
</style>
<a class="sub" href="matches.php">← マッチ一覧</a>
<div class="row" style="align-items:center;margin-top:.5rem">
    <?= app_avatar((string)$t['nickname'], $tid, 44) ?>
    <div style="flex:1;min-width:0"><div class="name"><?= h($t['nickname']) ?><?php if ($rel !== 'none'): ?><span class="pick"><?= h(pair_status_label($rel)) ?></span><?php endif; ?></div><div class="meta"><?= h($t['age_range']) ?>・<?= h($t['area']) ?></div></div>
    <button type="button" class="hr-open" id="hrOpen">
        <span class="hr-bust sm"><span class="inner">
            <img src="../assessment/img/backhair.webp" alt=""><img src="../assessment/img/base.webp" alt="">
            <img class="hr-mouth" src="../assessment/img/mouth.webp" alt=""><img class="hr-eyes" src="../assessment/img/eyes.webp" alt="">
        </span></span>
        はれるに相談
    </button>
</div>
<div style="display:flex;gap:1.2rem;margin-top:.5rem">
    <a class="sub" href="report.php?id=<?= (int)$tid ?>&ctx=chat">通報する</a>
    <form method="post" action="block.php" onsubmit="return confirm('この方をブロックします。おたがいに、一覧やメッセージに表示されなくなります。よろしいですか？')">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="to" value="<?= (int)$tid ?>">
        <input type="hidden" name="action" value="block">
        <button type="submit" class="sub" style="background:none;border:none;cursor:pointer;font-family:inherit;text-decoration:underline">ブロックする</button>
    </form>
</div>
<?php app_flash(); ?>
<?php $nudge = matching_chat_nudge_for($pdo, $mid, $tid);   // 新しい流れの会員にだけ。off なら null ?>
<?php if ($nudge): ?>
<div class="hint" style="background:#fff6ec"><b>はれる：</b><?= h($nudge['text']) ?><?php if ($nudge['kind'] === 'date'): ?> 下の「新しくデートを提案する」から、日程を出せます。<?php endif; ?></div>
<?php endif; ?>
<?php include __DIR__ . '/room_panels.php'; ?>
<div class="thread" id="thread">
<?php if (!$timeline): ?><p class="sub" id="empty">最初のメッセージを送ってみましょう。</p><?php endif; ?>
<?php foreach ($timeline as $e): if (isset($e['m'])): $m = $e['m']; ?>
    <div class="msg <?= (int)$m['from_id'] === $mid ? 'mine' : 'theirs' ?>"><?= h($m['body']) ?><small><?= h(substr((string)$m['created_at'], 11, 5)) ?></small></div>
<?php else: $p = $e['h']; ?>
    <div class="msg hareru"><b>はれる</b><?= h($p['body']) ?><small><?= h(substr((string)$p['created_at'], 11, 5)) ?></small></div>
<?php endif; endforeach; ?>
</div>
<form class="compose" id="form">
    <textarea id="body" rows="1" maxlength="1000" placeholder="メッセージを入力…" required></textarea>
    <button class="btn" type="submit" id="send">送信</button>
</form>
<script>
const thread = document.getElementById('thread');
const form   = document.getElementById('form');
const body   = document.getElementById('body');
const csrf   = <?= json_encode(app_csrf()) ?>;
const withId = <?= (int)$tid ?>;
let lastId   = <?= $last_id ?>;
let lastHid  = <?= $last_hid ?>;

const seen = new Set();

function add(m) {
    const key = (m.hareru ? 'h' : 'm') + m.id;
    if (seen.has(key)) return;
    seen.add(key);
    const e = document.getElementById('empty'); if (e) e.remove();
    const d = document.createElement('div');
    d.className = 'msg ' + (m.hareru ? 'hareru' : (m.mine ? 'mine' : 'theirs'));
    if (m.hareru) { const b = document.createElement('b'); b.textContent = 'はれる'; d.appendChild(b); }
    d.appendChild(document.createTextNode(m.body));
    const s = document.createElement('small'); s.textContent = m.created; d.appendChild(s);
    thread.appendChild(d);
    window.scrollTo(0, document.body.scrollHeight);
}

form.addEventListener('submit', async ev => {
    ev.preventDefault();
    const text = body.value.trim();
    if (!text) return;
    document.getElementById('send').disabled = true;
    try {
        const r = await fetch('api.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: new URLSearchParams({action: 'send', to: withId, body: text, csrf}).toString(),
        });
        const j = await r.json();
        if (!r.ok) throw new Error(j.error || r.status);
        body.value = '';
        add(j.message);
    } catch (e) {
        alert('送信できませんでした（' + e.message + '）');
    }
    document.getElementById('send').disabled = false;
    body.focus();
});

async function poll() {
    try {
        const r = await fetch('api.php?action=fetch&with=' + withId + '&after=' + lastId + '&hafter=' + lastHid);
        if (r.ok) {
            const j = await r.json();
            j.messages.forEach(m => { add(m); lastId = Math.max(lastId, m.id); });
            (j.hareru || []).forEach(m => { add(m); lastHid = Math.max(lastHid, m.id); });
        }
    } catch (e) {}
}
setInterval(poll, 4000);
window.scrollTo(0, document.body.scrollHeight);
</script>

<style>
.hr-open { display: inline-flex; align-items: center; gap: .4rem; background: #fff; color: #5a3a9a; border: 1px solid #d9d1f5; border-radius: 22px;
    padding: .25rem .8rem .25rem .3rem; font-size: .82rem; font-weight: bold; cursor: pointer; font-family: inherit; box-shadow: 0 2px 8px rgba(60,30,120,.12); }
.hr-bust { display: inline-block; width: 36px; height: 36px; border-radius: 50%; overflow: hidden; position: relative; flex-shrink: 0;
    background: linear-gradient(160deg,#c7d2fe,#e9d5ff); }
.hr-bust .inner { position: absolute; left: 0; top: 0; width: 226px; height: 300px; transform-origin: 0 0; transform: scale(.346) translate(-62px,-31px); }
.hr-bust .inner img { position: absolute; inset: 0; width: 100%; height: 100%; }
.hr-bust .hr-eyes, .hr-bust .hr-mouth { visibility: hidden; }
.hr-bust .hr-eyes.on, .hr-bust .hr-mouth.on { visibility: visible; }
.hr-panel { position: fixed; left: 0; right: 0; bottom: 0; z-index: 40; display: none; flex-direction: column; background: #fff;
    border-radius: 18px 18px 0 0; box-shadow: 0 -8px 30px rgba(30,10,70,.35); height: min(72vh, 580px); max-width: 520px; }
.hr-panel.open { display: flex; }
@media (min-width: 700px) { .hr-panel { right: 16px; left: auto; bottom: 16px; border-radius: 18px; width: 400px; height: 540px; } }
.hr-head { display: flex; align-items: center; gap: .6rem; padding: .7rem .9rem; border-bottom: 1px solid #eee; }
.hr-head b { flex: 1; font-size: .95rem; color: #3b2a7a; }
.hr-head button { background: none; border: none; font-size: 1.3rem; color: #888; cursor: pointer; padding: 0 .4rem; }
.hr-notice { font-size: .74rem; color: #8a6d3b; background: #fff8e6; padding: .45rem .9rem; line-height: 1.5; }
.hr-quick { display: flex; gap: .4rem; padding: .55rem .9rem 0; flex-wrap: wrap; }
.hr-quick button { background: #eee9fb; color: #5a4a9a; border: none; border-radius: 16px; padding: .4rem .8rem; font-size: .8rem; cursor: pointer; font-family: inherit; }
.hr-quick button:disabled { opacity: .5; }
.hr-list { flex: 1; overflow-y: auto; padding: .7rem .9rem; display: flex; flex-direction: column; gap: .55rem; }
.hr-msg { max-width: 86%; padding: .55rem .8rem; border-radius: 14px; font-size: .86rem; line-height: 1.65; white-space: pre-wrap; word-break: break-word; }
.hr-msg.ai { align-self: flex-start; background: #f1eefb; color: #333; border-radius: 0 14px 14px 14px; }
.hr-msg.me { align-self: flex-end; background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border-radius: 14px 0 14px 14px; }
.hr-input { display: flex; gap: .5rem; padding: .6rem .8rem .8rem; border-top: 1px solid #eee; }
.hr-input textarea { min-height: 42px; max-height: 100px; resize: none; font-size: .9rem; }
.hr-input button { background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border: none; border-radius: 10px; padding: 0 1rem; cursor: pointer; font-family: inherit; }
.hr-input button:disabled { opacity: .5; }
</style>

<div class="hr-panel" id="hrPanel" role="dialog" aria-label="はれるに相談">
    <div class="hr-head">
        <span class="hr-bust"><span class="inner">
            <img src="../assessment/img/backhair.webp" alt=""><img src="../assessment/img/base.webp" alt="">
            <img class="hr-mouth" src="../assessment/img/mouth.webp" alt=""><img class="hr-eyes" src="../assessment/img/eyes.webp" alt="">
        </span></span>
        <b>はれるに相談</b>
        <button type="button" id="hrClose" aria-label="閉じる">×</button>
    </div>
    <div class="hr-notice">相談すると、あなたとお相手のこれまでのやり取り（直近の一部）と、お相手のプロフィールを、AI（はれる）が読みます。</div>
    <div class="hr-quick">
<?php if ($rel === 'none'): ?>
        <button type="button" data-act="opener">最初の一言を考える</button>
        <button type="button" data-act="questions">会う前の質問を3つ</button>
        <button type="button" data-act="date">デートの行き先の案</button>
<?php else: ?>
        <button type="button" data-act="couple">ふたりの関係を相談</button>
        <button type="button" data-act="date">次のデートの案</button>
<?php endif; ?>
    </div>
    <div class="hr-list" id="hrList">
        <div class="hr-msg ai">返事に迷ったり、何を話せばいいか分からなかったりしたら、気軽に話しかけてね。上のボタンで、すぐに案も出せるよ。</div>
    </div>
    <form class="hr-input" id="hrForm">
        <textarea id="hrText" rows="1" maxlength="500" placeholder="はれるに話しかける…" required></textarea>
        <button type="submit" id="hrSend">送信</button>
    </form>
</div>

<script>
(function () {
    const panel = document.getElementById('hrPanel');
    const list = document.getElementById('hrList');
    const form = document.getElementById('hrForm');
    const text = document.getElementById('hrText');
    const send = document.getElementById('hrSend');
    const quick = panel.querySelectorAll('.hr-quick button');
    const eyes = document.querySelectorAll('.hr-eyes');
    const mouths = document.querySelectorAll('.hr-mouth');
    let flap = null;

    (function blink() {
        eyes.forEach(e => e.classList.add('on'));
        setTimeout(() => {
            eyes.forEach(e => e.classList.remove('on'));
            setTimeout(blink, 2500 + Math.random() * 3000);
        }, 130);
    })();

    function talk(ms) {
        if (flap) clearInterval(flap);
        flap = setInterval(() => mouths.forEach(m => m.classList.toggle('on')), 150);
        setTimeout(() => { clearInterval(flap); flap = null; mouths.forEach(m => m.classList.remove('on')); }, ms);
    }

    function add(role, t) {
        const d = document.createElement('div');
        d.className = 'hr-msg ' + role;
        d.textContent = t;
        list.appendChild(d);
        list.scrollTop = list.scrollHeight;
        return d;
    }

    document.getElementById('hrOpen').addEventListener('click', () => { panel.classList.add('open'); list.scrollTop = list.scrollHeight; });
    document.getElementById('hrClose').addEventListener('click', () => panel.classList.remove('open'));

    async function ask(params, label) {
        if (label) add('me', label);
        const wait = add('ai', '…');
        send.disabled = true; quick.forEach(b => b.disabled = true);
        try {
            const r = await fetch('coach.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({...params, with: withId, csrf}).toString(),
            });
            const j = await r.json();
            if (j.error) throw new Error(j.error);
            wait.textContent = j.reply;
            talk(Math.min(7000, 800 + j.reply.length * 80));
        } catch (e) {
            wait.textContent = e.message === 'limit'
                ? '今日はたくさん話したね。また明日、話そう。'
                : 'ごめん、うまく届かなかった。もう一度話しかけてみて。';
        }
        list.scrollTop = list.scrollHeight;
        send.disabled = false; quick.forEach(b => b.disabled = false);
    }

    quick.forEach(b => b.addEventListener('click', () =>
        ask({action: b.dataset.act}, b.textContent)));

    form.addEventListener('submit', ev => {
        ev.preventDefault();
        const msg = text.value.trim();
        if (!msg) return;
        text.value = '';
        ask({action: 'chat', message: msg}, msg);
    });
    text.addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); }
    });
})();
</script>
<?php app_foot();
