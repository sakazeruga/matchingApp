<?php
declare(strict_types=1);

// 本番用ローカル設定（git管理外）があれば読み込む
if (file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

// セッション Cookie を JavaScript から読めないようにし、HTTPS でだけ送る
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'secure' => $https, 'samesite' => 'Lax']);
    ini_set('session.use_strict_mode', '1');
}

// 時刻は日本時間（サーバーの設定が無い場合）
if (!ini_get('date.timezone')) date_default_timezone_set('Asia/Tokyo');

// DB接続情報
define('DB_DSN',  getenv('DB_DSN')  ?: 'mysql:host=127.0.0.1;dbname=amagumo;charset=utf8mb4');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');

// テキスト生成は OpenAI（llm.php）。Gemini は音声（TTS）だけに使う
require_once __DIR__ . '/llm.php';
define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: '');

// Gemini TTS（config.local.php で先に define すれば上書き可）
// 優先順に試す。rpd は無料枠の1日あたり回数（AI Studio の Rate limit ページの値）。api は呼び出し形式
if (!defined('GEMINI_TTS_MODELS')) define('GEMINI_TTS_MODELS', [
    'gemini-3.8-flash-lite-tts'    => ['api' => 'interactions', 'rpd' => 10],
    'gemini-3.8-flash-tts'         => ['api' => 'interactions', 'rpd' => 10],
    'gemini-3.1-flash-tts-preview' => ['api' => 'interactions', 'rpd' => 10],
    'gemini-2.5-flash-preview-tts' => ['api' => 'generate',     'rpd' => 10],
]);
if (!defined('GEMINI_TTS_VOICE')) define('GEMINI_TTS_VOICE', 'Despina');
if (!defined('GEMINI_TTS_STYLE')) define('GEMINI_TTS_STYLE', 'warm, calm and reliable, like a trustworthy older friend speaking natural Japanese');
if (!defined('GEMINI_TTS_STYLES')) define('GEMINI_TTS_STYLES', [
    'bright'  => 'bright, cheerful and welcoming, slightly higher pitch, lively, natural Japanese',
    'warm'    => GEMINI_TTS_STYLE,
    'gentle'  => 'soft, gentle and empathetic, a little slower, natural Japanese',
    'serious' => 'serious and firm but still caring, steady pace, natural Japanese',
    'playful' => 'light, teasing and playful, quick lively tempo, natural Japanese',
    'calm'    => 'calm, composed and relaxed, natural Japanese',
]);
if (!defined('GEMINI_TTS_MAX_PER_SESSION')) define('GEMINI_TTS_MAX_PER_SESSION', 150);

// 会員区分（恋愛偏差値と可愛さ指数の平均で high / mid / low。要注意フラグありは low）
if (!defined('MEMBER_HIGH_MIN'))        define('MEMBER_HIGH_MIN', 70);
if (!defined('MEMBER_MID_MIN'))         define('MEMBER_MID_MIN', 40);
if (!defined('MEMBER_SEMI_FREE_TURNS')) define('MEMBER_SEMI_FREE_TURNS', 3);   // 準有料会員が無料で相談できる往復数
if (!defined('MEMBER_LIGHT_TURNS'))     define('MEMBER_LIGHT_TURNS', 2);       // ハイスコアの軽い対話の往復数
if (!defined('MEMBER_FULL_TURNS'))      define('MEMBER_FULL_TURNS', 5);        // コンサル対話の判定までの往復数
// デモ用: 申請者IDごとに会員区分を固定（本番では空配列にする）
if (!defined('MEMBER_DEMO')) define('MEMBER_DEMO', [
    1 => ['band' => 'high', 'paid' => false, 'love' => 85, 'cute' => 80],
    2 => ['band' => 'mid',  'paid' => false, 'love' => 55, 'cute' => 50],
    3 => ['band' => 'low',  'paid' => false, 'love' => 30, 'cute' => 28],
]);

// 再設定メールのリンクに使うURL（Hostヘッダを信用しないため固定。config.local.php で上書き可）
if (!defined('APP_BASE_URL')) define('APP_BASE_URL', getenv('APP_BASE_URL') ?: 'https://sakazeruga.sakura.ne.jp/matchingApp');

// Mail
define('MAIL_FROM',   getenv('MAIL_FROM')      ?: 'noreply@amagumo.example.com');
define('MAIL_FROM_NAME', '雨雲はれる');
define('MAIL_ADMIN',     getenv('MAIL_ADMIN')      ?: '');

// Admin
define('ADMIN_USER',      getenv('ADMIN_USER')      ?: 'admin');
define('ADMIN_PASS_HASH', getenv('ADMIN_PASS_HASH') ?: '');

// Rate limit（同一セッションで RATE_LIMIT_WINDOW 秒以内に RATE_LIMIT_MAX 回まで）
define('RATE_LIMIT_MAX',    3);
define('RATE_LIMIT_WINDOW', 600);

// 管理者のテスト用：ニックネームがこの文字列で始まる申請は、レート制限・メール重複を無視する
define('DEBUG_NICK_PREFIX', 'dbg-hareru-');

// 複数回答の保存区切り（選択肢の文言に含まれない文字）
define('MULTI_SEP', '｜');

function is_debug_nick(string $nickname): bool
{
    // 管理画面にログインしている人だけが使える（プレフィックスを知っていれば誰でも制限を外せてしまうため）
    return DEBUG_NICK_PREFIX !== '' && str_starts_with($nickname, DEBUG_NICK_PREFIX) && !empty($_SESSION['admin_logged_in']);
}

/**
 * 利用者のIPアドレス。yuriera.com（Cloudflare の Worker）経由のときは、
 * 送り元が Cloudflare のアドレスである場合に限り、Worker が付けた X-Client-IP を使う。
 */
function client_ip(): string
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fwd = trim((string)($_SERVER['HTTP_X_CLIENT_IP'] ?? ''));
    if ($fwd === '' || !filter_var($fwd, FILTER_VALIDATE_IP) || !is_cloudflare_ip($remote)) return $remote;
    return $fwd;
}

function is_cloudflare_ip(string $ip): bool
{
    // https://www.cloudflare.com/ips/
    $v4 = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
           '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
           '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22'];
    $v6 = ['2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
           '2a06:98c0::/29', '2c0f:f248::/32'];
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    foreach (strlen($bin) === 4 ? $v4 : $v6 as $cidr) {
        [$net, $bits] = explode('/', $cidr);
        $nb = inet_pton($net);
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) continue;
        $rem = $bits % 8;
        if ($rem === 0) return true;
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        if ((ord($bin[$bytes]) & $mask) === (ord($nb[$bytes]) & $mask)) return true;
    }
    return false;
}

/** 保存済みの回答を、選択肢ごとの配列に分解する（単一回答なら要素1つ） */
function answer_parts(string $answer): array
{
    return array_values(array_filter(explode(MULTI_SEP, $answer), fn($p) => $p !== ''));
}

// 設問定義
define('QUESTIONS', [
    1 => [
        'text'    => '現在の交際状況は？',
        'type'    => 'choice',
        'options' => ['独身', '既婚', '交際中', '別れたばかり。復縁もあるかもしれない。'],
        'banned'  => ['既婚', '交際中'],
    ],
    2 => [
        'text'    => 'このアプリを使う目的は？',
        'type'    => 'choice',
        'options' => [
            '真剣な交際相手を探したい',
            'ちゃんとした交際をするために少し自分を成長させたい',
            '友人・出会いを広げたい',
            '失恋を経験したがちゃんと振返り、次の出会いに活かしたい',
            '遊び相手が欲しい',
        ],
        'banned'  => ['遊び相手が欲しい'],
    ],
    3 => [
        'text'    => '好みでない相手から話しかけられたら？',
        'type'    => 'choice',
        'options' => ['普通に話す', '丁寧に断る', '無視・拒絶する'],
        'banned'  => ['無視・拒絶する'],
    ],
    4 => [
        'text'    => '外見と内面、どちらが大事だと思いますか？',
        'type'    => 'choice',
        'options' => ['内面が大事', '両方大事', 'どちらにも素晴らしさは求めない', '外見がすべて'],
        'banned'  => ['外見がすべて'],
    ],
    5 => [
        'text'    => '過去にDVやハラスメントを指摘されたことはありますか？',
        'type'    => 'choice',
        'options' => ['ない', 'されたことはある', 'ある'],
        'banned'  => ['ある'],
        'watch'   => ['されたことはある'],
    ],
    6 => [
        'text' => '自己紹介をしてください（趣味・性格など）',
        'type' => 'text',
    ],
    7 => [
        'text' => 'どんな出会いを求めていますか？',
        'type' => 'text',
    ],
    // ---- 関係性・感情の扱い（DV・支配・パワハラの兆候を、場面の言葉で拾う設問）----
    8 => [
        'text'    => 'パートナーと意見がぶつかって、頭に血がのぼったとき、実際にあった（またはありそうな）行動に最も近いものは？',
        'type'    => 'choice',
        'options' => [
            '少し距離を置いて、落ち着いてから話す',
            '気持ちを言葉にして伝え、相手の話も聞く',
            '相手が折れるまで、無視したり連絡を絶ったりする',
            '声を荒げたり、強い言葉で押し切ったりする',
            '物に当たったり、壁や机を叩いたりする',
            '手が出たことがある',
            '腹いせに浮気をする。別の人とデートしてしまう。',
        ],
        'banned'  => [
            '相手が折れるまで、無視したり連絡を絶ったりする',
            '声を荒げたり、強い言葉で押し切ったりする',
            '物に当たったり、壁や机を叩いたりする',
            '手が出たことがある',
        ],
    ],
    9 => [
        'text'    => '恋人の行動や交友関係について、あなたの考えに最も近いものは？',
        'type'    => 'choice',
        'options' => [
            '相手の自由を尊重し、基本は任せる',
            '心配なときは、気持ちを伝えて相談する',
            '不安なときは、スマホや連絡履歴を確認したくなる（確認したことがある）',
            'ついつい付きまとってしまう。四六時中一緒にいないと無理',
            '会う人や行く場所は、自分が決める・制限するほうが安心だ',
            '自分より他の人を優先されたら、許せない',
            '相手を優先しすぎて別の予定を入れることが出来ない',
            '特に当てはまるものはない',
        ],
        'multi'     => 2,
        'exclusive' => ['特に当てはまるものはない'],
        'banned'  => [
            '不安なときは、スマホや連絡履歴を確認したくなる（確認したことがある）',
            '会う人や行く場所は、自分が決める・制限するほうが安心だ',
            '自分より他の人を優先されたら、許せない',
        ],
    ],
    10 => [
        'text'    => '過去の交際を振り返って、いちばん近いものを選んでください。',
        'type'    => 'choice',
        'options' => [
            '相手の機嫌をうかがって、顔色を見ながら過ごすことが多かった',
            '相手の言動が怖くて、本音を言えなかったことがある',
            '似たような関係を、何度か繰り返してきた気がする',
            '告白されたから付き合ったのに何故か自分が振られた経験がある',
            '両想いだと確信していたのに突然別れを告げられた経験が意外とある',
            '別れたくても、離れられなかった経験がある',
        ],
        'banned'  => [],
        'watch'   => [
            '相手の機嫌をうかがって、顔色を見ながら過ごすことが多かった',
            '相手の言動が怖くて、本音を言えなかったことがある',
            '似たような関係を、何度か繰り返してきた気がする',
            '別れたくても、離れられなかった経験がある',
        ],
    ],
    11 => [
        'text'    => '職場で、ミスをした部下や後輩に対する対応として、最も近いものは？',
        'type'    => 'choice',
        'options' => [
            '原因を一緒に探して、再発防止を考える',
            '必要なことは、本人にだけ、はっきり伝える',
            '皆の前でも、強く叱って分からせる',
            '責任を負わせて、距離を置く・無視する',
            '部下や後輩がいたことがない',
        ],
        'banned'  => [
            '皆の前でも、強く叱って分からせる',
            '責任を負わせて、距離を置く・無視する',
        ],
    ],
    12 => [
        'text' => '最近、強くイライラした出来事を1つ思い出してください。そのとき、あなたはどう行動し、あとでどう感じましたか？',
        'type' => 'text',
        'note' => true,
    ],
]);

// フォームで見せる順番。ID は保存・採点・管理画面のつなぎに使うので変えない。
// 答えやすい質問から始め、関係の持ち方（DV・支配の兆候）の質問は後半にまとめる。
define('QUESTION_ORDER', [1, 2, 4, 3, 11, 6, 7, 9, 8, 10, 5, 12]);
// 仮登録のあと、別ページ（assessment/more.php）で聞く質問。
// 最初のフォームで重い質問を見て閉じてしまう人が多いため（PeopleAI 検証C・C2）、
// メールアドレスを受け取ってから、関係の持ち方（DV・支配の兆候）を聞く。
define('QUESTIONS_LATER', [9, 8, 10, 5, 12]);

/** 仮登録フォームで聞く質問（表示順） */
function questions_first(): array
{
    return array_diff_key(questions_in_order(), array_flip(QUESTIONS_LATER));
}

/** 仮登録のあとで聞く質問（表示順） */
function questions_later(): array
{
    return array_intersect_key(questions_in_order(), array_flip(QUESTIONS_LATER));
}

/**
 * POST から指定の質問の回答を集めて検証する。
 * 戻り値: [qid => 保存用の文字列] か、エラー文（string）
 */
function collect_answers(array $questions, array $post): array|string
{
    $answers = [];
    foreach ($questions as $qid => $q) {
        $key = 'q' . $qid;
        if ($q['type'] === 'choice' && !empty($q['multi'])) {
            $picked = $post[$key] ?? [];
            $picked = is_array($picked) ? array_values(array_unique(array_map(fn($v) => trim((string)$v), $picked))) : [];
            if (!$picked) return '未回答の設問があります。';
            foreach ($picked as $p) {
                if (!in_array($p, $q['options'], true)) return '不正な選択肢が送信されました。';
            }
            if (count($picked) > (int)$q['multi']) return 'ひとつの設問で選べるのは、' . (int)$q['multi'] . 'つまでです。';
            if (count($picked) > 1 && array_intersect($picked, $q['exclusive'] ?? [])) {
                return '「' . implode('」「', $q['exclusive']) . '」は、ほかの選択肢と同時に選べません。';
            }
            $answers[$qid] = implode(MULTI_SEP, $picked);
            continue;
        }
        $val = trim((string)($post[$key] ?? ''));
        if ($val === '') return '未回答の設問があります。';
        if ($q['type'] === 'choice' && !in_array($val, $q['options'], true)) return '不正な選択肢が送信されました。';
        if ($q['type'] === 'text' && mb_strlen($val) > 1000) return '回答が長すぎます。';
        $answers[$qid] = $val;
    }
    return $answers;
}

/** 禁忌肢に当たれば落選理由を返す */
function banned_reason(array $questions, array $answers): ?string
{
    foreach ($questions as $qid => $q) {
        if ($q['type'] !== 'choice' || !isset($answers[$qid])) continue;
        $hit = array_values(array_intersect(answer_parts($answers[$qid]), $q['banned']));
        if ($hit) return mb_strimwidth('Q' . $qid . '：' . implode(' / ', $hit), 0, 96, '…');
    }
    return null;
}

/** 設問の入力欄を出す（index.php と assessment/more.php で共有） */
function render_questions(array $questions, int $start = 0): void
{
    $qn = $start;
    foreach ($questions as $qid => $q) {
        $qn++;
        echo '<div class="field"><label class="field-label"><span class="q-num">Q' . $qn . '</span>' . h($q['text']) . '<span class="required">*</span></label>';
        if ($q['type'] === 'choice' && !empty($q['multi'])) {
            echo '<p style="font-size:.78rem;color:#999;margin:-.2rem 0 .5rem">当てはまるものを、' . (int)$q['multi'] . 'つまで選べます。</p>';
            echo '<div class="radio-group multi-group" data-max="' . (int)$q['multi'] . '" data-exclusive="' . h(json_encode($q['exclusive'] ?? [], JSON_UNESCAPED_UNICODE)) . '">';
            foreach ($q['options'] as $o) {
                echo '<label><input type="checkbox" name="q' . $qid . '[]" value="' . h($o) . '"><span>' . h($o) . '</span></label>';
            }
            echo '</div>';
        } elseif ($q['type'] === 'choice') {
            echo '<div class="radio-group">';
            foreach ($q['options'] as $o) {
                echo '<label><input type="radio" name="q' . $qid . '" value="' . h($o) . '" required><span>' . h($o) . '</span></label>';
            }
            echo '</div>';
        } else {
            echo '<textarea name="q' . $qid . '" rows="4" maxlength="1000" required placeholder="自由にお書きください（1000文字以内）"></textarea>';
        }
        echo '</div>';
    }
}

/** QUESTIONS を表示順に並べて返す（QUESTION_ORDER に無い ID は最後に足す） */
function questions_in_order(): array
{
    $out = [];
    foreach (QUESTION_ORDER as $id) {
        if (isset(QUESTIONS[$id])) $out[$id] = QUESTIONS[$id];
    }
    foreach (QUESTIONS as $id => $q) {
        if (!isset($out[$id])) $out[$id] = $q;
    }
    return $out;
}

/**
 * PDO シングルトン
 */
function get_pdo(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

/**
 * CSRFトークン生成（セッション未開始なら開始する）
 */
function csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * CSRFトークン検証（失敗時は 403 で終了）
 */
function verify_csrf(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        exit('不正なリクエストです。');
    }
    // ワンタイム：使い捨て
    unset($_SESSION['csrf_token']);
}

/**
 * 出力エスケープ
 */
function h(string $str): string
{
    return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * レート制限（セッションベース）
 * 上限超過時は 429 で終了する
 */
function enforce_rate_limit(): void
{
    if (!isset($_SESSION['sub_times'])) {
        $_SESSION['sub_times'] = [];
    }
    $now = time();
    $_SESSION['sub_times'] = array_values(array_filter(
        $_SESSION['sub_times'],
        fn(int $t): bool => ($now - $t) < RATE_LIMIT_WINDOW
    ));
    if (count($_SESSION['sub_times']) >= RATE_LIMIT_MAX) {
        http_response_code(429);
        exit('送信回数の上限に達しました。しばらく時間をおいてから再度お試しください。');
    }
    $_SESSION['sub_times'][] = $now;
}
