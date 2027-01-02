"""FastCGI client for the disposable two-tenant FPM measurement (stdlib only)."""
import collections
import concurrent.futures
import datetime
import json
import base64
import hashlib
import math
import pathlib
import random
import socket
import struct
import sys
import threading
import time
import uuid

spec = json.loads(pathlib.Path(sys.argv[1]).read_text())
clients = spec['clients']
clock = time.monotonic


def record(kind, data):
    return struct.pack('!BBHHBB', 1, kind, 1, len(data), 0, 0) + data


def encode(n):
    return bytes([n]) if n < 128 else struct.pack('!I', n | 0x80000000)


def fcgi(params, payload):
    fields = b''
    for key, value in params.items():
        name, raw = key.encode(), str(value).encode()
        fields += encode(len(name)) + encode(len(raw)) + name + raw
    stream = record(1, struct.pack('!HB5x', 1, 0)) + record(4, fields) + record(4, b'')
    with socket.create_connection(('127.0.0.1', 9070), 180) as sock:
        sock.sendall(stream)
        for i in range(0, len(payload), 60000):
            sock.sendall(record(5, payload[i:i + 60000]))
        sock.sendall(record(5, b''))
        data = bytearray()
        with sock.makefile('rb') as pipe:
            while True:
                version, kind, rid, size, padding, _ = struct.unpack('!BBHHBB', pipe.read(8))
                content = pipe.read(size)
                pipe.read(padding)
                if kind == 3:
                    break
                if kind == 6:
                    data.extend(content)
    head, body = bytes(data).split(b'\r\n\r\n', 1)
    headers = {}
    for line in head.decode('latin1').split('\r\n'):
        key, _, val = line.partition(':')
        headers[key.lower()] = val.strip()
    return int(headers.get('status', '200').split()[0]), headers, body


def query(actor, uri, payload=None, host=None):
    host = host or spec['host']
    web = not uri.startswith('/api/')
    method = 'GET' if payload is None else 'POST'
    raw = b'' if payload is None else json.dumps(payload, separators=(',', ':')).encode()
    params = {
        'SCRIPT_FILENAME': spec['router'], 'SCRIPT_NAME': '/index.php', 'DOCUMENT_ROOT': '/var/www/sab/public',
        'REQUEST_METHOD': method, 'REQUEST_URI': uri, 'QUERY_STRING': uri.partition('?')[2],
        'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_PORT': 80, 'SERVER_NAME': host, 'HTTP_HOST': host,
        'SERVER_ADDR': '127.0.0.1', 'REMOTE_ADDR': '10.2.{}.{}'.format(1 if spec['member']=='a' else 2, actor['user']), 'GATEWAY_INTERFACE': 'CGI/1.1',
        'HTTP_ACCEPT': 'application/json', 'CONTENT_TYPE': 'application/json', 'CONTENT_LENGTH': len(raw),
        'HTTP_X_REQUESTED_WITH': 'XMLHttpRequest', 'SAB_EXACT_HTTP_FIXTURE': spec['fixture'],
        'HTTP_X_BENAHIA_DEVICE': actor['device'], 'HTTP_IDEMPOTENCY_KEY': str(uuid.uuid4()),
    }
    if uri == '/api/sellnow/sales':
        params['HTTP_X_BENAHIA_DEFER_PDF']='1'
        params['HTTP_X_BENAHIA_TICKET_WIDTH']=str(actor['width'])
    if uri.startswith('/api/sellnow/sales/'):
        params['HTTP_X_BENAHIA_INCLUDE_TICKET']='1'
        params['HTTP_X_BENAHIA_TICKET_WIDTH']=str(actor['width'])
    if web:
        params['HTTP_COOKIE'] = actor['cookie']
    else:
        params['HTTP_AUTHORIZATION'] = 'Bearer ' + actor['key' if uri.startswith('/api/v1/') else 'token']
    t = clock()
    status, headers, response = fcgi(params, raw)
    elapsed = (clock()-t)*1000
    if uri.endswith('/download') and status == 200:
        return hashlib.sha256(response).hexdigest(),elapsed,headers,len(response)
    if host != spec['host']:
        if status != 401:
            raise RuntimeError('Credencial de otra empresa: HTTP %d' % status)
        return
    if status not in (200, 202):
        raise RuntimeError('%s %s HTTP %d' % (method, uri.partition('?')[0].partition('/download-tray/')[0], status))
    return json.loads(response), elapsed, headers, len(response)+len(raw)


def sale(actor):
    today = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=-4)))
    payload = dict(spec['template'],user_id=actor['user'])
    payload['date_of_issue'] = today.date().isoformat()
    pay = dict(payload['payments'][0])
    pay.update(operation_key=str(uuid.uuid4()), date_of_payment=payload['date_of_issue'])
    payload['payments'] = [pay]
    return dict(client_sale_id=str(uuid.uuid4()), device_id=actor['device'], recorded_at=today.isoformat(timespec='seconds'),
                cash_id=actor['cash'], kind='sale_note', payload=payload)


def verify(ack, draft):
    if ack.get('data', {}).get('status') != 'confirmed':
        raise RuntimeError('Venta sin confirmar: '+str(ack.get('code')))
    if ack['data']['client_sale_id'] != draft['client_sale_id'] or ack['data']['cash_id'] != draft['cash_id']:
        raise RuntimeError('La confirmación corresponde a otra venta o caja')
    return ack['data']['result']['data']['id']



samples = collections.defaultdict(list)
failed = collections.Counter()
downloads = []
close_times = []
ticket_times = collections.defaultdict(list)
tickets = collections.Counter()

receipts = set()
batches = []
minutes = collections.defaultdict(list)
barrier = threading.Barrier(len(clients))
stop = threading.Event()
sampled = []
log = pathlib.Path(spec['progress'])


def measure(category, actor, route, body=None):
    try:
        data, elapsed, headers, transferred = query(actor, route, body)
        perf = lambda k: float(headers['x-sab-test-'+k])
        cpu = perf('boot-cpu-ms') + perf('handler-cpu-ms')
        samples[category].append((elapsed, cpu, transferred, perf('queries'), perf('sql-ms'), perf('peak-memory')))
        minutes[(int((clock()-anchor)/60),category)].append(elapsed)
        return data
    except Exception:
        failed[category] += 1
        raise


def export(actor):
    start = clock()
    dates = dict(date_start=spec['day'],date_end=spec['day'])
    job = measure('export',actor,'/api/v1/reports/documents/export',dates)['data']
    path = '/api/v1/download-tray/'+job['public_id']
    for _ in range(30):
        time.sleep(1)
        row = measure('tray',actor,path)['data']
        if row['status'] == 'ready':
            if row['rows'] != 10000 or len(row['checksum']) != 64:
                raise ValueError('Exportación incompleta')
            digest = measure('download',actor,path+'/download')
            if digest != row['checksum']:
                raise ValueError('Descarga de otro archivo')
            downloads.append((clock()-start)*1000)
            return
    raise RuntimeError('Trabajo sin completar')


def register(data, draft):
    doc = verify(data, draft)
    if doc in receipts:
        raise RuntimeError('Venta duplicada')
    receipts.add(doc)
    return doc


def sync(actor, n):
    body = {'sales':[sale(actor) for _ in range(n)]}
    issued = clock()
    rows = measure('batch_'+str(n),actor,'/api/sellnow/sync/batch',body)['data']
    if len(rows) != n:
        raise RuntimeError('Lote parcial')
    ids = [register(entry, draft) for entry, draft in zip(rows, body['sales'])]
    confirmation = (clock()-issued)*1000
    batches.append((n,confirmation,round(issued-anchor,3)))
    retry = measure('replay_'+str(n),actor,'/api/sellnow/sync/batch',body)['data']
    if len(retry) != n or ids != [verify(entry, draft) for entry, draft in zip(retry, body['sales'])]:
        raise RuntimeError('Correlativos distintos al reintentar')


def checkout(actor, step):
    actor['width'] = (58,80)[step%2]
    draft = sale(actor)
    start = clock()
    ack = measure('sale',actor,'/api/sellnow/sales',draft)
    number = register(ack, draft)
    if ack['data']['effects']['pdf']['status'] != 'pending':
        raise RuntimeError('Se perdió el PDF diferido')
    key = 'ticket_'+str(actor['width'])
    path = '/api/sellnow/sales/'+draft['client_sale_id']
    for pause in (0, .25, .5, .75, 1, 1, 1, 1, 4, 10):
        time.sleep(pause)
        ticket = measure(key,actor,path)
        if ticket['data']['effects']['pdf']['status']=='confirmed':
            break
    if 'ticket_pdf_base64' not in ticket['data']:
        raise RuntimeError('Ticket diferido sin entregar')
    content = base64.b64decode(ticket['data']['ticket_pdf_base64'],validate=True)
    if verify(ticket, draft) != number or not content.startswith(b'%PDF-') or b'%%EOF' not in content[-64:]:
        raise RuntimeError('Ticket inválido o ajeno')
    ready = (clock()-start)*1000
    ticket_times[key].append(ready)
    tickets[key] += 1
    return ready


def actor_loop(i):
    actor = clients[i]
    rnd = random.Random(i+(100 if spec['member']=='a' else 200))
    barrier.wait(timeout=60)
    start = clock()
    step = 0
    wait = (i + (0.42 if spec['member']=='b' else 0)) * min(0.55,spec['seconds']/40)
    deadline = start + spec['seconds']
    while clock() < deadline and not stop.wait(min(wait,max(0,deadline-clock()))):
        if clock() >= deadline:
            break
        try:
            if i == 0:
                close_times.append(checkout(actor,step))
                wait = rnd.uniform(18,32)
            elif i == 1:
                sync(actor, [5,10,20][step % 3])
                wait = rnd.uniform(95,120)
            elif i == 2:
                export(actor)
                wait = rnd.uniform(54,75)
            elif i in (3,4,5,6,7,8):
                route = '/pos/items?input=MOCK'
                rows = measure('catalog',actor,route)
                if spec['item'] not in [row['id'] for row in rows['data']]:
                    raise RuntimeError('Producto ausente')
                wait = rnd.uniform(7,13)
            elif i in (9,10):
                catalog = measure('sync_catalog',actor,'/api/sellnow/sync/catalog',{'versions':{}})
                expected = [str(change['item']['id']) for change in catalog['changes']]
                if str(spec['item']) not in expected or catalog['order'] != expected or catalog['removed']:
                    raise RuntimeError('Catálogo Sync incompleto')
                wait = rnd.uniform(10,17)
            elif i == 11:
                uri='/reports/sales/records?period=month&month_start={0}&month_end={0}&document_type_id=01&establishment_id={1}'
                report = measure('report',actor,uri.format(spec['day'][:7],spec['template']['establishment_id']))
                if report['meta']['total'] != 10000 or {row['customer_name'] for row in report['data']} != {spec['customer']}:
                    raise RuntimeError('Reporte incompleto o de otra empresa')
                wait = rnd.uniform(16,23)
            elif i in (12,13):
                stock = measure('stock',actor,'/api/v1/inventory/stock?limit=10')
                if spec['item'] not in [row['item_id'] for row in stock['data']]:
                    raise RuntimeError('Inventario sin el producto de referencia')
                wait = rnd.uniform(7,12)
            else:
                response = measure('company',actor,'/api/v1/company')
                if response['data']['name'] != spec['company']:
                    raise RuntimeError('Identidad incorrecta')
                wait = rnd.uniform(10,14)
            step += 1
        except Exception as problem:
            print('Actor',i,'paso',step,str(problem)[:440],file=sys.stderr,flush=True)
            stop.set()
            raise
    return step


def percentile(values, fraction):
    return round(sorted(values)[math.ceil(len(values)*fraction)-1],2)


def stats():
    result = {}
    for name, requests in list(samples.items()):
        if not requests:
            continue
        durations, cpu, size, queries, sql, ram = zip(*requests.copy())
        per = int(name.split('_')[1]) if name.startswith(('batch_', 'replay_')) else 1
        result[name] = dict(requests=len(durations),p50=percentile(durations,.5),p95=percentile(durations,.95),
                            p99=percentile(durations,.99),max_ms=round(max(durations),2),cpu_ms=sum(cpu)//1,
                            mean_cpu_unit_ms=round(sum(cpu)/(len(cpu)*per),3),bytes=sum(size),
                            mean_bytes_unit=round(sum(size)/(len(size)*per)),sql_p95=percentile(sql,.95),
                            queries_max=max(queries),peak_mib=max(ram)/1048576)
    return result


def load():
    started = clock()
    utc = datetime.datetime.now(datetime.timezone.utc).isoformat()
    with concurrent.futures.ThreadPoolExecutor(max_workers=len(clients)) as executor:
        futures = [executor.submit(actor_loop,i) for i in range(15)]
        while not all(f.done() for f in futures):
            if any(f.done() and f.exception() for f in futures):
                stop.set()
            if spec['member']=='a':
                try:
                    sample()
                except Exception:
                    stop.set()
                    raise
            elapsed = clock()-started
            progress = {'seconds':int(elapsed),'sales':len(receipts),'exports':len(downloads),
                        'errors':sum(failed.values()),'requests':sum(len(s) for s in samples.values())}
            log.write_text(json.dumps(dict(progress,actors=len(clients),p95_ms={
                name:row['p95'] for name,row in stats().items() if name in ('catalog','sale','sync_catalog','report')
            },ready95_ms=percentile(close_times,.95) if close_times else None)))
            if concurrent.futures.wait(futures,timeout=5).not_done:
                continue
        actors = [future.result() for future in futures]
    duration = clock() - started
    progress.update(seconds=int(duration), requests=sum(map(len, samples.values())),
                    errors=sum(failed.values()), sales=len(receipts), exports=len(downloads))
    windows = [{'minute':m,'op':name,'n':len(values),'p95_ms':percentile(values,.95)}
              for (m,name),values in sorted(minutes.items())]
    if spec['seconds'] == 3600:
        for slot in range(60):
            for operation in ('catalog', 'sale', 'report', 'sync_catalog', 'stock'):
                if not minutes.get((slot, operation)):
                    raise RuntimeError(f'Falta actividad de {operation} en el minuto {slot}')
    return dict(progress,started_utc=utc,ended_utc=datetime.datetime.now(datetime.timezone.utc).isoformat(),
                sampled_clients=len(clients), ticket_p95_ms={name:percentile(t,.95) for name,t in ticket_times.items()},
                tickets=dict(tickets), windows=windows, batches=batches, duration_seconds=round(duration,2),
                operations=stats(),users=actors,resources=sampled,
                queue_p95_ms=percentile(downloads,.95) if downloads else None,
                ready_p95_ms=percentile(close_times,.95),ready_median_ms=percentile(close_times,.50))

def redis_info(host):
    with socket.create_connection((host,6379),2) as sock:
        sock.sendall(b'*1\r\n$4\r\nINFO\r\n')
        stream = sock.makefile('rb')
        n = int(stream.readline()[1:])
        body = stream.read(n)
    pairs = dict(line.split(':',1) for line in body.decode().splitlines() if ':' in line)
    return {k:int(pairs[k]) for k in ('used_memory','connected_clients','evicted_keys','rejected_connections',
                                       'total_commands_processed','keyspace_hits','keyspace_misses','blocked_clients')}


def sample():
    snapshot = {'at_s':round(clock()-anchor,2)}
    for role in ('cache','sessions','jobs'):
        snapshot[role]=redis_info('pilot-'+role)
    root = pathlib.Path('/sys/fs/cgroup')
    for filename in ('cpu.stat','memory.events'):
        snapshot.update({k:int(v) for k,v in [line.split() for line in (root/filename).read_text().splitlines()]})
    for filename in ('memory.current','memory.swap.current','memory.peak'):
        if (root/filename).exists():
            snapshot[filename]=int((root/filename).read_text())
    _, _, status = fcgi(dict(SCRIPT_FILENAME='/fpm-status',SCRIPT_NAME='/fpm-status',REQUEST_METHOD='GET',
                             SERVER_PROTOCOL='HTTP/1.1',SERVER_NAME=spec['host'],REQUEST_URI='/fpm-status',
                             QUERY_STRING='json',SERVER_PORT=80,REMOTE_ADDR='127.0.0.1'), b'')
    if not status.startswith(b'{'):
        raise RuntimeError('Estado del pool inaccesible: '+repr(status[:90]))
    data = json.loads(status)
    snapshot['fpm']={k:data[k] for k in ('accepted conn','listen queue','max listen queue','idle processes',
                   'active processes','total processes','max active processes','max children reached','slow requests')}
    sampled.append(snapshot)


def warm_up():
    actor = clients[0]
    query(actor, '/api/company', host=spec['peer'])
    for user in clients:
        response, *_ = query(user, '/api/v1/company')
        if response['data']['name'] != spec['company']:
            raise RuntimeError('Identidad equivocada en FPM')
    for seller in clients[:2]:
        context, *_ = query(seller, '/api/sellnow/offline-context')
        if context['data']['user_id'] != seller['user'] or context['data']['cash']['id'] != seller['cash']:
            raise RuntimeError('La caja no corresponde al operador')
    query(actor, '/pos/items?input=MOCK')


warm_up()
sync_point = pathlib.Path(spec['sync'])
sync_point.with_suffix('.'+spec['member']).touch()
peer = sync_point.with_suffix('.'+('b' if spec['member']=='a' else 'a'))
limit = clock()+90
while not peer.exists():
    if clock()>limit:
        raise TimeoutError('No llegaron los actores')
    time.sleep(.05)
anchor = clock()
result = load()
print(json.dumps(result))
