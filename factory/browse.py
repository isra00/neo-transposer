"""Runs inside the Selenium container. Reads steps as JSON from stdin, prints the screenshots as JSON.

[{"size":"mobile"}, {"goto":"/es/login"}, {"type":["#email","a@example.com"]}, {"click":"button[name=sent]"},
 {"wait":".song-index"}, {"js":"return document.title"}, {"shot":"after-mobile", "full":true}]
"""
import base64, json, sys, time, urllib.error, urllib.request

base, steps = sys.argv[1], json.load(sys.stdin)
ELEMENT = 'element-6066-11e4-a52e-4f735466cecf'


def call(method, path, body=None):
    req = urllib.request.Request('http://localhost:4444' + path, method=method, data=json.dumps(body).encode() if body is not None else None,
                                 headers={'Content-Type': 'application/json'})
    try:
        return json.load(urllib.request.urlopen(req, timeout=60))['value']
    except urllib.error.HTTPError as e:
        raise RuntimeError(json.load(e)['value']['message'].splitlines()[0])


sid = call('POST', '/session', {'capabilities': {'alwaysMatch': {'browserName': 'chrome', 'goog:chromeOptions': {'args': ['--headless=new', '--hide-scrollbars']}}}})['sessionId']
S = '/session/' + sid
out, step = {'shots': {}, 'js': []}, None


def cdp(cmd, **params):
    return call('POST', S + '/goog/cdp/execute', {'cmd': cmd, 'params': params})


def find(css, tries=40):
    for i in range(tries):
        try:
            return call('POST', S + '/element', {'using': 'css selector', 'value': css})[ELEMENT]
        except RuntimeError:
            if i == tries - 1:
                raise
            time.sleep(.25)


def size(name):
    mobile = name == 'mobile'
    cdp('Emulation.setDeviceMetricsOverride', width=390 if mobile else 1280, height=844 if mobile else 800, deviceScaleFactor=2 if mobile else 1, mobile=mobile)
    cdp('Emulation.setTouchEmulationEnabled', enabled=mobile)


try:
    size('desktop')
    for step in steps:
        if 'size' in step: size(step['size'])
        if 'goto' in step: call('POST', S + '/url', {'url': base + step['goto']})
        if 'type' in step: call('POST', f'{S}/element/{find(step["type"][0])}/value', {'text': step['type'][1]})
        if 'click' in step: call('POST', f'{S}/element/{find(step["click"])}/click', {})
        if 'wait' in step: find(step['wait'])
        if 'js' in step: out['js'].append(call('POST', S + '/execute/sync', {'script': step['js'], 'args': []}))
        if 'shot' in step:
            time.sleep(.4)
            call('POST', S + '/execute/sync', {'script': 'document.querySelectorAll(".phpdebugbar").forEach(e => e.remove())', 'args': []})
            out['shots'][step['shot']] = cdp('Page.captureScreenshot', format='png', captureBeyondViewport=bool(step.get('full')))['data']
except Exception as e:
    out['error'] = f'{step}: {e}'
finally:
    call('DELETE', S)
print(json.dumps(out))
