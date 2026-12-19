<?php
declare(strict_types=1);
// 同意（A 年齢／B 規約とポリシー／C 審査の質問と要配慮の情報／D 米国の事業者への送信）の共通処理。
// 文言は LegalOfficer の案（docs: yuriera_consent_policy_event_terms_2026-12-19.md 第1章）に合わせている。
// 文言や送り先を変えたときは、CONSENT_VERSION を新しくする（全員に取り直す）。

const CONSENT_VERSION = '2026-12-19b';

// 同意のチェック名 => DB の列名
const CONSENT_FIELDS = [
    'consent_a' => 'age_ok',
    'consent_b' => 'terms_ok',
    'consent_c' => 'sensitive_ok',
    'consent_d' => 'overseas_ok',
];

/** この版に同意済みか */
function consent_has(PDO $pdo, int $applicant_id): bool
{
    $st = $pdo->prepare('SELECT 1 FROM consents WHERE applicant_id = :id AND version = :v LIMIT 1');
    $st->execute([':id' => $applicant_id, ':v' => CONSENT_VERSION]);
    return (bool)$st->fetchColumn();
}

/** POST に、A〜D の4つがすべて入っているか */
function consent_all_posted(array $post): bool
{
    foreach (array_keys(CONSENT_FIELDS) as $name) {
        if (($post[$name] ?? '') !== '1') return false;
    }
    return true;
}

/** 同意を記録する（同じ版が既にあれば何もしない） */
function consent_record(PDO $pdo, int $applicant_id): void
{
    $pdo->prepare(
        'INSERT IGNORE INTO consents (applicant_id, version, age_ok, terms_ok, sensitive_ok, overseas_ok)
         VALUES (:id, :v, 1, 1, 1, 1)'
    )->execute([':id' => $applicant_id, ':v' => CONSENT_VERSION]);
}

/**
 * 同意のチェック4つ（A〜D）と撤回の案内を出力する。
 * $base は privacy.php・terms.php への相対パス（例：'' または '../'）。
 */
function consent_render(string $base = ''): void
{
    $priv = h($base . 'privacy.php');
    ?>
<div class="consent-box">
    <div class="consent-item">
        <label><input type="checkbox" name="consent_a" value="1" required>
        <span>私は、18歳以上です。（18歳未満の方は、このサービスを使えません）</span></label>
    </div>

    <div class="consent-item">
        <label><input type="checkbox" name="consent_b" value="1" required>
        <span><a href="<?= $priv ?>" target="_blank" rel="noopener">プライバシーポリシー</a>を読み、同意します。（利用規約は準備中です。公開されたときに、あらためて同意をお願いします）</span></label>
    </div>

    <div class="consent-item">
        <p>審査の質問では、過去の交際でのつらい経験（暴力やトラブルを受けた経験など）を、おたずねすることがあります。これらは、慎重に扱う必要のある情報（要配慮個人情報）にあたる場合があります。<br>
        当社は、これらを、<b>審査と、会員の安全を守るためだけ</b>に使い、ほかの会員には見せません。答えたくない質問は、答えなくてもかまいません（審査の結果に影響することがあります）。<br>
        <b>この同意がないと、審査を受けられません。</b></p>
        <label><input type="checkbox" name="consent_c" value="1" required>
        <span>上の目的で、これらの情報を取得し、使うことに同意します。</span></label>
    </div>

    <div class="consent-item">
        <p>審査の回答や、AI との対話の内容は、AI を動かすために、<b>米国にある事業者</b>（Cloudflare, Inc.、OpenAI, L.L.C.、Google LLC）のサービスに送られます。米国の個人情報の保護の制度は、日本と異なる場合があります（<a href="https://www.ppc.go.jp/" target="_blank" rel="noopener">個人情報保護委員会</a>）。送る内容と目的は、<a href="<?= $priv ?>" target="_blank" rel="noopener">プライバシーポリシー</a>に書いてあります。<br>
        会員になったあと、AI への相談では、やりとりしている相手の会員のメッセージ・プロフィールの一部も、AI に送られることがあります（ご自身のメッセージ・プロフィールも、相手の会員の相談で、同じように送られることがあります）。<br>
        <b>この同意がないと、審査を受けられません。</b></p>
        <label><input type="checkbox" name="consent_d" value="1" required>
        <span>私の回答と対話の内容を、米国にある上の事業者に送ることに同意します。</span></label>
    </div>

    <p class="consent-withdraw">同意は、いつでも取り下げられます。取り下げるときは、<a href="<?= $priv ?>#contact" target="_blank" rel="noopener">プライバシーポリシーの窓口</a>へ連絡してください。取り下げると、審査や会員のサービスは、続けられなくなります。</p>
</div>
<?php
}

/** consent_render() 用の CSS（各ページの <style> に足す） */
function consent_css(): string
{
    return '
.consent-box { border: 1px solid #d5dbe5; border-radius: 8px; padding: .8rem 1rem; margin: 1.4rem 0 1.2rem; background: #fbfcfe; }
.consent-item { margin-bottom: 1rem; font-size: .88rem; line-height: 1.7; color: #444; }
.consent-item p { margin-bottom: .4rem; }
.consent-item label { display: flex; gap: .6rem; align-items: flex-start; cursor: pointer; font-weight: bold; }
.consent-item input[type=checkbox] { width: 1.1rem; height: 1.1rem; margin-top: .25rem; flex-shrink: 0; }
.consent-withdraw { font-size: .78rem; color: #666; line-height: 1.6; }
.consent-box a { color: #2b6cb0; }
';
}
