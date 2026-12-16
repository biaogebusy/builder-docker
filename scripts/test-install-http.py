"""Exercise a disposable real CMS through its HTTP and OAuth interfaces."""
import base64
import hashlib
import http.cookiejar
import json
import secrets
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser
from pathlib import Path

env = dict(line.split('=', 1) for line in Path('.env').read_text().splitlines() if '=' in line and not line.startswith('#'))
base = 'http://localhost:' + env['PROJECT_PORT']

class Redirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not newurl.startswith(base + '/'):
            return None
        return super().redirect_request(req, fp, code, msg, headers, newurl)

def client():
    return urllib.request.build_opener(Redirect(), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

anon, browser = client(), client()

def request(opener, path, data=None, headers=None, method=None):
    url = path if path.startswith('http') else base + path
    req = urllib.request.Request(url, data=data, headers=headers or {}, method=method)
    try:
        r = opener.open(req, timeout=30)
    except urllib.error.HTTPError as error:
        r = error
    return r.code, r.headers, r.read().decode()

class Form(HTMLParser):
    def __init__(self, html, form_id):
        super().__init__(); self.active = False; self.values = {}; self.buttons = []
        self.feed(html)
    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form': self.active = a.get('id') in ('user-login-form', 'simple-oauth-authorize-form')
        if self.active and tag == 'input' and 'name' in a:
            if a.get('type') == 'submit': self.buttons.append((a['name'], a.get('value', '')))
            elif a.get('type') not in ('checkbox', 'radio'): self.values[a['name']] = a.get('value', '')
    def handle_endtag(self, tag):
        if tag == 'form': self.active = False

for attempt in range(30):
    try:
        if request(anon, '/user/login')[0] == 200: break
    except (OSError, urllib.error.URLError): pass
    time.sleep(1)
else: raise AssertionError('CMS HTTP readiness')

for path, field in [('/core/base', 'login'), ('/core/builder', 'newSection'), ('/core/branding', 'header'), ('/', 'body'), ('/builder/default-page', 'body')]:
    status, _, body = request(anon, '/api/v3/landingPage?' + urllib.parse.urlencode({'content': path, 'public': 1}))
    assert status == 200 and field in json.loads(body), (path, status)
status, _, body = request(anon, '/api/v3/node/component')
def component_count(value):
    if isinstance(value, dict): return len(value.get('child', [])) + sum(component_count(x) for k, x in value.items() if k != 'child')
    if isinstance(value, list): return sum(component_count(x) for x in value)
    return 0
seed_path = Path('private/baseline/baseline-seed.json')
seed = json.loads(seed_path.read_text() if seed_path.exists() else Path('init.d/baseline.json').read_text())
expected_count = sum(len(item.get('categories', [2])) for item in seed['components'])
assert status == 200 and component_count(json.loads(body)) == expected_count, 'component catalog'
def catalog_items(value):
    if isinstance(value, list):
        for item in value: yield from catalog_items(item)
    elif isinstance(value, dict):
        for item in value.get('child', []): yield (int(value['id']), int(item['id'])), item
        yield from catalog_items(value.get('elements', []))
actual = dict(catalog_items(json.loads(body)))
expected = {(int(category), index + 6): component for index, component in enumerate(seed['components'])
    for category in component.get('categories', [2])}
assert actual.keys() == expected.keys(), 'component category membership'
for key, component in expected.items():
    assert actual[key]['content'] == component['content'] and actual[key]['label'] == component['label'], 'complete component data'
    assert (actual[key].get('icon') or '') == component['icon'] and (actual[key].get('mark') or '') == component.get('mark', ''), 'component metadata'
print(f'五项公共配置与页面读取、{expected_count} 个组件目录条目通过。')

status, _, body = request(browser, '/user/login')
form = Form(body, 'user-login-form')
assert form.values.get('form_id') == 'user_login_form'
form.values.update(name='root', **{'pass': env['SITE_PASSWORD']})
form.values.update([form.buttons[0]])
status, _, body = request(browser, '/user/login', urllib.parse.urlencode(form.values).encode())
assert status == 200 and 'user-login-form' not in body, 'root login'
print('安装生成的 root 密码登录通过。')

def authorization_code(verifier):
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip('=')
    state = secrets.token_hex(16)
    path = '/oauth/authorize?' + urllib.parse.urlencode({'response_type': 'code', 'client_id': env['OAUTH_CLIENT_ID'],
        'redirect_uri': env['FRONTEND_ORIGIN'] + '/me/login/callback', 'scope': 'webmaster',
        'code_challenge': challenge, 'code_challenge_method': 'S256', 'state': state})
    status, headers, body = request(browser, path)
    if status == 200:
        form = Form(body, 'simple-oauth-authorize-form')
        assert form.values.get('form_id') == 'simple_oauth_authorize_form', 'OAuth consent form'
        form.values.update([form.buttons[0]])
        status, headers, _ = request(browser, path, urllib.parse.urlencode(form.values).encode())
    assert status in (302, 303), 'OAuth authorization response'
    query = urllib.parse.parse_qs(urllib.parse.urlparse(headers['Location']).query)
    assert query.get('state') == [state] and 'code' in query, 'OAuth code and state'
    return query['code'][0]

def token(code, verifier):
    return request(anon, '/oauth/token', urllib.parse.urlencode({'grant_type': 'authorization_code',
        'client_id': env['OAUTH_CLIENT_ID'], 'redirect_uri': env['FRONTEND_ORIGIN'] + '/me/login/callback',
        'code': code, 'code_verifier': verifier}).encode())

verifier = secrets.token_urlsafe(48)
status, _, body = token(authorization_code(verifier), secrets.token_urlsafe(48))
assert status in (400, 401) and 'access_token' not in json.loads(body), 'wrong PKCE verifier'
status, _, body = token(authorization_code(verifier), verifier)
assert status == 200, 'correct PKCE verifier'
access_token = json.loads(body)['access_token']
headers = {'Content-Type': 'application/vnd.api+json', 'Accept': 'application/vnd.api+json'}
payload = json.dumps({'data': {'type': 'node--json', 'attributes': {'title': 'Disposable installation test',
    'body': {'value': '{"body":[]}', 'format': 'full_html'}}}}).encode()
status, _, _ = request(anon, '/jsonapi/node/json', payload, headers)
assert status in (401, 403), 'anonymous write denial'
headers['Authorization'] = 'Bearer ' + access_token
status, _, body = request(anon, '/jsonapi/node/json', payload, headers)
assert status == 201, 'authorized JSON API write'
node_id = json.loads(body)['data']['id']
status, _, _ = request(anon, '/jsonapi/node/json/' + node_id, headers=headers, method='DELETE')
assert status == 204, 'authorized cleanup'
print('OAuth PKCE 正误校验、匿名写入拒绝、授权写入与清理通过。')

page = {'title': 'Disposable builder page', 'body': [{'type': 'json', 'attributes': {'body': {
    'type': 'text', 'body': 'Synthetic editor content', 'actions': [], 'bg': {'classes': 'test-background'}}}}]}
status, _, body = request(anon, '/api/v3/landingPage/builder', json.dumps(page).encode(),
    {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + access_token})
result = json.loads(body)
assert status == 200 and result.get('status') is True, 'builder page creation'
nid = result['data']['nid']
status, _, body = request(anon, '/api/v3/landingPage?' + urllib.parse.urlencode({'content': '/node/' + str(nid), 'public': 1}))
assert status == 200 and any(isinstance(item, dict) and item.get('body') == 'Synthetic editor content' and
    item.get('bg', {}).get('classes') == 'test-background' for item in json.loads(body)['body']), 'builder content roundtrip'
print('编辑器创建页面、组件保存与公开读取通过。')
