<?php
declare(strict_types=1);

function ui_head(string $title, string $extra_css = ''): void
{
    ?><!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($title) ?> | 雨雲はれる</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body {
    font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif;
    background: linear-gradient(135deg,#667eea 0%,#764ba2 100%) fixed;
    min-height: 100vh; padding: 1.5rem 1rem 3rem; color: #333;
}
.wrap { max-width: 640px; margin: 0 auto; }
.brand { color: #fff; font-size: 1.1rem; letter-spacing: .08em; margin-bottom: 1rem; }
.card { background: #fff; border-radius: 16px; box-shadow: 0 10px 40px rgba(30,10,70,.28); padding: 1.6rem 1.4rem; margin-bottom: 1rem; }
.card h1 { font-size: 1.25rem; color: #3b2a7a; margin-bottom: .8rem; }
.card h2 { font-size: 1rem; color: #3b2a7a; margin: 1.1rem 0 .5rem; }
.card p  { font-size: .92rem; line-height: 1.8; color: #444; margin-bottom: .7rem; }
.card ul { font-size: .88rem; line-height: 1.8; color: #555; margin: 0 0 .8rem 1.2rem; }
.btn {
    display: block; width: 100%; padding: .85rem; border: none; border-radius: 10px; cursor: pointer;
    background: linear-gradient(135deg,#667eea,#764ba2); color: #fff; font-size: 1rem; text-align: center;
    text-decoration: none; font-family: inherit;
}
.btn:disabled { opacity: .5; cursor: default; }
.btn-sub { display: block; margin-top: .8rem; text-align: center; font-size: .82rem; color: #888; text-decoration: none; background: none; border: none; cursor: pointer; width: 100%; font-family: inherit; }
.badge { display: inline-block; padding: .2rem .8rem; border-radius: 20px; color: #fff; font-size: .8rem; margin-bottom: .8rem; }
.note { background: #f5f3ff; border-left: 4px solid #764ba2; border-radius: 6px; padding: .8rem 1rem; font-size: .85rem; line-height: 1.7; color: #555; margin-bottom: .8rem; }
.warn { background: #fff4f2; border-left-color: #c0392b; }
textarea, input[type=text], input[type=password], select {
    width: 100%; padding: .65rem .8rem; border: 1px solid #ccc; border-radius: 8px; font-size: .95rem; font-family: inherit;
}
textarea { min-height: 120px; resize: vertical; }
label.lbl { display: block; font-weight: bold; font-size: .88rem; margin: 1rem 0 .35rem; color: #3b2a7a; }
.flash { padding: .8rem 1rem; border-radius: 8px; font-size: .88rem; margin-bottom: 1rem; }
.flash.ok  { background: #eafaf0; color: #1e7a45; }
.flash.ng  { background: #fff0ee; color: #a8321f; }
<?= $extra_css ?>
</style>
</head>
<body>
<div class="wrap">
<div class="brand">雨雲はれる</div>
<?php
}

function ui_foot(): void
{
    echo '<p style="text-align:center;font-size:.76rem;margin:1rem 0"><a href="../privacy.php" style="color:#eee">プライバシーポリシー</a> ／ <a href="../terms.php" style="color:#eee">利用規約</a></p>' . "\n";
    echo "</div>\n</body>\n</html>\n";
}

function ui_flash(): void
{
    if (!empty($_SESSION['flow_flash'])) {
        $f = $_SESSION['flow_flash'];
        unset($_SESSION['flow_flash']);
        echo '<div class="flash ' . ($f['ok'] ? 'ok' : 'ng') . '">' . h($f['msg']) . '</div>';
    }
}

function ui_set_flash(bool $ok, string $msg): void
{
    $_SESSION['flow_flash'] = ['ok' => $ok, 'msg' => $msg];
}
