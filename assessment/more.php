<?php
declare(strict_types=1);
// 仮登録のあとで聞く、関係の持ち方の質問（DV・支配の兆候）。
// 最初のフォームでは軽い質問だけにして、メールアドレスを受け取ってからここで聞く。
require_once __DIR__ . '/flow_lib.php';
require_once __DIR__ . '/flow_ui.php';
require_once dirname(__DIR__) . '/screening_ai.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('申請IDが必要です。'); }
flow_require_applicant($id);

$pdo = get_pdo();
if (!flow_needs_more($pdo, $id)) {
    header('Location: flow.php?id=' . $id);
    exit;
}

$later = questions_later();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $answers = collect_answers($later, $_POST);
    if (is_string($answers)) {
        ui_set_flash(false, $answers);
        header('Location: more.php?id=' . $id);
        exit;
    }

    $reject = banned_reason($later, $answers);
    if ($reject === null) {
        $texts = [];
        foreach ($later as $qid => $q) {
            if ($q['type'] === 'text') $texts[] = 'Q' . $qid . '「' . $q['text'] . '」' . "\n" . $answers[$qid];
        }
        if ($texts) {
            $r = call_screening(implode("\n\n", $texts));
            // API エラー時は通して、あとの AI 対話と人の審査に任せる
            if ($r !== null && $r['flagged'] === true) {
                $reject = 'AI審査：' . mb_strimwidth($r['reason'] ?? '', 0, 80, '…');
            }
        }
    }

    try {
        $pdo->beginTransaction();
        $ins = $pdo->prepare('INSERT INTO responses (applicant_id, question_id, answer) VALUES (:aid, :qid, :ans)');
        foreach ($answers as $qid => $ans) {
            $ins->execute([':aid' => $id, ':qid' => $qid, ':ans' => $ans]);
        }
        if ($reject !== null) {
            $pdo->prepare("UPDATE results SET status = 'rejected', reject_reason = :r WHERE applicant_id = :id")
                ->execute([':r' => $reject, ':id' => $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('more.php: ' . $e->getMessage());
        http_response_code(500);
        exit('サーバーエラーが発生しました。しばらくしてから再度お試しください。');
    }

    if ($reject !== null) {
        unset($_SESSION['applicant_id']);
        header('Location: ../rejected.php');
        exit;
    }
    header('Location: flow.php?id=' . $id);
    exit;
}

$css = <<<CSS
.field { margin-bottom: 1.5rem; }
label.field-label { display: block; font-weight: bold; margin-bottom: .5rem; font-size: .93rem; line-height: 1.6; }
.q-num { display: inline-block; background: #764ba2; color: #fff; border-radius: 4px; padding: 1px 7px; font-size: .78rem; margin-right: .4rem; }
.required { color: #e05; margin-left: .2rem; }
.radio-group { display: flex; flex-direction: column; gap: .45rem; }
.radio-group label { display: flex; align-items: center; gap: .5rem; padding: .5rem .8rem; border: 1px solid #ddd; border-radius: 8px; cursor: pointer; font-size: .9rem; line-height: 1.5; }
.radio-group input:checked + span { font-weight: bold; color: #5a3fa0; }
CSS;
ui_head('仮登録を受け付けました', $css);
?>
<div class="card">
    <h1>仮登録を受け付けました</h1>
    <p>ありがとうございます。審査に進む前に、あと<?= count($later) ?>問だけ答えてください。</p>
    <div class="note">ここからは、恋人や周りの人との関係の持ち方についての質問です。誰もが安心して過ごせる場にするために、申し込む方全員に伺っています。いまの自分にいちばん近いものを選んでください。</div>
    <?php ui_flash(); ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <?php render_questions($later); ?>
        <button class="btn" type="submit">回答して審査に進む</button>
    </form>
</div>
<script>
document.querySelectorAll('.multi-group').forEach(function (g) {
    var max = parseInt(g.dataset.max, 10);
    var excl = JSON.parse(g.dataset.exclusive || '[]');
    var boxes = Array.prototype.slice.call(g.querySelectorAll('input[type="checkbox"]'));
    boxes.forEach(function (b) {
        b.addEventListener('change', function () {
            if (!b.checked) return;
            var isExcl = excl.indexOf(b.value) !== -1;
            boxes.forEach(function (o) {
                if (o !== b && (isExcl || excl.indexOf(o.value) !== -1)) o.checked = false;
            });
            if (boxes.filter(function (o) { return o.checked; }).length > max) b.checked = false;
        });
    });
    g.closest('form').addEventListener('submit', function (ev) {
        if (!boxes.some(function (o) { return o.checked; })) {
            ev.preventDefault();
            alert('設問の回答を、1つ以上選んでください。');
            g.scrollIntoView({block: 'center'});
        }
    });
});
</script>
<?php ui_foot(); ?>
