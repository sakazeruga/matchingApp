<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>入会審査フォーム | 雨雲はれる</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Hiragino Kaku Gothic ProN', 'Meiryo', sans-serif;
            background: #f0f4f8;
            color: #333;
            padding: 2rem 1rem;
        }
        .container {
            max-width: 640px;
            margin: 0 auto;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 2px 12px rgba(0,0,0,.08);
            padding: 2rem;
        }
        h1 {
            font-size: 1.4rem;
            color: #4a90d9;
            margin-bottom: .4rem;
        }
        .subtitle {
            font-size: .85rem;
            color: #888;
            margin-bottom: 2rem;
        }
        .intro {
            font-size: .88rem;
            color: #555;
            line-height: 1.7;
            background: #f5f9ff;
            border-radius: 8px;
            padding: .9rem 1rem;
            margin-bottom: 2rem;
        }
        .section-note {
            font-size: .85rem;
            color: #555;
            line-height: 1.7;
            border-top: 1px solid #e3e8ef;
            padding-top: 1.4rem;
            margin: 2rem 0 1.4rem;
        }
        .section-note .section-title { font-weight: bold; color: #333; margin-bottom: .3rem; }
        .note.before-submit { margin: 0 0 1rem; line-height: 1.6; }
        .field { margin-bottom: 1.6rem; }
        label.field-label {
            display: block;
            font-weight: bold;
            margin-bottom: .5rem;
            font-size: .95rem;
        }
        .q-num {
            display: inline-block;
            background: #4a90d9;
            color: #fff;
            border-radius: 4px;
            padding: 1px 7px;
            font-size: .8rem;
            margin-right: .4rem;
        }
        input[type="text"], input[type="email"] {
            width: 100%;
            padding: .6rem .8rem;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: 1rem;
        }
        .radio-group { display: flex; flex-direction: column; gap: .5rem; }
        .radio-group label {
            display: flex;
            align-items: center;
            gap: .5rem;
            padding: .5rem .8rem;
            border: 1px solid #ddd;
            border-radius: 6px;
            cursor: pointer;
            transition: background .15s;
        }
        .radio-group label:hover { background: #f5f9ff; }
        .radio-group input[type="radio"]:checked + span,
        .radio-group input[type="checkbox"]:checked + span {
            font-weight: bold;
            color: #4a90d9;
        }
        textarea {
            width: 100%;
            padding: .6rem .8rem;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: .95rem;
            resize: vertical;
            min-height: 100px;
        }
        .required { color: #e05; margin-left: .2rem; }
        button[type="submit"] {
            display: block;
            width: 100%;
            padding: .9rem;
            background: #4a90d9;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 1.05rem;
            cursor: pointer;
            transition: background .15s;
        }
        button[type="submit"]:hover { background: #357abd; }
        .note {
            font-size: .78rem;
            color: #999;
            margin-top: 1.2rem;
            text-align: center;
        }
    </style>
</head>
<body>
<div class="container">
    <h1>雨雲はれる — 入会審査（仮登録）</h1>
    <div class="intro">
        <p>安心して出会える場にするために、申し込む方全員に同じ質問をしています。</p>
        <p>正解はありません。いまの自分にいちばん近いものを選んでください。所要時間は5分ほどです。</p>
        <p>回答は審査のためだけに使い、ほかの会員には公開しません。</p>
    </div>

    <form method="post" action="submit.php">
        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">

        <!-- 性別 -->
        <div class="field">
            <label class="field-label">性別<span class="required">*</span></label>
            <div class="radio-group">
                <label><input type="radio" name="gender" value="male" required><span>男性</span></label>
                <label><input type="radio" name="gender" value="female" required><span>女性</span></label>
            </div>
        </div>

        <!-- ニックネーム -->
        <div class="field">
            <label class="field-label" for="nickname">
                ニックネーム<span class="required">*</span>
            </label>
            <input type="text" id="nickname" name="nickname"
                   maxlength="50" required placeholder="例：たろう">
        </div>

        <!-- メールアドレス -->
        <div class="field">
            <label class="field-label" for="email">
                メールアドレス<span class="required">*</span>
            </label>
            <input type="email" id="email" name="email"
                   maxlength="255" required placeholder="例：taro@example.com">
            <p style="font-size:.78rem;color:#999;margin-top:.3rem">
                審査結果をこちらへお送りします。
            </p>
        </div>

        <!-- 設問ループ -->
        <?php $qn = 0; foreach (questions_in_order() as $qid => $q): $qn++; ?>
        <?php if ($qid === QUESTION_SENSITIVE_FROM): ?>
        <div class="section-note">
            <p class="section-title">ここからは、恋人や周りの人との関係の持ち方についての質問です</p>
            <p>誰もが安心して過ごせる場にするための、大切な質問です。過去のつらい経験に触れる質問もあります。あてはまるものを、そのまま選んでください。</p>
        </div>
        <?php endif; ?>
        <div class="field">
            <label class="field-label">
                <span class="q-num">Q<?= $qn ?></span>
                <?= h($q['text']) ?><span class="required">*</span>
            </label>

            <?php if ($q['type'] === 'choice' && !empty($q['multi'])): ?>
                <p style="font-size:.78rem;color:#999;margin:-.2rem 0 .5rem">当てはまるものを、<?= (int)$q['multi'] ?>つまで選べます。</p>
                <div class="radio-group multi-group" data-max="<?= (int)$q['multi'] ?>" data-exclusive="<?= h(json_encode($q['exclusive'] ?? [], JSON_UNESCAPED_UNICODE)) ?>">
                    <?php foreach ($q['options'] as $option): ?>
                    <label>
                        <input type="checkbox"
                               name="q<?= $qid ?>[]"
                               value="<?= h($option) ?>">
                        <span><?= h($option) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($q['type'] === 'choice'): ?>
                <div class="radio-group">
                    <?php foreach ($q['options'] as $option): ?>
                    <label>
                        <input type="radio"
                               name="q<?= $qid ?>"
                               value="<?= h($option) ?>"
                               required>
                        <span><?= h($option) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>

            <?php else: ?>
                <textarea name="q<?= $qid ?>"
                          rows="4"
                          maxlength="1000"
                          required
                          placeholder="自由にお書きください（1000文字以内）"></textarea>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <p class="note before-submit">事実と異なる回答が分かった場合は、登録をお断りしたり、取り消したりすることがあります。<br>送信したあとは内容を変えられないので、送る前に一度見直してください。</p>
        <button type="submit">審査を申し込む</button>
    </form>
</div>
<script>
document.querySelectorAll('.multi-group').forEach(function (g) {
    var max = parseInt(g.dataset.max, 10);
    var excl = JSON.parse(g.dataset.exclusive || '[]');
    var boxes = Array.prototype.slice.call(g.querySelectorAll('input[type="checkbox"]'));
    boxes.forEach(function (b) {
        b.addEventListener('change', function () {
            if (b.checked) {
                var isExcl = excl.indexOf(b.value) !== -1;
                boxes.forEach(function (o) {
                    if (o === b) return;
                    if (isExcl || excl.indexOf(o.value) !== -1) o.checked = false;
                });
                var on = boxes.filter(function (o) { return o.checked; });
                if (on.length > max) b.checked = false;
            }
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
</body>
</html>
