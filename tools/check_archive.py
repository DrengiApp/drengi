"""Verify one Drengi archive or compare two. Exit 0 for success, 1 for differences, 2 for errors."""
import hashlib
import json
import os
import re
import sys
import zipfile


TABLES = ('assets', 'icons', 'source', 'objects', 'manual_rates', 'rate_rules', 'entries', 'history', 'users')
RECEIPTS = ('receipts', 'receipt_rules', 'receipt_files')
EXTENSIONS = {'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'application/pdf': 'pdf'}


def require(condition):
    if not condition:
        raise ValueError


def check(path, number):
    section = 'ZIP'
    try:
        require(os.path.getsize(path) <= 64 * 1024**2)
        with zipfile.ZipFile(path) as archive:
            files = archive.infolist()
            names = {item.filename for item in files}
            require(len(names) == len(files) <= 8192 and sum(item.file_size for item in files) <= 256 * 1024**2)
            section = 'manifest'
            require(archive.getinfo('manifest.json').file_size <= 524288)
            meta = json.loads(archive.read('manifest.json'))
            require(meta['format'] in ('drengi-book/2', 'drengi-book/3', 'drengi-book/4', 'drengi-book/5', 'drengi-book/6', 'drengi-book/7') and isinstance(meta['settings'], dict))
            utc = meta['format'] != 'drengi-book/2'
            version = int(meta['format'].split('/')[1])
            tables = TABLES + RECEIPTS if version >= 4 else TABLES
            if version >= 5:
                tables += ('debt_marks',)
            if version >= 6:
                tables += ('operation_links',)
            if version >= 7:
                tables += ('operation_urls',)
            require(('timezone' in meta['settings']) != utc)
            require(set(meta['files']) == set(tables))
            expected = {'manifest.json', *(table + '.jsonl' for table in tables)}
            meta['settings'].pop('fee_account', None)  # Obsolete budget default, ignored on import.
            result = {'settings': json.dumps(meta['settings'], sort_keys=True, allow_nan=False)}
            counts = []
            assets, icons, objects = set(), set(), {}
            debt_accounts = set()
            authors, users, source, tag_names = {}, set(), set(), {}
            assignments, descriptions = {}, {}
            receipts, attachments, rules = {}, set(), set()
            operations, relations, linked = set(), set(), set()
            has_member = False
            for section in tables:
                raw, content = hashlib.sha256(), hashlib.sha256()
                count = 0
                with archive.open(section + '.jsonl') as stream:
                    while line := stream.readline(8388609):
                        require(len(line) <= 8388608)
                        raw.update(line)
                        row = json.loads(line)
                        require(isinstance(row, dict))
                        if section == 'objects':
                            # Older drengi-book/2 exports omitted empty assignments.
                            row.setdefault('assigned_to', None)
                            account = row['kind'] in ('account', 'folder')
                            text = row.setdefault('description', descriptions.get(row['id'], '') if account else '')
                            require(isinstance(text, str) and len(text) <= 10000 and '\0' not in text and (account or not text))
                        if section == 'icons':
                            added = row.setdefault('created_at', None)
                            require(added is None or re.fullmatch(r'\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?Z', added))
                        if section == 'entries':
                            row.setdefault('mentions', None)
                        # Keep row order, ignoring JSON whitespace and the order of object keys.
                        content.update(json.dumps(row, sort_keys=True, allow_nan=False).encode() + b'\n')
                        count += 1
                        if section in ('assets', 'icons', 'objects', 'users', *RECEIPTS):
                            key = row['id']
                            require(isinstance(key, str) and re.fullmatch(r'[a-zA-Z0-9_-]{1,160}', key))
                        if section == 'assets':
                            require(key not in assets)
                            assets.add(key)
                        elif section == 'icons':
                            name = f'icons/{key}.png'
                            require(key not in icons and row['path'] == name and archive.getinfo(name).file_size <= 524288)
                            png = archive.read(name)
                            require(png.startswith(b'\x89PNG\r\n\x1a\n') and hashlib.sha256(png).hexdigest() == row['sha256'])
                            icons.add(key)
                            expected.add(name)
                        elif section == 'objects':
                            require(key not in objects and (row['icon'] is None or row['icon'] in icons))
                            if utc and row.get('through') is not None:
                                require(row['kind'] == 'account' and re.fullmatch(r'\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ', row['through']))
                            objects[key] = row['kind']
                            if row['kind'] == 'account' and row['debt']:
                                debt_accounts.add(key)
                            if row['kind'] == 'tag':
                                tag_names[key] = row['name']
                            if row['kind'] == 'author':
                                authors[key] = row['name']
                            if row['assigned_to'] is not None:
                                require(row['kind'] == 'author' and isinstance(row['assigned_to'], str))
                                assignments[key] = row['assigned_to']
                        elif section == 'debt_marks':
                            require(set(row) == {'account', 'through', 'created', 'amounts'} and row['account'] in debt_accounts)
                            require(all(re.fullmatch(r'\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ', row[k]) for k in ('through', 'created')))
                            require(row['through'] <= row['created'] and isinstance(row['amounts'], list))
                            units = set()
                            for amount in row['amounts']:
                                require(set(amount) == {'key', 'code', 'name', 'scale', 'minor'})
                                require(re.fullmatch(r'[a-zA-Z0-9_-]{1,160}', amount['key']) and amount['key'] not in units)
                                units.add(amount['key'])
                                require(type(amount['scale']) is int and 0 <= amount['scale'] <= 18)
                                require(isinstance(amount['code'], str) and len(amount['code']) <= 64)
                                require(isinstance(amount['name'], str) and len(amount['name']) <= 160)
                                require(re.fullmatch(r'-?[1-9][0-9]{0,39}', amount['minor']))
                        elif section == 'operation_urls':
                            require(set(row) == {'op', 'urls'} and row['op'] in operations and row['op'] not in linked)
                            linked.add(row['op'])
                            require(isinstance(row['urls'], list) and 1 <= len(row['urls']) <= 32)
                            require(len({link['url'] for link in row['urls']}) == len(row['urls']))
                            for link in row['urls']:
                                require(set(link) == {'url', 'title'} and isinstance(link['title'], str) and len(link['title']) <= 160)
                                require(len(link['url']) <= 4096 and re.fullmatch(r'https?://[^\s/?#@\\]+(?:[/?#][^\s\\]*)?', link['url']))
                        elif section == 'operation_links':
                            pair = (row['op'], row['target_op'])
                            require(set(row) == {'op', 'target_op'} and pair not in relations)
                            require(pair[0] != pair[1] and set(pair) <= operations)
                            relations.add(pair)
                        elif section == 'entries':
                            if row['kind'] != 'opening':
                                operations.add(row['op'])
                            require(objects.get(row['account']) == 'account' and row['asset'] in assets)
                            require(row['author'] is None or row['author'] in authors)
                            require(all(tag in tag_names for tag in row['tags']))
                            links = row['mentions']
                            if links is not None:
                                parts = links['parts']
                                require(isinstance(parts, list) and len(parts) >= 3 and len(parts) % 2 == 1)
                                require(set(links['manual'] + parts[1::2]) == set(row['tags']))
                                require(''.join(f'[{tag_names[s]}]' if i % 2 else s for i, s in enumerate(parts)) == row['note'])
                            require(row['op'] and row['kind'] and re.fullmatch(r'-?[0-9]+', row['minor']))
                        elif section == 'history':
                            require(row.get('actor_id') is None or row['actor_id'] in authors)
                        elif section == 'users':
                            require(key not in users and key in authors and authors[key] == row['name'])
                            require(isinstance(row['name'], str) and isinstance(row['member'], bool))
                            require(('timezone' in row) != utc)
                            has_member |= row['member']
                            users.add(key)
                        elif section == 'source':
                            pair = (row['section'], row['key'])
                            require(pair not in source and isinstance(row['fields'], dict))
                            require(all(v is None or type(v) in (str, int) for v in row['fields'].values()))
                            source.add(pair)
                            fields = row['fields']
                            if pair[0] == 'objects' and fields.get('id') == pair[1] and isinstance(fields.get('description'), str):
                                descriptions[pair[1]] = fields['description']
                        elif section == 'receipts':
                            require(key not in receipts and row['buyer'] in authors and isinstance(row['data']['items'], list))
                            receipts[key] = {}
                        elif section == 'receipt_rules':
                            require(key not in rules and re.fullmatch(r'[0-9a-f]{64}', key))
                            rules.add(key)
                        elif section == 'receipt_files':
                            pages = receipts[row['receipt']]
                            page, size = row['page'], row['bytes']
                            require(type(page) is int and 1 <= page <= 20 and page not in pages)
                            require(type(size) is int and 1 <= size <= 16 * 1024**2 and key not in attachments)
                            require(re.fullmatch(r'[0-9a-f]{64}', row['checksum']))
                            pages[page] = size
                            attachments.add(key)
                            name = f"receipts/{key}.{EXTENSIONS[row['mime']]}"
                            if row['path'] is not None:
                                require(row['path'] == name and archive.getinfo(name).file_size == size)
                                require(hashlib.sha256(archive.read(name)).hexdigest() == row['checksum'])
                                expected.add(name)
                if section == 'objects':
                    ref = meta['settings'].get('fee_category')
                    require(ref is None or isinstance(ref, str) and objects.get(ref) == 'category')
                    tags = meta['settings'].get('exception_tags', [])
                    require(isinstance(tags, list) and all(isinstance(t, str) and objects.get(t) == 'tag' for t in tags)
                            and len(tags) == len(set(tags)))
                    require(all(target in authors and target not in assignments for target in assignments.values()))
                elif section == 'users':
                    require(has_member and users == authors.keys())
                elif section == 'receipt_files':
                    for pages in receipts.values():
                        require(sum(pages.values()) <= 40 * 1024**2 and set(pages) == set(range(1, len(pages) + 1)))
                spec = meta['files'][section]
                require(type(spec['rows']) is int and count == spec['rows'] and raw.hexdigest() == spec['sha256'])
                result[section] = content.digest()
                counts.append(f'{section}={count}')
            section = 'ZIP'
            require(names == expected)
    except Exception:
        # ZIP, JSON and OS errors can contain private names or text from the file.
        print(f'Архив {number} · ошибка проверки раздела {section}', file=sys.stderr)
        raise SystemExit(2) from None
    print(f'Архив {number} · OK · ' + ' '.join(counts))
    return result


if __name__ == '__main__':
    if len(sys.argv) not in (2, 3):
        print('python3 tools/check_archive.py FILE [FILE2]', file=sys.stderr)
        sys.exit(2)
    first = check(sys.argv[1], 1)
    if len(sys.argv) == 3:
        second = check(sys.argv[2], 2)
        changed = [section for section in first | second if first.get(section) != second.get(section)]
        if changed:
            print('Различия в разделах · ' + ', '.join(changed))
            sys.exit(1)
        print('Данные совпадают.')
