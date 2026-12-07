"""雨雲はれるの問題マスターを、スタディオンの「雨雲はれる」組織の限定ダンジョンに入れる。

使い方（MatchingApp のルートで）:
  python -I tools/studion/push_cases.py --check              送らずに、変換と検証の結果だけ見る
  python -I tools/studion/push_cases.py                      published の問題を入れる（再実行は更新）
  python -I tools/studion/push_cases.py --status draft       下書きも含めて入れる（テスト用）

管理者の資格情報は環境変数から読む（ファイルに書かない）:
  STUDION_ORG_ID / STUDION_ORG_PASS（組織名は STUDION_NORN、既定は「雨雲はれる」）
端末トークンは、初回に /register で作り ~/.studion/hareru_import_device.json に保存して使い回す。
ダンジョンの区分ごとの dungeonId は tools/studion/dungeon_ids.json に保存し、次回は更新として送る。
仕様: tools/studion/integration_spec.md
"""
import argparse
import json
import os
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
MASTER = ROOT / 'data' / 'studion_cases.json'
IDS_FILE = Path(__file__).resolve().parent / 'dungeon_ids.json'
DEVICE_FILE = Path.home() / '.studion' / 'hareru_import_device.json'
SOCIAL = os.environ.get('STUDION_SOCIAL_URL', 'https://studion-social.sakazeruga.workers.dev')
ANALYTICS = os.environ.get('STUDION_API_BASE', 'https://studion-analytics.sakazeruga.workers.dev')
NORN = os.environ.get('STUDION_NORN', '雨雲はれる')

POWERS = {'listen': '傾聴', 'chat': 'くだらない話', 'joy-sorrow': '喜びと悲しみ', 'amae': '甘えを手放す',
          'emotion': '感情を整える', 'playful': '可愛げと余裕', 'lose': '負ける勇気', 'freedom': '相手の自由を尊重'}
STAGES = {'meet': '出会ってすぐ', 'close': '仲良くなってから', 'dating': '交際中'}
RATING = {'beginner': 3, 'intermediate': 5}
CASE_ID_RE = re.compile(r'^[A-Za-z0-9_-]{1,64}$')
PER_DUNGEON = 50


def to_question(c):
    """マスターの1問を、スタディオンの1問に変換する。戻り値: (問題, 問題点のリスト)"""
    errs = []
    choices = c.get('choices', [])
    text = '（場面）' + c['scene'] + '\n' + '\n'.join(f'はれる「{x}」' for x in c['haruruLines'])
    texts = [x['text'] for x in choices]
    grades = [x['grade'] for x in choices]
    feedback = [x['reaction'] + ('\n' + c['reflection']['ok'] if x['grade'] == 'ok' else '') for x in choices]

    if not CASE_ID_RE.match(c.get('caseId', '')):
        errs.append('caseId の形')
    if c.get('power') not in POWERS:
        errs.append('power が不明')
    if c.get('stage') not in STAGES:
        errs.append('stage が不明')
    if c.get('level') not in RATING:
        errs.append('level は beginner か intermediate')
    if len(texts) != 4:
        errs.append('選択肢は4つ')
    if len(set(texts)) != len(texts) or any(not t.strip() for t in texts):
        errs.append('選択肢が空か、重複している')
    if any(len(t) > 120 for t in texts):
        errs.append('選択肢は120字まで')
    if len(text) > 300:
        errs.append(f'問題文は300字まで（{len(text)}字）')
    if grades.count('ok') != 1 or any(g not in ('ok', 'near', 'ng') for g in grades):
        errs.append('grade は ok がちょうど1つ、ほかは near／ng')
    if any(len(f) > 200 for f in feedback):
        errs.append('はれるの反応（ふりかえり込み）は200字まで')
    if len(c.get('hint') or '') > 200:
        errs.append('hint は200字まで')
    if errs:
        return None, errs
    q = {
        'text': text,
        'choices': texts,
        'correctIndex': grades.index('ok'),
        'rating': RATING[c['level']],
        'timeLimit': 60,
        'caseId': c['caseId'],
        'choiceGrades': grades,
        'choiceFeedback': feedback,
    }
    if c.get('hint'):
        q['hint'] = c['hint']
    return q, []


def build(cases):
    """関係ステージ × 力 ごとに、50問ずつのダンジョンに分ける。戻り値: {区分キー: ダンジョン}"""
    groups = {}
    for stage in STAGES:
        for power in POWERS:
            qs = [q for c, q in cases if c['stage'] == stage and c['power'] == power]
            for n, start in enumerate(range(0, len(qs), PER_DUNGEON), 1):
                key = f'{stage}-{power}-{n}'
                groups[key] = {
                    'title': f'{POWERS[power]} {n}｜{STAGES[stage]}',
                    'section': STAGES[stage],
                    'subject': 'trivia',
                    'description': f'雨雲はれるの練習：{POWERS[power]}（{STAGES[stage]}）',
                    'bossIndex': 0,
                    'questions': qs[start:start + PER_DUNGEON],
                }
    return groups


def api(url, body, token=None):
    """標準ライブラリだけで POST する（requests を入れなくてよい）"""
    import urllib.error
    import urllib.request
    headers = {'Content-Type': 'application/json', 'User-Agent': 'hareru-push-cases'}
    if token:
        headers['Authorization'] = f'Bearer {token}'
    req = urllib.request.Request(url, data=json.dumps(body, ensure_ascii=False).encode('utf-8'),
                                 headers=headers, method='POST')
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            status, raw = r.status, r.read()
    except urllib.error.HTTPError as e:
        status, raw = e.code, e.read()
    except urllib.error.URLError as e:
        raise RuntimeError(f'{url} → 接続できません（{e.reason}）')
    try:
        data = json.loads(raw.decode('utf-8'))
    except ValueError:
        data = {}
    if not 200 <= status < 300:
        raise RuntimeError(f'{url} → {status} {data.get("error", "") if isinstance(data, dict) else ""}')
    return data


def load_json(path, default):
    try:
        return json.loads(path.read_text(encoding='utf-8'))
    except (OSError, ValueError):
        return default


def main():
    sys.stdout.reconfigure(encoding='utf-8')
    ap = argparse.ArgumentParser()
    ap.add_argument('--check', action='store_true', help='送らずに、変換と検証だけ行う')
    ap.add_argument('--status', choices=['published', 'reviewed', 'draft'], default='published',
                    help='この状態以上の問題を入れる（draft はすべて）')
    args = ap.parse_args()

    allowed = {'published': {'published'}, 'reviewed': {'published', 'reviewed'},
               'draft': {'published', 'reviewed', 'draft'}}[args.status]
    master = load_json(MASTER, {}).get('cases', [])
    cases, problems, seen = [], 0, set()
    for c in master:
        if c.get('status') not in allowed:
            continue
        q, errs = to_question(c)
        if c.get('caseId') in seen:
            errs.append('caseId が重複')
        seen.add(c.get('caseId'))
        if errs:
            problems += 1
            print(f'× {c.get("caseId")}: ' + '、'.join(errs))
            continue
        cases.append((c, q))

    groups = build(cases)
    print(f'問題 {len(cases)} 問 → ダンジョン {len(groups)} 個（対象: {args.status} 以上）')
    for key, d in groups.items():
        print(f'  {key}: {d["title"]}（{len(d["questions"])}問）')
    if problems:
        print(f'\n形の悪い問題が {problems} 件あります。直してから入れてください。')
        sys.exit(1)
    if args.check:
        print('\n検証OK（送っていません）。')
        return
    if not groups:
        print('入れる問題がありません。')
        return

    login_id, password = os.environ.get('STUDION_ORG_ID'), os.environ.get('STUDION_ORG_PASS')
    if not login_id or not password:
        print('環境変数 STUDION_ORG_ID と STUDION_ORG_PASS に、組織の管理者のIDとパスワードを入れてください。')
        sys.exit(1)

    device = load_json(DEVICE_FILE, {})
    if not device.get('deviceToken'):
        reg = api(SOCIAL + '/register', {})
        device = {'uniqueId': reg['uniqueId'], 'deviceToken': reg['deviceToken']}
        DEVICE_FILE.parent.mkdir(parents=True, exist_ok=True)
        DEVICE_FILE.write_text(json.dumps(device, indent=2), encoding='utf-8')
        print(f'取り込み用の端末を登録しました（{DEVICE_FILE}）。')

    ids = load_json(IDS_FILE, {})
    failed = 0
    for key, d in groups.items():
        body = {'norn': NORN, 'id': login_id, 'pass': password, 'dungeon': d}
        if ids.get(key):
            body['dungeonId'] = ids[key]
        try:
            res = api(ANALYTICS + '/org/dungeons/save', body, device['deviceToken'])
        except RuntimeError as e:
            print(f'× {key}: {e}')
            failed += 1
            continue
        ids[key] = res.get('id') or ids.get(key)
        IDS_FILE.write_text(json.dumps(ids, ensure_ascii=False, indent=2), encoding='utf-8')
        sent, count, dropped = len(d['questions']), res.get('count'), res.get('dropped')
        if dropped or count != sent:
            print(f'× {key}: {sent}問を送り、保存は {count}問、捨てられたのは {dropped}問')
            failed += 1
        else:
            print(f'○ {key}: {count}問を保存（id={ids[key]}）')
    if failed:
        print(f'\nうまくいかなかったダンジョンが {failed} 個あります。')
        sys.exit(1)
    print('\nすべて保存しました。')


if __name__ == '__main__':
    main()
