#!/usr/bin/env python3
"""The software factory's tool. See FACTORY.md. Run by the main session, never by builders or reviewers."""
import argparse, base64, datetime, html, json, os, pathlib, re, shutil, subprocess, sys, time

HERE = pathlib.Path(__file__).resolve().parent
W = pathlib.Path(os.environ.get('FACTORY_HOME', pathlib.Path.home() / 'Desktop/Personal/nt-factory'))
MAIN = W.parent / 'nt'
REPO, OWNER, PROJECT = 'isra00/neo-transposer', 'isra00', 3
LOG = '🤖 Factory log'
SPEC = '🤖 Triage · Spec'
COLUMNS = ['Pool', 'Spec review', 'Ready', 'Building', 'Checking', 'Acceptance', 'Ready for deploy', 'Verify in prod', 'Done']
# Every move an agent may make. All the others belong to the maintainer.
MOVES = {
    ('Pool', 'Spec review'): 'Triage',
    ('Ready', 'Building'): 'Builder',
    ('Building', 'Checking'): 'Builder',
    ('Checking', 'Building'): 'Reviewer',
    ('Checking', 'Acceptance'): 'Reviewer',
    ('Ready for deploy', 'Acceptance'): 'Deployer',
    ('Ready for deploy', 'Verify in prod'): 'Deployer',
}
# A builder's branch that touches these is not published without --allow-protected.
PROTECTED = ('.github/', '.githooks/', 'factory/', 'FACTORY.md', 'CLAUDE.md', 'Dockerfile', 'Makefile', 'build/')


def die(msg):
    sys.exit(f'factory: {msg}')


def run(*cmd, inp=None, check=True, **kw):
    r = subprocess.run([str(c) for c in cmd], input=inp, capture_output=True, text=True, **kw)
    if check and r.returncode:
        die(f'{" ".join(map(str, cmd[:4]))} failed: {(r.stderr or r.stdout).strip()[-800:]}')
    return r.stdout


# ---- GitHub, always as the personal account ----------------------------------------------------

def gh_env():
    return {k: v for k, v in os.environ.items() if k not in ('GH_TOKEN', 'GITHUB_TOKEN')}


def gh(*a, inp=None):
    return run('gh', *a, inp=inp, env=gh_env())


def gql(query, **variables):
    return json.loads(gh('api', 'graphql', '--input', '-', inp=json.dumps({'query': query, 'variables': variables})))['data']


def assert_account():
    if gh('api', 'user', '--jq', '.login').strip() != OWNER:
        die(f'gh is not logged in as {OWNER}')


def card(n):
    q = '''query($n:Int!){repository(owner:"isra00",name:"neo-transposer"){issue(number:$n){title url projectItems(first:10){nodes{
      id project{id number} fieldValueByName(name:"Status"){... on ProjectV2ItemFieldSingleSelectValue{name field{... on ProjectV2SingleSelectField{id options{id name}}}}}}}}}}'''
    issue = gql(q, n=n)['repository']['issue']
    for item in issue['projectItems']['nodes']:
        if item['project']['number'] == PROJECT and item['fieldValueByName']:
            return {'title': issue['title'], 'url': issue['url'], 'item': item['id'], 'project': item['project']['id'],
                    'status': item['fieldValueByName']['name'], 'field': item['fieldValueByName']['field']}
    die(f'#{n} is not on the board')


def comments(n):
    """Only the owner's comments: anyone can comment on a public repo."""
    pages = json.loads(gh('api', '--paginate', '--slurp', f'repos/{REPO}/issues/{n}/comments?per_page=100'))
    return [c for page in pages for c in page if c['user']['login'] == OWNER]


def write_log(n, line):
    stamp = datetime.datetime.now().strftime('%Y-%m-%d %H:%M')
    log = next((c for c in comments(n) if c['body'].startswith(LOG)), None)
    if log:
        gh('api', '-X', 'PATCH', f'repos/{REPO}/issues/comments/{log["id"]}', '--input', '-',
           inp=json.dumps({'body': f'{log["body"]}\n- {stamp} {line}'}))
    else:
        gh('issue', 'comment', n, '-R', REPO, '--body', f'{LOG}\n\n- {stamp} {line}')


def move(n, to, note=''):
    assert_account()
    c = card(n)
    role = MOVES.get((c['status'], to))
    if not role:
        die(f'agents may not move #{n} from "{c["status"]}" to "{to}"')
    option = next(o['id'] for o in c['field']['options'] if o['name'] == to)
    # Logged first: a move without its log line would look like the maintainer's.
    write_log(n, f'{role}: {c["status"]} → {to}{" · " + note if note else ""}')
    gql('mutation($p:ID!,$i:ID!,$f:ID!,$o:String!){updateProjectV2ItemFieldValue(input:{projectId:$p,itemId:$i,fieldId:$f,'
        'value:{singleSelectOptionId:$o}}){clientMutationId}}', p=c['project'], i=c['item'], f=c['field']['id'], o=option)
    print(f'#{n}: {c["status"]} → {to}')


def cmd_move(a):
    if a.column == 'Acceptance' and card(a.issue)['status'] == 'Checking':
        pr = pull(a.issue) or die('no open PR')
        if pr['headRefOid'] != head(a.issue):
            die('the PR is not at the reviewed commit; run publish again')
        verdict = json.loads((task(a.issue) / '.review/verdict.json').read_text())
        if verdict.get('verdict') != 'pass' or verdict.get('commit') != pr['headRefOid']:
            die('the reviewer has not passed this commit')
        bad = [c['name'] for c in json.loads(gh('pr', 'view', pr['number'], '-R', REPO, '--json', 'statusCheckRollup'))['statusCheckRollup']
               if c.get('conclusion') not in ('SUCCESS', 'NEUTRAL', 'SKIPPED')]
        if bad:
            die(f'CI is not green: {", ".join(bad)}')
        a.note = f'commit {pr["headRefOid"]}'
    move(a.issue, a.column, a.note)


def cmd_board(a):
    items = json.loads(gh('project', 'item-list', PROJECT, '--owner', OWNER, '-L', '300', '--format', 'json'))['items']
    for col in COLUMNS:
        for i in items:
            if i.get('status') == col and (a.all or col not in ('Pool', 'Done')):
                print(f'{col:17} #{i["content"]["number"]} {i["title"]}')


def cmd_spec(a):
    """Posts a spec and moves the card to Spec review."""
    assert_account()
    if card(a.issue)['status'] != 'Pool':
        die('the card is not in Pool')
    gh('issue', 'comment', a.issue, '-R', REPO, '--body', f'{SPEC}\n\n{pathlib.Path(a.file).read_text()}')
    move(a.issue, 'Spec review')


def cmd_deploycheck(a):
    """Is this card really cleared for deploy, and is the PR still what was accepted?"""
    assert_account()
    for n in a.issues:
        if card(n)['status'] != 'Ready for deploy':
            die(f'#{n} is not in Ready for deploy')
        log = next((c['body'] for c in comments(n) if c['body'].startswith(LOG)), '')
        if re.search(r'→ Ready for deploy', log):
            die(f'#{n} was moved to Ready for deploy by an agent')
        accepted = re.findall(r'→ Acceptance · commit ([0-9a-f]{40})', log)
        pr = pull(n) or die(f'#{n} has no open PR')
        if not accepted or accepted[-1] != pr['headRefOid']:
            die(f'#{n}: the PR changed after it went to Acceptance. Move it back there.')
        files = json.loads(gh('pr', 'view', pr['number'], '-R', REPO, '--json', 'files'))['files']
        migration = any(f['path'].startswith('database/migrations/') for f in files)
        print(f'#{n} OK: PR {pr["number"]}, {pr["headRefOid"][:7]}{" · HAS A MIGRATION: deploy it alone" if migration else ""}')


# ---- Local copies ------------------------------------------------------------------------------

def task(n):
    return W / 'tasks' / str(n)


def port(n):
    return 8000 + n


def head(n):
    return run('git', '-C', task(n), 'rev-parse', f'refs/heads/factory/{n}').strip()


def running(name):
    return run('docker', 'inspect', '-f', '{{.State.Running}}', name, check=False).strip() == 'true'


def infra():
    if not run('docker', 'network', 'ls', '-q', '-f', 'name=^factory$').strip():
        run('docker', 'network', 'create', 'factory')
    if not running('factory-mysql'):
        run('docker', 'run', '--rm', '-d', '--name', 'factory-mysql', '--network', 'factory', '--platform', 'linux/x86_64',
            '-e', 'MYSQL_ROOT_PASSWORD=root', 'mysql:8.3')
    if not running('factory-selenium'):
        run('docker', 'run', '--rm', '-d', '--name', 'factory-selenium', '--network', 'factory', '--shm-size=2g',
            '-e', 'SE_NODE_MAX_SESSIONS=4', '-e', 'SE_NODE_OVERRIDE_MAX_SESSIONS=true', 'selenium/standalone-chrome')
    for _ in range(90):
        # Over TCP: during its first start MySQL runs a temporary server that only listens on the socket.
        if subprocess.run(['docker', 'exec', 'factory-mysql', 'mysql', '-h127.0.0.1', '-uroot', '-proot', '-e', 'SELECT 1'], capture_output=True).returncode == 0:
            return
        time.sleep(1)
    die('MySQL did not start')


def sql(statement, db=None, inp=None):
    return run('docker', 'exec', '-i', 'factory-mysql', 'mysql', '-uroot', '-proot', *([db] if db else []), *(['-e', statement] if statement else []), inp=inp)


def cmd_up(a):
    n, d = a.issue, task(a.issue)
    if not d.exists():
        d.parent.mkdir(parents=True, exist_ok=True)
        run('git', 'clone', '-q', f'https://github.com/{REPO}.git', d)
        run('git', '-C', d, 'switch', '-qc', f'factory/{n}')
        for k, v in (('user.name', 'isra00'), ('user.email', '94328+isra00@users.noreply.github.com')):
            run('git', '-C', d, 'config', k, v)
        with open(d / '.git/info/exclude', 'a') as f:
            f.write('/.review/\n')
        (d / '.review').mkdir()
        run('cp', '-cR', MAIN / 'vendor', d / 'vendor')
        shutil.copy(MAIN / 'GeoLite2-Country.mmdb', d)
    infra()
    dbs = f'nt_{n}', f'nt_{n}_it'
    if a.reset or not sql(f"SHOW DATABASES LIKE '{dbs[0]}'"):
        for db in dbs:
            sql(f"DROP DATABASE IF EXISTS {db}; CREATE DATABASE {db} COLLATE 'utf8_general_ci'")
            sql(None, db, (d / 'create_tables.sql').read_text())
        sql(None, dbs[0], (d / 'song_data.sql').read_text())
    name = f'factory-app-{n}'
    if not running(name):
        env = {'APP_KEY': 'base64:' + 'A' * 43 + '=', 'APP_ENV': 'testing', 'NT_DB_HOST': 'factory-mysql', 'NT_DB_USER': 'root',
               'NT_DB_PASSWORD': 'root', 'NT_DB_DATABASE': dbs[0], 'NT_DB_DATABASE_INTEGRATION': dbs[1], 'NT_DEBUG': '1',
               'NT_ADMIN_USERNAME': 'unused', 'NT_ADMIN_PASSWORD': 'unused', 'NT_ANALYTICS_ID': 'UA-xxxxxxxx-1', 'XDEBUG_MODE': 'off'}
        run('docker', 'run', '--rm', '-d', '--name', name, '--network', 'factory', '-p', f'127.0.0.1:{port(n)}:80',
            *(x for k, v in env.items() for x in ('-e', f'{k}={v}')), '-v', f'{d}:/var/www/html', 'transposer:latest-dev')
        if (d / 'composer.lock').read_bytes() != (MAIN / 'composer.lock').read_bytes():
            run('docker', 'exec', name, 'composer.phar', 'install', '--no-interaction', '--no-progress')
        else:
            run('docker', 'exec', name, 'composer.phar', 'dump-autoload', '--no-interaction', '-q')
    print(f'#{n}: http://localhost:{port(n)}  {d}')


def cmd_down(a):
    """Stops containers. The clones stay."""
    names = [f'factory-app-{n}' for n in a.issues] or run('docker', 'ps', '--filter', 'name=^factory-', '--format', '{{.Names}}').split()
    for name in names:
        run('docker', 'stop', name, check=False)
        print('stopped', name)


# ---- Agents ------------------------------------------------------------------------------------

def settings(n, role):
    home, d = str(pathlib.Path.home()), str(task(n))
    s = json.loads((HERE / 'agent-settings.json').read_text().replace('$HOME', home).replace('$TASK', d).replace('$ISSUE', str(n)))
    if role == 'reviewer':  # Reads the code, and writes only its verdict
        s['permissions']['allow'] = [r for r in s['permissions']['allow'] if not r.startswith(('Edit', 'Write'))] + [f'Edit(/{d}/.review/verdict.json)']
        s['sandbox']['filesystem']['denyWrite'] = [d + '/' + p for p in os.listdir(d) if p != '.review']
    f = W / 'state' / f'{n}-{role}.settings.json'
    f.write_text(json.dumps(s, indent=1))
    return f


def install_bin():
    """Agents run these copies, which they can't write to."""
    for sub in ('bin', 'state'):
        (W / sub).mkdir(parents=True, exist_ok=True)
    for f in ('factory-dev', 'browse.py'):
        shutil.copy(HERE / f, W / 'bin' / f)
        os.chmod(W / 'bin' / f, 0o755)


def cmd_agent(a):
    n, d = a.issue, task(a.issue)
    if not running(f'factory-app-{n}'):
        die(f'start the local copy first: factory.py up {n}')
    install_bin()
    if a.prompt:
        brief = pathlib.Path(a.prompt).read_text()
    else:
        own = comments(n)
        spec = next((c['body'] for c in reversed(own) if c['body'].startswith(SPEC)), None) or die(f'#{n} has no spec')
        later = [c['body'] for c in own if not c['body'].startswith('🤖')]
        issue = json.loads(gh('issue', 'view', n, '-R', REPO, '--json', 'title'))
        brief = f'# Task: #{n} {issue["title"]}\n\n{spec}\n'
        if later:
            brief += '\n## Comments from the maintainer\n\n' + '\n\n---\n\n'.join(later)
    if a.feedback:
        brief += '\n\n## Sent back to you\n\n' + pathlib.Path(a.feedback).read_text()
    role = (HERE / 'roles' / f'{a.role}.md').read_text().replace('$ISSUE', str(n)).replace('$PORT', str(port(n)))
    env = {k: os.environ[k] for k in ('HOME', 'PATH', 'USER', 'LANG', 'TMPDIR', 'SHELL') if k in os.environ}
    # By name, not by full path: the sandbox only lets excluded commands out when called by name.
    env['PATH'] = f'{W}/bin:{env["PATH"]}'
    log = W / 'state' / f'{n}-{a.role}-{datetime.datetime.now():%m%d-%H%M%S}.jsonl'
    with open(log, 'w') as out:
        r = subprocess.run(['claude', '-p', '--settings', str(settings(n, a.role)), '--permission-mode', 'dontAsk', '--strict-mcp-config',
                            '--append-system-prompt', role, '--output-format', 'stream-json', '--verbose', '--max-budget-usd', str(a.budget)],
                           input=brief, stdout=out, stderr=subprocess.STDOUT, text=True, cwd=d, env=env)
    events = [json.loads(l) for l in log.read_text().splitlines() if l.startswith('{')]
    last = next((e for e in reversed(events) if e.get('type') == 'result'), {})
    print(f'exit {r.returncode} · {last.get("subtype")} · {last.get("num_turns")} turns · {(last.get("duration_ms") or 0) // 1000}s · log {log}')
    for x in last.get('permission_denials', []):
        print('denied:', x.get('tool_name'), json.dumps(x.get('tool_input'))[:160])
    print(last.get('result') or 'No result: see the log')
    if r.returncode or last.get('subtype') != 'success':
        sys.exit(1)


# ---- PR and review page ------------------------------------------------------------------------

def pull(n):
    prs = json.loads(gh('pr', 'list', '-R', REPO, '--head', f'factory/{n}', '--state', 'open', '--json', 'number,url,headRefOid,headRepositoryOwner'))
    return next((p for p in prs if p['headRepositoryOwner']['login'] == OWNER), None)


def review(n):
    f = task(n) / '.review/review.json'
    return json.loads(f.read_text()) if f.exists() else die(f'#{n} has no .review/review.json')


def hub():
    """A clean repository to push from: a builder could have changed the config or hooks of its own clone."""
    h = W / 'hub.git'
    if not h.exists():
        run('git', 'clone', '-q', '--bare', f'https://github.com/{REPO}.git', h)
    return h


def cmd_publish(a):
    """Pushes the builder's commits and opens or updates the PR."""
    assert_account()
    n, r, h, b = a.issue, review(a.issue), hub(), f'factory/{a.issue}'
    run('git', '-C', h, 'fetch', '-q', 'origin', '+refs/heads/master:refs/heads/master')
    run('git', '-C', h, 'fetch', '-q', task(n), f'+refs/heads/{b}:refs/heads/{b}')
    files = run('git', '-C', h, 'diff', '--name-only', f'master...{b}').split()
    if not files:
        die('the branch has no changes')
    bad = [f for f in files if f.startswith(PROTECTED)]
    if bad and not a.allow_protected:
        die(f'protected files changed: {", ".join(bad)}')
    run('git', '-C', h, '-c', 'credential.helper=', '-c', 'credential.helper=!gh auth git-credential', 'push', '-q', '--force-with-lease' if a.force else '-q',
        'origin', f'{b}:{b}', env=gh_env())
    lines = [f'🤖 Builder · #{n}', '', r['summary'], '', f'Closes #{n}', '', '## Acceptance criteria', '']
    lines += [f'- [x] {c["criterion"]}  \n  Proof: {c["proof"]}' for c in r['criteria']]
    lines += ['', '## What could break', '', r['risks'], '', '## How to undo it', '', r['undo'], '', '## Unsure about or left out', '', r['unsure'],
              '', '🤖 Generated with [Claude Code](https://claude.com/claude-code)']
    body, pr = '\n'.join(lines), pull(n)
    if pr:
        gh('api', '-X', 'PATCH', f'repos/{REPO}/pulls/{pr["number"]}', '--input', '-', inp=json.dumps({'title': r['title'], 'body': body}))
        print(pr['url'])
    else:
        print(gh('pr', 'create', '-R', REPO, '--base', 'master', '--head', b, '--title', r['title'], '--body', body).strip())


def img(d, name):
    f = (d / name).resolve()
    if f.parent != d.resolve() or f.suffix != '.png' or not f.exists():
        die(f'bad image name in review.json: {name}')
    return f'<img alt="{html.escape(name)}" src="data:image/png;base64,{base64.b64encode(f.read_bytes()).decode()}">'


def cmd_page(a):
    """Builds the review page from the builder's and reviewer's files."""
    n, d, e = a.issue, task(a.issue) / '.review', html.escape
    r, pr = review(n), pull(n)
    v = json.loads((d / 'verdict.json').read_text()) if (d / 'verdict.json').exists() else None
    out = [f'<h1>{e(r["title"])}</h1><p class="lead">{e(r["summary"])}</p><p><a class="go" href="http://localhost:{port(n)}{e(r.get("path", "/"))}">Open the local copy</a>'
           f'<a href="https://github.com/{REPO}/issues/{n}">Issue #{n}</a>' + (f'<a href="{pr["url"]}">PR #{pr["number"]}</a>' if pr else '') + '</p>',
           '<h2>Try it</h2><ol>' + ''.join(f'<li>{e(s)}</li>' for s in r['try']) + '</ol>', '<h2>Acceptance criteria</h2>']
    for c in r['criteria']:
        pics = ''.join(f'<figure><figcaption>{e(s["label"])}</figcaption>{img(d, s["file"])}</figure>' for s in c.get('images', []))
        out.append(f'<section><h3>{e(c["criterion"])}</h3><p>{e(c["proof"])}</p><div class="pics">{pics}</div></section>')
    for c in r.get('code', []):
        out.append(f'<section><h3>{e(c["title"])}</h3><pre>{e(c["text"])}</pre></section>')
    out.append(f'<h2>Before you accept</h2><h3>What could break</h3><p>{e(r["risks"])}</p><h3>How to undo it</h3><p>{e(r["undo"])}</p><h3>Unsure about or left out</h3><p>{e(r["unsure"])}</p>')
    out.append('<h2>Independent review</h2>' + (f'<p><strong>{e(v["verdict"])}</strong>: {e(v["summary"])}</p><ul>' + ''.join(f'<li>{e(x)}</li>' for x in v['findings']) + '</ul>' if v else '<p>Not reviewed yet.</p>'))
    f = W / 'review' / f'{n}.html'
    f.parent.mkdir(exist_ok=True)
    f.write_text((HERE / 'page.html').read_text().replace('$TITLE', e(f'#{n} {r["title"]}')).replace('$BODY', '\n'.join(out)))
    print(f'file://{f}')


p = argparse.ArgumentParser(description=__doc__)
s = p.add_subparsers(required=True)


def command(name, fn, *args):
    c = s.add_parser(name, help=(fn.__doc__ or '').strip())
    c.set_defaults(fn=fn)
    for flags, kw in args:
        c.add_argument(*flags, **kw)


issue, issues = (['issue'], {'type': int}), lambda nargs: (['issues'], {'type': int, 'nargs': nargs})
flag = lambda name: ([name], {'action': 'store_true'})
command('board', cmd_board, flag('--all'))
command('spec', cmd_spec, issue, (['file'], {}))
command('move', cmd_move, issue, (['column'], {'choices': COLUMNS}), (['--note'], {'default': ''}))
command('up', cmd_up, issue, flag('--reset'))
command('down', cmd_down, issues('*'))
command('agent', cmd_agent, (['role'], {'choices': ['builder', 'reviewer']}), issue, (['--feedback'], {}), (['--prompt'], {}), (['--budget'], {'type': float, 'default': 15}))
command('publish', cmd_publish, issue, flag('--allow-protected'), flag('--force'))
command('page', cmd_page, issue)
command('deploycheck', cmd_deploycheck, issues('+'))
if __name__ == '__main__':
    a = p.parse_args()
    a.fn(a)
