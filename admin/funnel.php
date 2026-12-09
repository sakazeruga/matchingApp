<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

// 段階ごとの人数（仮登録 → 一次審査 → 診断・AI対話 → 本登録 → いいね → マッチ → メッセージ）
$pdo = get_pdo();

$periods = ['all' => '全期間', '30' => '直近30日', '7' => '直近7日'];
$period  = (string)($_GET['period'] ?? 'all');
if (!isset($periods[$period])) {
    $period = 'all';
}
$where  = $period === 'all' ? '' : ' AND a.submitted_at >= (NOW() - INTERVAL ' . (int)$period . ' DAY)';
$gender = (string)($_GET['gender'] ?? '');
if (!in_array($gender, ['', 'male', 'female'], true)) {
    $gender = '';
}
$params = [];
if ($gender !== '') {
    $where .= ' AND a.gender = :g';
    $params[':g'] = $gender;
}

/** 1つの数を数える。テーブルが無い環境（移行前）では null を返す */
function funnel_count(PDO $pdo, string $sql, array $params): ?int
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }
}

$base = "FROM applicants a WHERE 1=1{$where}";

$stages = [];
$stages[] = ['仮登録', funnel_count($pdo, "SELECT COUNT(*) {$base}", $params), 'フォームを送った人'];
$later_q = implode(',', array_map('intval', QUESTIONS_LATER));
$stages[] = ['残りの質問に答えた', funnel_count($pdo, "SELECT COUNT(*) FROM applicants a WHERE (SELECT COUNT(DISTINCT rs.question_id) FROM responses rs WHERE rs.applicant_id = a.id AND rs.question_id IN ({$later_q})) = " . count(QUESTIONS_LATER) . "{$where}", $params), '仮登録のあとのページ（関係の持ち方の質問）まで答えた人'];
$stages[] = ['一次審査を通過', funnel_count($pdo, "SELECT COUNT(*) FROM applicants a JOIN results r ON r.applicant_id = a.id WHERE r.status = 'approved'{$where}", $params), '管理画面で承認した人'];
$stages[] = ['診断を終えた', funnel_count($pdo, "SELECT COUNT(*) FROM applicants a JOIN screening s ON s.applicant_id = a.id WHERE s.stage <> 'assessment'{$where}", $params), '女性は診断なしでAI対話から始まるため、ここに含まれる'];
$stages[] = ['AI対話を終えた', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN ai_reports r ON r.applicant_id = a.id WHERE 1=1{$where}", $params), 'A・B・Cの判定が出た人'];
$stages[] = ['審査に合格', funnel_count($pdo, "SELECT COUNT(*) FROM applicants a JOIN screening s ON s.applicant_id = a.id WHERE s.stage IN ('passed','registered'){$where}", $params), '本登録に進める人'];
$stages[] = ['本登録', funnel_count($pdo, "SELECT COUNT(*) FROM applicants a JOIN members m ON m.applicant_id = a.id WHERE 1=1{$where}", $params), '会員アプリを使える人'];
$stages[] = ['いいねを送った', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN likes l ON l.from_id = a.id WHERE 1=1{$where}", $params), '1回でも送った会員'];
$stages[] = ['最初のメッセージを受け取った', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN approaches ap ON ap.to_id = a.id WHERE 1=1{$where}", $params), '返信するか決める側'];
$stages[] = ['マッチした', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN likes l1 ON l1.from_id = a.id JOIN likes l2 ON l2.from_id = l1.to_id AND l2.to_id = l1.from_id WHERE 1=1{$where}", $params), 'お互いにいいねした相手がいる会員'];
$stages[] = ['メッセージを送った', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN messages msg ON msg.from_id = a.id WHERE 1=1{$where}", $params), '1通でも送った会員'];
$stages[] = ['デートの約束が決まった', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN dates d ON (d.a_id = a.id OR d.b_id = a.id) AND d.status = 'agreed' WHERE 1=1{$where}", $params), '約束が1つでも決まった会員'];
$stages[] = ['交際中・成婚', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN pairs p ON (p.a_id = a.id OR p.b_id = a.id) AND p.status IN ('dating','married') WHERE 1=1{$where}", $params), 'ふたりとも確かめた交際・成婚'];
$stages[] = ['成婚', funnel_count($pdo, "SELECT COUNT(DISTINCT a.id) FROM applicants a JOIN pairs p ON (p.a_id = a.id OR p.b_id = a.id) AND p.status = 'married' WHERE 1=1{$where}", $params), ''];

// 審査の途中で止まっている人の内訳
$stage_labels = [
    'assessment' => '診断の途中', 'dialog' => 'AI対話の前', 'program' => '育成プログラム中',
    'gray' => '判定保留（B）', 'out' => '不合格（C）', 'passed' => '合格・本登録前', 'registered' => '本登録済み',
];
$breakdown = [];
try {
    $st = $pdo->prepare("SELECT s.stage, COUNT(*) AS c FROM applicants a JOIN screening s ON s.applicant_id = a.id WHERE 1=1{$where} GROUP BY s.stage");
    $st->execute($params);
    foreach ($st->fetchAll() as $row) {
        $breakdown[$row['stage']] = (int)$row['c'];
    }
} catch (PDOException $e) {
    $breakdown = null;
}

$top = $stages[0][1] ?: 0;
function funnel_qs(array $over): string
{
    $q = array_merge(['period' => $_GET['period'] ?? 'all', 'gender' => $_GET['gender'] ?? ''], $over);
    return 'funnel.php?' . http_build_query(array_filter($q, fn($v) => $v !== ''));
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>段階ごとの人数 | 管理画面</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
        .topbar { background: #2c3e50; color: #fff; padding: .8rem 1.5rem; display: flex; align-items: center; justify-content: space-between; }
        .topbar h1 { font-size: 1rem; }
        .topbar a { color: #aab; font-size: .85rem; text-decoration: none; margin-left: 1.2rem; }
        .topbar a:hover { color: #fff; }
        .container { max-width: 960px; margin: 1.5rem auto; padding: 0 1rem; }
        .tabs { display: flex; gap: .5rem; margin-bottom: .8rem; flex-wrap: wrap; }
        .tab { padding: .4rem 1rem; border-radius: 20px; font-size: .85rem; text-decoration: none; background: #fff; color: #555; border: 1px solid #ddd; }
        .tab.active { background: #2c3e50; color: #fff; border-color: #2c3e50; }
        .card { background: #fff; border-radius: 8px; box-shadow: 0 1px 6px rgba(0,0,0,.07); padding: 1.2rem 1.4rem; margin-bottom: 1.2rem; }
        h2 { font-size: 1rem; margin-bottom: .8rem; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: .55rem .6rem; font-size: .9rem; border-bottom: 1px solid #eee; text-align: left; vertical-align: middle; }
        th { font-size: .8rem; color: #777; font-weight: normal; }
        td.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .bar { height: 10px; background: #2c3e50; border-radius: 5px; min-width: 2px; }
        .note { color: #888; font-size: .78rem; }
        .na { color: #bbb; }
    </style>
</head>
<body>
<div class="topbar">
    <h1>雨雲はれる 管理画面</h1>
    <div><a href="index.php">申請一覧</a><a href="rejections.php">落選理由</a><a href="reports.php">通報</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">
    <div class="tabs">
        <?php foreach ($periods as $k => $label): ?>
        <a class="tab <?= $period === (string)$k ? 'active' : '' ?>" href="<?= h(funnel_qs(['period' => (string)$k])) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </div>
    <div class="tabs">
        <?php foreach (['' => '男女とも', 'male' => '男性', 'female' => '女性'] as $k => $label): ?>
        <a class="tab <?= $gender === $k ? 'active' : '' ?>" href="<?= h(funnel_qs(['gender' => $k])) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <h2>段階ごとの人数</h2>
        <p class="note" style="margin-bottom:.8rem">期間は仮登録した日で絞っています。割合は、仮登録の人数に対する割合と、ひとつ前の段階に対する割合です。</p>
        <table>
            <thead><tr><th>段階</th><th style="text-align:right">人数</th><th style="text-align:right">仮登録比</th><th style="text-align:right">前段比</th><th style="width:30%"></th></tr></thead>
            <tbody>
            <?php $prev = null; foreach ($stages as [$label, $n, $note]): ?>
                <tr>
                    <td><?= h($label) ?><div class="note"><?= h($note) ?></div></td>
                    <?php if ($n === null): ?>
                    <td class="num na" colspan="3">テーブルがありません</td><td></td>
                    <?php else: ?>
                    <td class="num"><?= $n ?></td>
                    <td class="num"><?= $top > 0 ? round($n / $top * 100, 1) . '%' : '―' ?></td>
                    <td class="num"><?= ($prev !== null && $prev > 0) ? round($n / $prev * 100, 1) . '%' : '―' ?></td>
                    <td><div class="bar" style="width:<?= $top > 0 ? max(1, (int)round($n / $top * 100)) : 0 ?>%"></div></td>
                    <?php endif; ?>
                </tr>
            <?php if ($n !== null) { $prev = $n; } endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="card">
        <h2>審査の途中の内訳（いまどこにいるか）</h2>
        <?php if ($breakdown === null): ?>
        <p class="na">screening テーブルがありません。</p>
        <?php else: ?>
        <table>
            <tbody>
            <?php foreach ($stage_labels as $k => $label): ?>
                <tr><td><?= h($label) ?></td><td class="num"><?= $breakdown[$k] ?? 0 ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
