<?php
declare(strict_types=1);
require_once __DIR__ . '/questions.php';

/**
 * 女性向けの簡易版アセスメント（25問）
 *
 * - 設問は sub ID の固定リストで指定する（ランダム抽出はしない）
 * - 採点は ScoringEngine をそのまま使う（答えた設問だけでカテゴリ平均を取る）
 * - question_id は ASSESSMENT_QUESTIONS の並び順の通し番号（ScoringEngine と同じ）。
 *   questions.php の並びを変えると、保存済みの回答の意味が変わるので変えないこと
 * - どの設問セットで答えたかは、DB に列を足さず、保存された回答の question_id の集合から判別する
 */

const SHORT_SET_FEMALE = 'female_short25';

/** 簡易版の設問（sub ID）。love_score 16問 + cute_score 9問 */
const SHORT_SUBS = [
    'love_score' => ['A-1', 'A-3', 'B-1', 'B-2', 'C-2', 'C-4', 'K-1', 'K-2', 'K-4', 'K-5', 'D-5', 'E-1', 'L-1', 'M-1', 'N-1', 'N-5'],
    'cute_score' => ['F-1', 'F-2', 'I-1', 'I-4', 'G-4', 'H-2', 'J-1', 'PQ-4', 'OR-1'],
];

/** 女性用に文面を変える設問（点の並びは変えない）。sub => [選択肢の点 => 女性用の文面] */
const SHORT_FEMALE_OPTION_LABELS = [
    'B-1' => [
        1 => '相手が全額払うのが当然だと思う',
        2 => '多く払ってもらうことが、大切にされている証だと思う',
        3 => '状況に応じてどちらかが多く払う場合もあるが、割り勘が基本',
    ],
];

/** sub ID => 通し番号（question_id） */
function short_sub_to_id(): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $i = 1;
        foreach (ASSESSMENT_QUESTIONS as $q) { $map[$q['sub']] = $i; $i++; }
    }
    return $map;
}

/** 簡易版の question_id の一覧（昇順） */
function short_ids(string $type): array
{
    $map = short_sub_to_id();
    $ids = array_map(fn(string $s): int => $map[$s], SHORT_SUBS[$type] ?? []);
    sort($ids);
    return $ids;
}

/** 女性用の文面に差し替える（該当しない設問はそのまま） */
function short_apply_female_text(array $q): array
{
    $over = SHORT_FEMALE_OPTION_LABELS[$q['sub'] ?? ''] ?? null;
    if ($over === null || empty($q['options'])) return $q;
    foreach ($q['options'] as $i => $opt) {
        $score = (int)$opt['score'];
        if (isset($over[$score])) $q['options'][$i]['label'] = $over[$score];
    }
    return $q;
}

/** 保存された回答の question_id の集合から、簡易版かどうかを判別する。簡易版でなければ null */
function short_detect_set(string $type, array $question_ids): ?string
{
    $have = array_map('intval', $question_ids);
    sort($have);
    $want = short_ids($type);
    return ($want && $have === $want) ? SHORT_SET_FEMALE : null;
}

/** 管理画面に出す印 */
function short_set_label(?string $set): string
{
    return $set === SHORT_SET_FEMALE ? '簡易25問' : '';
}

/** 回答（question_id => 点）を、love_score / cute_score に振り分ける */
function short_split_answers(array $answers): array
{
    $out = ['love_score' => [], 'cute_score' => []];
    foreach ($out as $type => $_) {
        foreach (short_ids($type) as $id) {
            if (isset($answers[$id])) $out[$type][$id] = (int)$answers[$id];
        }
    }
    return $out;
}

/** 1種類ぶんの結果を保存する（submit.php と同じ形）。トランザクションは呼び出し側で張る */
function short_save_session(PDO $pdo, int $applicant_id, string $type, array $answers, array $result): int
{
    $status = $result['has_warning'] ? 'flagged' : 'completed';
    $pdo->prepare(
        "INSERT INTO assessment_sessions (applicant_id, assessment_type, status, completed_at)
         VALUES (:aid, :type, :status, NOW())"
    )->execute([':aid' => $applicant_id, ':type' => $type, ':status' => $status]);
    $session_id = (int)$pdo->lastInsertId();

    $ins = $pdo->prepare("INSERT INTO assessment_responses (session_id, question_id, score) VALUES (:sid, :qid, :score)");
    foreach ($answers as $qid => $score) {
        $ins->execute([':sid' => $session_id, ':qid' => $qid, ':score' => $score]);
    }

    $ins = $pdo->prepare(
        "INSERT INTO assessment_scores
         (session_id, applicant_id, assessment_type, category_code, category_score,
          total_score, has_warning, warning_details)
         VALUES (:sid, :aid, :type, :cat, :catscore, :total, :warn, :details)"
    );
    foreach ($result['categories'] as $cat => $cat_score) {
        $ins->execute([
            ':sid' => $session_id, ':aid' => $applicant_id, ':type' => $type, ':cat' => $cat,
            ':catscore' => $cat_score, ':total' => $result['total'],
            ':warn' => $result['has_warning'] ? 1 : 0,
            ':details' => json_encode($result['warnings'], JSON_UNESCAPED_UNICODE),
        ]);
    }
    return $session_id;
}
