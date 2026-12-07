<?php
declare(strict_types=1);

// 管理者パスワードのハッシュ。DBに保存された値（パスワード変更で設定）を優先し、無ければ設定ファイルの値
function admin_current_hash(PDO $pdo): string
{
    try {
        $v = $pdo->query("SELECT v FROM admin_settings WHERE k = 'admin_pass_hash'")->fetchColumn();
        if (is_string($v) && $v !== '') return $v;
    } catch (Throwable $e) {
        // テーブルがまだ無い場合は、設定ファイルの値を使う
    }
    return ADMIN_PASS_HASH;
}
