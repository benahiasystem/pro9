"""Verify the original tenant HTML via the disposable browser lab only."""
import csv
import http.client
import json
import os
import re
import subprocess
from http.cookies import SimpleCookie
import sys


def inspect(kind, name):
    return json.loads(subprocess.check_output(['docker', kind, 'inspect', name]))[0]


container = os.environ['SAB_QA_CONTAINER']
assert re.fullmatch(r'sab-pgtest-[0-9a-f]{12}-browser', container)
network, = inspect('container', container)['NetworkSettings']['Networks'].values()
assert inspect('network', network['NetworkID'])['Internal']
assert b'BROWSER_FIXTURE http://qa-forma-libre.localhost:' in subprocess.check_output(['docker', 'logs', container])
host = 'piloto.benahia.com'
headers = {'Host': host, 'X-Forwarded-Proto': 'https', 'X-SAB-PWA': '1', 'Accept': 'application/json'}


def request(path, data=None):
    assert path.startswith('/') and not path.startswith('//')
    conn = http.client.HTTPConnection(network['IPAddress'], 8997, timeout=45)
    try:
        conn.request('GET' if data is None else 'POST', path,
                     None if data is None else json.dumps(data), headers)
        response = conn.getresponse()
        body = response.read()
        for name, value in response.getheaders():
            if name.lower() == 'set-cookie':
                for key, cookie in SimpleCookie(value).items():
                    if key.startswith('__Host-sab-pwa-'):
                        headers['Cookie'] = key + '=' + cookie.value
        return response, body
    finally:
        conn.close()


headers['X-CSRF-TOKEN'] = json.loads(request('/sab-ui/contexto')[1])['csrf']
headers['Content-Type'] = 'application/json'
response, raw = request('/sab-ui/login', {'company': 'piloto', 'email': 'qa-forma-libre@example.test',
                                         'password': 'sab-temporal-qa'})
assert response.status == 200
login = json.loads(raw)
headers.update({'X-CSRF-TOKEN': login['csrf'], 'X-SAB-Grant': login['grant'], 'Accept': 'text/html'})
try:
    with open('docs/sab_pwa_verificacion_pantallas.csv') as source:
        paths = {r['ruta_ensayo'].split('#')[0] for r in csv.DictReader(source)
                 if r['perfil'] == 'web' and r['ruta_ensayo']}
    for path in sorted(paths | {'/services', '/persons/suppliers', '/documents/create', '/reports/purchases/general_items'}):
        if re.match(r'^/(mozo|benahiapos|vendeya|contabilidad)(/|$)', path):
            continue
        if len(sys.argv) > 1 and path not in sys.argv[1:]:
            continue
        response, body = request(path)
        view = response.getheader('X-SAB-View') == 'tenant'
        private = 'no-store' in response.getheader('Cache-Control', '')
        layout = b'tenant-app-layout' in body
        print(json.dumps([path, response.status, view, private, layout]), flush=True)
finally:
    assert request('/sab-ui/logout', {})[0].status == 204
