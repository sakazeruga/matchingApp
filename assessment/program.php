<?php
declare(strict_types=1);
require_once __DIR__ . '/flow_lib.php';
require_once __DIR__ . '/flow_ui.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('申請IDが必要です。'); }
flow_require_applicant($id);

$pdo = get_pdo();
$s = screening_get($pdo, $id);
if ($s['stage'] !== 'program') {
    header('Location: ' . flow_url($s['stage'], $id));
    exit;
}

$round  = (int)$s['round'];
$report = latest_report($pdo, $id);
$data   = $report['data'] ?? [];

function load_steps(PDO $pdo, int $id, int $round): array
{
    $st = $pdo->prepare('SELECT * FROM program_steps WHERE applicant_id = :id AND round = :r ORDER BY step_no');
    $st->execute([':id' => $id, ':r' => $round]);
    return $st->fetchAll();
}

$steps = load_steps($pdo, $id, $round);
if (!$steps) {
    $gen = generate_program($data, $s['gender']);
    $ins = $pdo->prepare('INSERT IGNORE INTO program_steps (applicant_id, round, step_no, title, task) VALUES (:id, :r, :n, :t, :k)');
    foreach ($gen as $i => $g) {
        $ins->execute([':id' => $id, ':r' => $round, ':n' => $i + 1, ':t' => $g['title'], ':k' => $g['task']]);
    }
    $steps = load_steps($pdo, $id, $round);
}

$all_passed = $steps && count(array_filter($steps, fn($x) => (int)$x['passed'] === 1)) === count($steps);

if (empty($_SESSION['consult_csrf'])) $_SESSION['consult_csrf'] = bin2hex(random_bytes(24));
$consult_key = "consult_{$id}_r{$round}";

// はれるに相談（壁打ち）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'consult') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($_SESSION['consult_csrf'], (string)($_POST['ctoken'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['error' => 'csrf']);
        exit;
    }
    $msg = trim((string)($_POST['message'] ?? ''));
    if ($msg === '' || mb_strlen($msg) > 500) { echo json_encode(['error' => 'invalid']); exit; }

    $hist = $_SESSION[$consult_key] ?? [];
    $user_count = count(array_filter($hist, fn($e) => $e['role'] === 'user'));
    if ($user_count >= 30) { echo json_encode(['error' => 'limit']); exit; }

    $cur = null;
    foreach ($steps as $x) { if ((int)$x['passed'] === 0) { $cur = $x; break; } }
    $draft    = mb_substr(trim((string)($_POST['draft'] ?? '')), 0, 1500);
    $concerns = implode('／', $data['concerns'] ?? []);
    $task_txt = $cur ? "課題{$cur['step_no']}「{$cur['title']}」\n{$cur['task']}" : '（すべての課題を終えている）';
    $nick     = $s['nickname'];

    $system = <<<SYS
あなたは「雨雲はれる」という名のAIカウンセラーです（読み：あまぐも はれる。名前を変形しない。自分のことは「わたし」と呼ぶ）。
いま、{$nick}さんが育成工程の課題に取り組んでいるのを、横で寄り添いながら壁打ち相手になっています。

【役割】
- 課題の代わりに答えを書かない。模範解答や、そのまま写せる文章は出さない
- 課題の意図を、やさしい言葉で噛み砕いて説明する
- 迷っているときは、答えやすい小さな質問を1つだけ返して、本人の言葉を引き出す
- 下書きがあるときは、良いところを1つ認めてから、足りない点を1つだけ伝える
- 「ゆっくりで大丈夫」という姿勢。診断の結果を責めたり、蒸し返したりしない
- 1回の返答は150字以内。友だちのような標準語、敬語なし、絵文字なし

【いまの状況】
診断で見つかった、見ておきたい点: {$concerns}
取り組み中の課題:
{$task_txt}
本人の下書き: {$draft}
SYS;

    $contents = array_slice($hist, -12);
    $contents[] = ['role' => 'user', 'parts' => [['text' => $msg]]];
    $reply = llm_text($system, $contents, 500);
    if ($reply === null) { echo json_encode(['error' => 'api_error']); exit; }

    $hist[] = ['role' => 'user', 'parts' => [['text' => $msg]]];
    $hist[] = ['role' => 'model', 'parts' => [['text' => $reply]]];
    $_SESSION[$consult_key] = $hist;
    echo json_encode(['reply' => $reply]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'submit') {
        $no     = (int)($_POST['step_no'] ?? 0);
        $answer = trim((string)($_POST['answer'] ?? ''));
        $target = null;
        foreach ($steps as $x) { if ((int)$x['passed'] === 0) { $target = $x; break; } }   // 先頭の未合格の課題だけ受け付ける

        if (!$target || (int)$target['step_no'] !== $no) {
            ui_set_flash(false, 'この課題は、いまは回答できません。');
        } elseif (mb_strlen($answer) < 20) {
            ui_set_flash(false, '回答が短すぎます。20文字以上で、思いつくままに書いてみてください。');
        } elseif (mb_strlen($answer) > 1500) {
            ui_set_flash(false, '回答が長すぎます。1500文字以内にしてください。');
        } else {
            $ev = evaluate_step($target, $answer, $data);
            if ($ev === null) {
                ui_set_flash(false, '採点に失敗しました。少し待って、もう一度送信してください。');
            } else {
                $attempts = (int)$target['attempts'] + 1;
                $passed   = $ev['passed'];
                $feedback = $ev['feedback'];
                if (!$passed && $attempts >= 3) {
                    $passed   = true;
                    $feedback .= "\n\n（3回向き合ってくれたから、ここは合格にして次へ進もう。気になる点は、あとで一緒に振り返ろうね）";
                }
                $pdo->prepare('UPDATE program_steps SET answer = :a, feedback = :f, passed = :p, attempts = :n WHERE id = :id')
                    ->execute([':a' => $answer, ':f' => $feedback, ':p' => $passed ? 1 : 0, ':n' => $attempts, ':id' => $target['id']]);
                ui_set_flash($passed, $passed ? '合格です。次の課題に進みましょう。' : 'もう一歩です。フィードバックを読んで、書き直してみてください。');
            }
        }
    } elseif ($action === 'retest' && $all_passed) {
        screening_update($pdo, $id, ['stage' => 'dialog', 'round' => $round + 1]);
        header('Location: ai_chat.php?id=' . $id);
        exit;
    }
    header('Location: program.php?id=' . $id);
    exit;
}

$token = csrf_token();
$done  = count(array_filter($steps, fn($x) => (int)$x['passed'] === 1));
ui_head('コンサルプログラム', '.step{border:1px solid #e3def7;border-radius:12px;padding:1rem;margin-bottom:.9rem}.step.locked{opacity:.5}.step.cur{border-color:#764ba2;box-shadow:0 0 0 3px rgba(118,75,162,.12)}.step h3{font-size:.95rem;color:#3b2a7a;margin-bottom:.4rem}.fb{background:#f5f3ff;border-radius:8px;padding:.7rem .9rem;font-size:.85rem;line-height:1.7;color:#444;margin-top:.6rem;white-space:pre-wrap}.ans{font-size:.85rem;color:#666;white-space:pre-wrap;margin-top:.4rem}.bar{height:8px;background:#e8e4f7;border-radius:6px;overflow:hidden;margin:.4rem 0 1rem}.bar i{display:block;height:100%;background:linear-gradient(90deg,#667eea,#764ba2)}');
?>
<div class="card">
    <span class="badge" style="background:#764ba2">有料会員・コンサルプログラム</span>
    <h1>はれるのコンサルプログラム</h1>
    <p>課題に取り組んで、あなたの言葉で書いてみてください。はれるがフィードバックを返します。すべて終えたら、再診断（はれるとの対話）に進みます。</p>
    <div class="note">はれる：全部ひとりで書こうとしなくて大丈夫だよ。迷ったら、左下の「はれるに相談」から、いつでも話しかけてね。書きかけでも、そのまま見せてくれて大丈夫。</div>
    <div class="bar"><i style="width:<?= (int)round($done / max(1, count($steps)) * 100) ?>%"></i></div>
    <p style="font-size:.82rem;color:#888">進み具合：<?= $done ?> / <?= count($steps) ?> 課題（<?= $round ?>回目のプログラム）</p>
<?php ui_flash(); ?>
<?php if (!empty($data['concerns'])): ?>
    <div class="note"><strong>診断で見つかった、見ておきたい点</strong><br><?= h(implode('／', $data['concerns'])) ?></div>
<?php endif; ?>
<?php
$cur_shown = false;
foreach ($steps as $x):
    $passed = (int)$x['passed'] === 1;
    $is_cur = !$passed && !$cur_shown;
    if ($is_cur) $cur_shown = true;
    $cls = $passed ? 'step' : ($is_cur ? 'step cur' : 'step locked');
?>
    <div class="<?= $cls ?>">
        <h3>課題<?= (int)$x['step_no'] ?>：<?= h($x['title']) ?><?= $passed ? '　✔ 合格' : '' ?></h3>
        <p><?= nl2br(h($x['task'])) ?></p>
<?php if ($passed): ?>
        <div class="ans"><?= h($x['answer']) ?></div>
        <div class="fb"><?= h($x['feedback']) ?></div>
<?php elseif ($is_cur): ?>
<?php if (!empty($x['feedback'])): ?>
        <div class="fb"><strong>前回の回答へのフィードバック</strong><br><?= h($x['feedback']) ?></div>
<?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="submit">
            <input type="hidden" name="step_no" value="<?= (int)$x['step_no'] ?>">
            <label class="lbl">あなたの回答（20〜1500文字）</label>
            <p style="font-size:.8rem;color:#777;margin:.1rem 0 .5rem">合格の目安：上手に書く必要はありません。あなたの言葉で、気持ちや場面に少し触れていればOKです。うまく書けなくても、3回向き合えば次へ進めます。</p>
            <textarea name="answer" maxlength="1500" required placeholder="自分の言葉で、具体的に書いてみてください"><?= h((string)$x['answer']) ?></textarea>
            <button class="btn" type="submit" style="margin-top:.8rem">送信して、はれるに見てもらう</button>
        </form>
<?php else: ?>
        <p style="font-size:.82rem;color:#888">前の課題に合格すると開きます。</p>
<?php endif; ?>
    </div>
<?php endforeach; ?>

<?php if ($all_passed): ?>
    <div class="note"><strong>すべての課題を終えました。</strong><br>次は、はれるとの再診断です。課題で書いたことを手がかりに、いまのあなたの話を聞かせてください。</div>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
        <input type="hidden" name="action" value="retest">
        <button class="btn" type="submit">再診断を始める</button>
    </form>
<?php endif; ?>
<?php if (member_demo($id)): ?>
    <a class="btn-sub" href="flow.php?id=<?= (int)$id ?>&reset=1" onclick="return confirm('デモの進行状況をすべてリセットします。よろしいですか？')">［デモ］最初からやり直す</a>
<?php endif; ?>
</div>
<?php $consult_hist = $_SESSION[$consult_key] ?? []; ?>
<style>
.wrap { padding-bottom: 150px; }
.hr-launch { position: fixed; left: 12px; bottom: 12px; z-index: 30; display: flex; align-items: flex-end; gap: .5rem; }
.hr-bust { width: 104px; height: 104px; border-radius: 50%; overflow: hidden; position: relative; flex-shrink: 0;
    background: linear-gradient(160deg,#c7d2fe,#e9d5ff); border: 3px solid #fff; box-shadow: 0 4px 16px rgba(30,10,70,.35); }
.hr-bust.sm { width: 44px; height: 44px; border-width: 2px; box-shadow: none; --k: .423; }
.hr-bust .inner { position: absolute; left: 0; top: 0; width: 226px; height: 300px; transform-origin: 0 0;
    transform: scale(var(--k,1)) translate(-62px,-31px); }
.hr-bust .inner img { position: absolute; inset: 0; width: 100%; height: 100%; }
.hr-bust .hr-eyes, .hr-bust .hr-mouth { visibility: hidden; }
.hr-bust .hr-eyes.on, .hr-bust .hr-mouth.on { visibility: visible; }
.hr-open { background: #fff; color: #5a3a9a; border: none; border-radius: 20px; padding: .6rem 1rem; font-size: .88rem; margin-bottom: 14px;
    box-shadow: 0 3px 12px rgba(30,10,70,.3); cursor: pointer; font-family: inherit; font-weight: bold; }
.hr-panel { position: fixed; left: 0; right: 0; bottom: 0; z-index: 40; display: none; flex-direction: column; background: #fff;
    border-radius: 18px 18px 0 0; box-shadow: 0 -8px 30px rgba(30,10,70,.35); height: min(68vh, 560px); max-width: 520px; }
.hr-panel.open { display: flex; }
@media (min-width: 700px) { .hr-panel { left: 16px; right: auto; bottom: 16px; border-radius: 18px; width: 400px; height: 520px; } }
.hr-head { display: flex; align-items: center; gap: .7rem; padding: .7rem .9rem; border-bottom: 1px solid #eee; }
.hr-head b { flex: 1; font-size: .95rem; color: #3b2a7a; }
.hr-head button { background: none; border: none; font-size: 1.3rem; color: #888; cursor: pointer; padding: 0 .4rem; }
.hr-list { flex: 1; overflow-y: auto; padding: .8rem .9rem; display: flex; flex-direction: column; gap: .55rem; }
.hr-msg { max-width: 82%; padding: .55rem .8rem; border-radius: 14px; font-size: .88rem; line-height: 1.65; white-space: pre-wrap; word-break: break-word; }
.hr-msg.ai { align-self: flex-start; background: #f1eefb; color: #333; border-radius: 0 14px 14px 14px; }
.hr-msg.me { align-self: flex-end; background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border-radius: 14px 0 14px 14px; }
.hr-input { display: flex; gap: .5rem; padding: .6rem .8rem .8rem; border-top: 1px solid #eee; }
.hr-input textarea { min-height: 42px; max-height: 110px; resize: none; font-size: .9rem; }
.hr-input button { background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; border: none; border-radius: 10px; padding: 0 1rem; cursor: pointer; font-family: inherit; }
.hr-input button:disabled { opacity: .5; }
</style>

<?php
$bust = function (string $cls = '') {
    echo '<div class="hr-bust ' . $cls . '"><div class="inner">'
       . '<img src="img/backhair.webp" alt=""><img src="img/base.webp" alt="">'
       . '<img class="hr-mouth" src="img/mouth.webp" alt=""><img class="hr-eyes" src="img/eyes.webp" alt="">'
       . '</div></div>';
};
?>
<div class="hr-launch" id="hrLaunch">
    <?php $bust(); ?>
    <button type="button" class="hr-open" id="hrOpen">はれるに相談</button>
</div>

<div class="hr-panel" id="hrPanel" role="dialog" aria-label="はれるに相談">
    <div class="hr-head">
        <?php $bust('sm'); ?>
        <b>はれるに相談</b>
        <button type="button" id="hrClose" aria-label="閉じる">×</button>
    </div>
    <div class="hr-list" id="hrList">
<?php if (!$consult_hist): ?>
        <div class="hr-msg ai">どこで迷ってる？ 課題の意味でも、書きかけの下書きでも、そのまま話してみて。答えを書くのは手伝えないけど、一緒に考えるよ。</div>
<?php endif; ?>
<?php foreach ($consult_hist as $e): ?>
        <div class="hr-msg <?= $e['role'] === 'model' ? 'ai' : 'me' ?>"><?= h((string)($e['parts'][0]['text'] ?? '')) ?></div>
<?php endforeach; ?>
    </div>
    <form class="hr-input" id="hrForm">
        <textarea id="hrText" rows="1" maxlength="500" placeholder="はれるに話しかける…" required></textarea>
        <button type="submit" id="hrSend">送信</button>
    </form>
</div>

<script>
(function () {
    const panel = document.getElementById('hrPanel');
    const launch = document.getElementById('hrLaunch');
    const list = document.getElementById('hrList');
    const form = document.getElementById('hrForm');
    const text = document.getElementById('hrText');
    const send = document.getElementById('hrSend');
    const ctoken = <?= json_encode($_SESSION['consult_csrf']) ?>;
    const eyes = document.querySelectorAll('.hr-eyes');
    const mouths = document.querySelectorAll('.hr-mouth');
    let talking = false, flap = null;

    (function blink() {
        eyes.forEach(e => e.classList.add('on'));
        setTimeout(() => {
            eyes.forEach(e => e.classList.remove('on'));
            setTimeout(blink, 2500 + Math.random() * 3000);
        }, 130);
    })();

    function talk(ms) {
        if (flap) clearInterval(flap);
        talking = true;
        flap = setInterval(() => mouths.forEach(m => m.classList.toggle('on')), 150);
        setTimeout(() => {
            clearInterval(flap); flap = null; talking = false;
            mouths.forEach(m => m.classList.remove('on'));
        }, ms);
    }

    function add(role, t) {
        const d = document.createElement('div');
        d.className = 'hr-msg ' + role;
        d.textContent = t;
        list.appendChild(d);
        list.scrollTop = list.scrollHeight;
        return d;
    }

    function setOpen(v) {
        panel.classList.toggle('open', v);
        launch.style.display = v ? 'none' : 'flex';
        if (v) { list.scrollTop = list.scrollHeight; text.focus(); }
    }
    document.getElementById('hrOpen').addEventListener('click', () => setOpen(true));
    launch.querySelector('.hr-bust').addEventListener('click', () => setOpen(true));
    document.getElementById('hrClose').addEventListener('click', () => setOpen(false));

    form.addEventListener('submit', async ev => {
        ev.preventDefault();
        const msg = text.value.trim();
        if (!msg) return;
        const draftEl = document.querySelector('textarea[name="answer"]');
        add('me', msg);
        text.value = '';
        send.disabled = true;
        const wait = add('ai', '…');
        try {
            const r = await fetch(location.href, {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({action: 'consult', message: msg, draft: draftEl ? draftEl.value : '', ctoken}).toString(),
            });
            const j = await r.json();
            if (j.error) throw new Error(j.error);
            wait.textContent = j.reply;
            talk(Math.min(6000, 800 + j.reply.length * 90));
        } catch (e) {
            wait.textContent = e.message === 'limit'
                ? '今日はたくさん話したね。いったん、自分の言葉で書いてみよう。'
                : 'ごめん、うまく届かなかった。もう一度話しかけてみて。';
        }
        list.scrollTop = list.scrollHeight;
        send.disabled = false;
        text.focus();
    });
    text.addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); }
    });
})();
</script>
<?php ui_foot();
