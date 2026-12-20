<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/membership.php';
require_once dirname(__DIR__) . '/consent_lib.php';

if (session_status() === PHP_SESSION_NONE) session_start();

// 申請者本人（申請時のセッション）かデモIDだけを通す
function flow_require_applicant(int $id): void
{
    if (member_demo($id)) { $_SESSION['applicant_id'] = $id; return; }
    if ((int)($_SESSION['applicant_id'] ?? 0) !== $id) {
        http_response_code(403);
        exit('このページは、申請したご本人のブラウザからのみ開けます。');
    }
    // 同意の記録がない申請者（同意の仕組みより前に申し込んだ人）は、同意するまで審査に進めない
    if (!consent_has(get_pdo(), $id)) {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') { header('Location: ../consent.php?next=flow'); exit; }
        http_response_code(403);
        exit('同意が必要です。');
    }
    // 仮登録のあとの質問（関係の持ち方）に答えるまでは、先へ進めない
    if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'more.php' && flow_needs_more(get_pdo(), $id)) {
        header('Location: more.php?id=' . $id);
        exit;
    }
}

/** 仮登録のあとで聞く質問に、まだ答えていないか */
function flow_needs_more(PDO $pdo, int $id): bool
{
    $ids = array_map('intval', QUESTIONS_LATER);
    if (!$ids) return false;
    $in = implode(',', $ids);
    $st = $pdo->prepare("SELECT COUNT(DISTINCT question_id) FROM responses WHERE applicant_id = :id AND question_id IN ({$in})");
    $st->execute([':id' => $id]);
    return (int)$st->fetchColumn() < count($ids);
}

// 進行状況を取得（無ければ作る）。性別・ニックネームも一緒に返す
function screening_get(PDO $pdo, int $id): array
{
    $sql = 'SELECT s.*, a.gender, a.nickname, a.email
            FROM screening s JOIN applicants a ON a.id = s.applicant_id
            WHERE s.applicant_id = :id';
    $st = $pdo->prepare($sql);
    $st->execute([':id' => $id]);
    $row = $st->fetch();
    if ($row) return $row;

    $g = $pdo->prepare('SELECT gender FROM applicants WHERE id = :id');
    $g->execute([':id' => $id]);
    $gender = $g->fetchColumn();
    if ($gender === false) { http_response_code(404); exit('申請が見つかりません。'); }

    // 女性は無料で進める（paid=1）。流れは、簡易版25問（short.php）→ はれるとの対話。男性は従来どおり
    $female = $gender === 'female';
    $pdo->prepare('INSERT IGNORE INTO screening (applicant_id, stage, paid) VALUES (:id, :stage, :paid)')
        ->execute([':id' => $id, ':stage' => 'assessment', ':paid' => $female ? 1 : 0]);
    $st->execute([':id' => $id]);
    return $st->fetch();
}

// 女性が、男性用の査定ページ（step.php / submit.php）に来たら、簡易版へ戻す
function assessment_redirect_female(int $id): void
{
    $g = get_pdo()->prepare('SELECT gender FROM applicants WHERE id = :id');
    $g->execute([':id' => $id]);
    if ($g->fetchColumn() === 'female') {
        header('Location: short.php?id=' . $id);
        exit;
    }
}

function screening_update(PDO $pdo, int $id, array $fields): void
{
    $allowed = ['stage', 'grade', 'paid', 'round'];
    $sets = []; $params = [':id' => $id];
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) continue;
        $sets[] = "{$k} = :{$k}";
        $params[":{$k}"] = $v;
    }
    if (!$sets) return;
    $pdo->prepare('UPDATE screening SET ' . implode(', ', $sets) . ' WHERE applicant_id = :id')->execute($params);
}

// 段階ごとの遷移先（assessment/ からの相対URL）
function flow_url(string $stage, int $id): string
{
    return match ($stage) {
        'assessment' => "index.php?id={$id}",
        'dialog'     => "ai_chat.php?id={$id}",
        'passed'     => "register.php?id={$id}",
        'gray', 'out' => "paywall.php?id={$id}",
        'program'    => "program.php?id={$id}",
        default      => '../app/index.php',
    };
}

function latest_report(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT grade, report, round, created_at FROM ai_reports WHERE applicant_id = :id ORDER BY id DESC LIMIT 1');
    $st->execute([':id' => $id]);
    $row = $st->fetch();
    if (!$row) return null;
    $r = json_decode((string)$row['report'], true) ?: [];
    return ['grade' => $row['grade'], 'round' => (int)$row['round'], 'created_at' => $row['created_at'], 'data' => $r];
}

// 申請フォームの回答から、診断で「さりげなく確かめたい点」をまとめる（責めない前提の参考情報）
function application_notes(PDO $pdo, int $id): string
{
    $st = $pdo->prepare('SELECT question_id, answer FROM responses WHERE applicant_id = :id');
    $st->execute([':id' => $id]);
    $ans = [];
    foreach ($st->fetchAll() as $r) $ans[(int)$r['question_id']] = (string)$r['answer'];

    $lines = [];
    foreach (QUESTIONS as $qid => $q) {
        $a = $ans[$qid] ?? null;
        if ($a === null || $a === '') continue;
        if ($q['type'] === 'choice' && ($hit = array_intersect(answer_parts($a), $q['watch'] ?? []))) {
            $lines[] = "- 「{$q['text']}」→「" . implode('」「', $hit) . '」';
        } elseif ($q['type'] === 'text' && !empty($q['note'])) {
            $lines[] = "- 「{$q['text']}」への回答: " . mb_substr(preg_replace('/\s+/u', ' ', $a), 0, 400);
        }
    }
    return implode("\n", $lines);
}

// ---------------- テキスト生成（llm.php 経由） ----------------

function llm_json(string $system, array $contents, int $max_tokens = 2500): ?array
{
    chat_usage_bump();
    $r = llm_call($system, $contents, $max_tokens, true, 45);
    if (isset($r['error'])) return null;
    $text = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', trim($r['text']));
    $j = json_decode($text, true);
    if (!is_array($j)) { error_log('llm_json invalid: ' . substr($text, 0, 200)); return null; }
    return $j;
}

// 通常のテキスト応答。失敗したら null
function llm_text(string $system, array $contents, int $max_tokens = 600): ?string
{
    chat_usage_bump();
    $r = llm_call($system, $contents, $max_tokens, false, 30);
    return $r['text'] ?? null;
}

function transcript_text(array $history, string $nickname): string
{
    $out = [];
    foreach ($history as $e) {
        $t = trim(preg_replace('/\[(?:END|MOOD):[^\]]*\]|\[END\]/u', '', $e['parts'][0]['text'] ?? ''));
        if ($t === '') continue;
        $out[] = ($e['role'] === 'model' ? 'はれる' : $nickname) . '：' . $t;
    }
    return implode("\n", $out);
}

// 検証レポートを作る。失敗したら null
function generate_report(array $in): ?array
{
    $female = $in['gender'] === 'female';
    $round  = (int)$in['round'];

    $mode = $female
        ? "【対象】女性会員。原則として本登録を認める前提のカウンセリング。他者への攻撃的な態度、極端・非現実的な条件、虚偽の疑い、危険な価値観など、重大な問題が見える場合だけ B か C にする。"
        : "【対象】男性会員。自己申告スコアと、対話から見える実像のズレ（乖離）を重視する。";
    $round_text = $round >= 2
        ? "【再診断】育成工程（課題）を経たあとの再診断。前回の懸念が改善されたか、対話と課題への取り組みから判断する。"
        : "";

    $system = <<<SYS
あなたは、マッチングアプリ「雨雲はれる」の審査を担当する検証官です。
カウンセラー「はれる」と申請者の対話記録、自己申告スコア、要注意項目を読み、検証レポートをJSONだけで出力します。
{$mode}
{$round_text}

判定の基準（具体）:
「重大な懸念」とは、対話や課題から、次のどれかがはっきり読み取れることを指します:
 他者への攻撃・見下し／虚偽や極端な誇張／危険・差別的な価値観／相手への敬意の欠如。
- A: 重大な懸念がない。対話に誠実さがあり、他者への敬意が見える。
- B: 重大な懸念が1つ読み取れるが、育成工程で改善できる見込みがある。
- C: 重大な懸念が複数ある、または、対話での言動と自己申告が大きく食い違う（discrepancy が70以上）。

必ず守るルール:
- 「自己申告スコアが高い・低いこと」そのものを、懸念点やズレの根拠にしてはいけません。ズレは、対話や課題で実際に見えた言動と比べたときだけ判断します。スコアは参考情報です。
- 「甘えるのが苦手」「弱みを見せにくい」「不器用」「慎重」など、誰にでもある傾向は、懸念点ではなく育成テーマ（next_focus）として書きます。これだけでは B にしません。
- 【申請時の回答（参考）】にある、顔色をうかがう・本音を言えない・似た関係を繰り返す・離れられない、といった被害や巻き込まれやすさを示す回答は、懸念点にしてはいけません（被害を理由に評価を下げない）。必要なら、境界線の引き方、頼り方、本音の伝え方などを育成テーマ（next_focus）に書きます。
- 一方、怒りの場面で、威圧・怒鳴る・物に当たる・無視する・相手の行動を制限する・監視するなどを、悪びれず、または正当化して述べている場合は、重大な懸念として扱います。その場合は、対話でどう受け止めたか（反省、感情の言語化、相手への視点）も見て判断します。
- A の場合でも、next_focus は書いてかまいません。
- 再診断では、前回の懸念点について、改善の兆し（具体的な実践や、言葉・考え方の変化）が1つでも確認でき、新たな重大な懸念がなければ A にします。完璧さは求めません。

出力するJSONの形式（すべて日本語、キーは必ずすべて出す）:
{
  "grade": "A" | "B" | "C",
  "summary": "診断の要約（120字以内）",
  "strengths": ["良い点（短く）", ...最大3つ],
  "concerns": ["懸念点（短く）", ...最大4つ。なければ空配列],
  "discrepancy": 0〜100の整数（自己申告スコアと対話から見える実像のズレ。女性の場合は0〜30程度で可）,
  "evidence": ["対話の中の具体的な根拠（短く）", ...最大4つ],
  "next_focus": ["育成工程で扱うべきテーマ", ...最大4つ。Aなら空配列],
  "profile": {
    "personality": "性格（80字以内）",
    "features": "特徴・強み（80字以内）",
    "seeking": "望む相手・関係（80字以内）"
  }
}
SYS;

    $user = "【申請者】{$in['nickname']}さん（" . ($female ? '女性' : '男性') . "）\n"
          . ($in['scores_text'] !== '' ? "【自己申告スコア】\n{$in['scores_text']}\n" : '')
          . ($in['warnings_text'] !== '' ? "【要注意項目】\n{$in['warnings_text']}\n" : '')
          . (($in['notes_text'] ?? '') !== '' ? "【申請時の回答（参考）】\n{$in['notes_text']}\n" : '')
          . ($in['program_text'] !== '' ? "【育成工程での取り組み】\n{$in['program_text']}\n" : '')
          . "【対話記録】\n{$in['transcript']}";

    $j = llm_json($system, [['role' => 'user', 'parts' => [['text' => $user]]]], 3000);
    if (!$j) return null;

    $grade = strtoupper((string)($j['grade'] ?? ''));
    if (!in_array($grade, ['A', 'B', 'C'], true)) $grade = 'B';
    $arr = fn($k, $n) => array_slice(array_values(array_filter(array_map('strval', (array)($j[$k] ?? [])))), 0, $n);
    $p = (array)($j['profile'] ?? []);
    return [
        'grade'       => $grade,
        'summary'     => mb_substr((string)($j['summary'] ?? ''), 0, 300),
        'strengths'   => $arr('strengths', 3),
        'concerns'    => $arr('concerns', 4),
        'discrepancy' => max(0, min(100, (int)($j['discrepancy'] ?? 0))),
        'evidence'    => $arr('evidence', 4),
        'next_focus'  => $arr('next_focus', 4),
        'profile'     => [
            'personality' => mb_substr((string)($p['personality'] ?? ''), 0, 200),
            'features'    => mb_substr((string)($p['features'] ?? ''), 0, 200),
            'seeking'     => mb_substr((string)($p['seeking'] ?? ''), 0, 200),
        ],
    ];
}

// 育成工程の課題を4つ作る。失敗したら既定の課題
function generate_program(array $report, string $gender): array
{
    $concerns = implode('／', $report['concerns'] ?? []);
    $focus    = implode('／', $report['next_focus'] ?? []);
    $system = <<<SYS
あなたは、マッチングアプリ「雨雲はれる」の育成コンサルタント「はれる」です。
審査で見つかった懸念点に合わせて、本人が自分で書いて取り組める「育成工程」の課題を4つ作り、JSONだけで出力します。
形式: {"steps":[{"title":"課題名（20字以内）","task":"課題の内容（本人が100〜400字で書いて答えられる、具体的な問いかけ。やさしく率直な口調。180字以内）"}, ...4つ]}
順番: 1自己理解 → 2相手への視点 → 3具体的な場面での振る舞い → 4これからの約束・実践計画。
ルール:
- 「点数」「スコア」「偏差値」「判定」「診断結果」には、課題の中で一切触れない（本人には意味が分かりにくい）。日常の出来事・気持ち・人との関わりの話だけで作る。
- 責めたり、欠点を直させる口調にしない。「〜してみよう」「〜を教えてね」のような、答えやすい問いかけにする。
- 本人が数行で答えられる、小さな課題にする。
SYS;
    $user = "懸念点: {$concerns}\n育成テーマ: {$focus}\n要約: " . ($report['summary'] ?? '');
    $j = llm_json($system, [['role' => 'user', 'parts' => [['text' => $user]]]], 2000);
    $steps = [];
    foreach ((array)($j['steps'] ?? []) as $s) {
        $t = trim((string)($s['title'] ?? '')); $k = trim((string)($s['task'] ?? ''));
        if ($t !== '' && $k !== '') $steps[] = ['title' => mb_substr($t, 0, 100), 'task' => mb_substr($k, 0, 600)];
    }
    if (count($steps) >= 3) return array_slice($steps, 0, 4);

    return [
        ['title' => '自己理解', 'task' => '最近の恋愛や人間関係で、うまくいかなかった場面を1つ思い出して、その時の自分の気持ちと行動を書いてください。'],
        ['title' => '相手への視点', 'task' => 'その場面で、相手はどんな気持ちだったと思いますか。相手の立場から書いてみてください。'],
        ['title' => '具体的な振る舞い', 'task' => '同じ場面をやり直せるなら、どう声をかけ、どう行動しますか。具体的なセリフも添えて書いてください。'],
        ['title' => 'これからの約束', 'task' => 'これから出会う相手に対して、守りたい約束を3つ書いてください。理由も添えてください。'],
    ];
}

// 課題への回答を採点する。失敗したら null
function evaluate_step(array $step, string $answer, array $report): ?array
{
    $concerns = implode('／', $report['concerns'] ?? []);
    $system = <<<SYS
あなたは、マッチングアプリ「雨雲はれる」の育成コンサルタント「はれる」です。
本人が書いた課題への回答を読んで、合格かどうかと、フィードバックをJSONだけで出力します。
形式: {"passed": true|false, "feedback": "本人へのフィードバック（やさしく、150字以内）"}

【採点の方針】合格が基本です。文章が拙くても、短めでも、素朴でも、本人が自分なりに考えて書いているなら合格にしてください。
不合格にするのは、次のどれかに「はっきり」当てはまるときだけです。
 ・課題と無関係、意味のない文字列、コピペのような中身のない文章
 ・他人を一方的に責める・見下す・攻撃する内容
 ・課題が求めていることに、ほんの少しも触れていない（少しでも触れていれば「触れている」とみなす）
次の場合は、必ず合格にしてください:
 ・課題への戸惑いや疑問、「よく分からない」という本音を、正直に書いている（フィードバックで、一緒に整理する）
 ・箇条書きや、短い一言でも、自分の気持ちや状況が書かれている
合格のとき: 良かった点を1つ具体的に伝え、次への一言を添える。
不合格のとき: なぜ通らなかったのかを、やさしい言葉で1つだけ説明し、書き直しの方向性を1つだけ伝える（答えそのものは書かない）。
 「(a)」「(b)」「(c)」などの記号や、分類の名前は、絶対に出力しない。「もっと具体的に」のような曖昧な指摘も禁止。
SYS;
    $user = "懸念点: {$concerns}\n課題名: {$step['title']}\n課題: {$step['task']}\n回答:\n{$answer}";
    $j = llm_json($system, [['role' => 'user', 'parts' => [['text' => $user]]]], 1200);
    if (!$j || !array_key_exists('passed', $j)) return null;
    return ['passed' => (bool)$j['passed'], 'feedback' => mb_substr((string)($j['feedback'] ?? ''), 0, 400)];
}
