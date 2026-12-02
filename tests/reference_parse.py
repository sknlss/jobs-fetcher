#!/usr/bin/env python3
"""Эталонный разбор на Python (только stdlib). Независимая от PHP реализация тех же правил.

Сверка с PHP (на сервере, в контейнере):
    mkdir -p tests/out
    python3 tests/reference_parse.py parse  tests/samples > tests/out/py.jsonl
    docker compose run --rm -T -v "$PWD:/app" fetcher php tests/php_parse.php parse tests/samples > tests/out/php.jsonl
    diff tests/out/py.jsonl tests/out/php.jsonl && echo OK
То же для режимов urls и window. Формат вывода у обоих одинаковый, поэтому сверка — один diff.

Режим dump-raw выгружает «сырые» элементы (до разбора полей) в JSON: по нему
php_parse.php --raw проверяет второй слой PHP-кода там, где нет расширения xml.
"""
import json
import re
import sys
import urllib.parse
from datetime import datetime, timezone
from pathlib import Path
import xml.etree.ElementTree as ET

WS = ' \t\r\n'  # явный набор: NBSP и U+202F не считаем пробелами
JUNK = {'hhtmFrom', 'hhtmFromLabel', 'hhtmSource', 'hhtmSourceLabel', 'L_save_area', 'enable_snippets'}
BASE = 'https://hh.ru/search/vacancy/rss'


# ---------- ссылки ----------
def normalize(line):
    s = line.strip(WS)
    m = re.fullmatch(r'https?://([^/?#]+)(/[^?#]*)?(?:\?([^#]*))?(?:#.*)?', s)
    if not m:
        raise ValueError('не похоже на ссылку: ' + s)
    host = m.group(1).lower()
    if not re.fullmatch(r'(?:[a-z0-9-]+\.)*hh\.ru', host):
        raise ValueError('хост не hh.ru: ' + host)
    path = (m.group(2) or '').rstrip('/')
    if path not in ('/search/vacancy', '/search/vacancy/rss'):
        raise ValueError('путь не /search/vacancy: ' + path)
    parts, has_order = [], False
    for part in (m.group(3) or '').split('&'):
        if part == '':
            continue
        key = part.split('=', 1)[0]
        if key in JUNK:
            continue
        if key == 'order_by':
            has_order = True
        enc = re.sub(rb'[^\x21-\x7e]', lambda b: b'%%%02X' % b.group()[0], part.encode('utf-8'))
        parts.append(enc.decode('ascii'))
    if not has_order:
        parts.append('order_by=publication_time')
    return BASE + '?' + '&'.join(parts)


def feed_name(url):
    query = url.split('?', 1)[1] if '?' in url else ''
    for part in query.split('&'):
        k, _, v = part.partition('=')
        if k == 'text':
            try:
                name = urllib.parse.unquote_plus(v, errors='strict')
            except UnicodeDecodeError:
                break
            name = name.strip(WS)
            return name or 'без текста'
    return 'без текста'


def import_lines(lines):
    """Те же правила, что у FeedImporter: пропуск дублей, нумерация одинаковых имён."""
    seen_urls, names, out, errors = set(), set(), [], []
    for line in lines:
        line = line.strip(WS)
        if line == '' or line.startswith('#'):
            continue
        try:
            url = normalize(line)
        except ValueError as e:
            errors.append(str(e))
            continue
        if url in seen_urls:
            continue
        seen_urls.add(url)
        base = name = feed_name(url)
        n = 1
        while name in names:
            n += 1
            name = '%s %d' % (base, n)
        names.add(name)
        out.append((name, url))
    return out, errors


# ---------- ленты ----------
def raw_items(path):
    root = ET.fromstring(Path(path).read_bytes())
    ch = root.find('channel')
    if ch is None:
        raise ValueError('нет <channel>')
    return [{
        'pubDate': it.findtext('pubDate') or '',
        'title': it.findtext('title') or '',
        'link': it.findtext('link') or '',
        'guid': it.findtext('guid') or '',
        'description': it.findtext('description') or '',
    } for it in ch.findall('item')]


def label(desc, name):
    m = re.search(r'<p>[ \t\r\n]*' + re.escape(name) + r':[ \t\r\n]*(.*?)[ \t\r\n]*</p>', desc, re.S)
    if not m:
        return None
    v = re.sub(r'<[^>]+>', '', m.group(1)).strip(WS)
    return v or None


def created_on(s):
    m = re.search(r'(\d{2})\.(\d{2})\.(\d{4})', s or '')
    if not m:
        return None
    try:
        datetime(int(m.group(3)), int(m.group(2)), int(m.group(1)))
    except ValueError:
        return None
    return '%s-%s-%s' % (m.group(3), m.group(2), m.group(1))


def record(raw):
    link, guid = raw['link'].strip(WS), raw['guid'].strip(WS)
    m = re.search(r'/vacancy/(\d+)', link) or re.search(r'/vacancy/(\d+)', guid)
    if not m:
        return None
    desc = raw['description']
    pub = None
    try:
        pub = datetime.fromisoformat(raw['pubDate'].strip(WS))
    except ValueError:
        pass
    return {
        'hh_id': int(m.group(1)),
        'pub_date': pub.isoformat(timespec='milliseconds') if pub else None,
        'pub_utc': pub.astimezone(timezone.utc).strftime('%Y-%m-%dT%H:%M:%S.') + '%03dZ' % (pub.microsecond // 1000) if pub else None,
        'created_on': created_on(label(desc, 'Создана')),
        'title': raw['title'].strip(WS),
        'employer': label(desc, 'Вакансия компании'),
        'region': label(desc, 'Регион'),
        'salary_text': label(desc, 'Предполагаемый уровень месячного дохода'),
        'url': link or guid,
        'raw_description': desc,
    }


def window(records, items_count):
    ms = []
    for r in records:
        if r['pub_utc']:
            d = datetime.fromisoformat(r['pub_utc'].replace('Z', '+00:00'))
            ms.append(int(d.timestamp()) * 1000 + d.microsecond // 1000)
    if not ms:
        return {'count': items_count, 'dated': 0, 'newest': None, 'oldest': None, 'span_seconds': None}
    fmt = lambda t: datetime.fromtimestamp(t // 1000, timezone.utc).strftime('%Y-%m-%dT%H:%M:%S') + '.%03dZ' % (t % 1000)
    return {'count': items_count, 'dated': len(ms), 'newest': fmt(max(ms)), 'oldest': fmt(min(ms)),
            'span_seconds': (max(ms) - min(ms)) / 1000}


def dumps(o):
    return json.dumps(o, ensure_ascii=False, sort_keys=True, separators=(',', ':'))


def main(argv):
    mode, target = argv[1], argv[2]
    if mode == 'urls':
        lines = Path(target).read_text(encoding='utf-8').split('\n')
        out, errors = import_lines(lines)
        for name, url in out:
            print(dumps({'name': name, 'url': url}))
        for e in errors:
            print(dumps({'error': e}))
        return
    files = sorted(Path(target).glob('feed-*.xml'))
    if mode == 'dump-raw':
        print(json.dumps({f.name: raw_items(f) for f in files}, ensure_ascii=False, indent=1))
        return
    for f in files:
        items = raw_items(f)
        recs = [r for r in map(record, items) if r]
        if mode == 'parse':
            for i, r in enumerate(recs):
                print(dumps({'file': f.name, 'idx': i, **r}))
        elif mode == 'window':
            print(dumps({'file': f.name, **window(recs, len(items))}))
        else:
            raise SystemExit('режимы: parse | window | urls | dump-raw')


if __name__ == '__main__':
    main(sys.argv)
