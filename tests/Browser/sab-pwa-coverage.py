"""Consolidate local Chrome logs and HTTP observations. Run from the Pro9 root."""
import argparse
import csv
import json
import re
from collections import Counter, defaultdict
from pathlib import Path


def table(name):
    with Path('docs', 'sab_pwa_' + name + '.csv').open(encoding='utf-8') as stream:
        return list(csv.DictReader(stream))


def save(name, rows):
    with Path('docs', 'sab_pwa_fase_4_' + name + '.csv').open('w', encoding='utf-8', newline='') as stream:
        writer = csv.DictWriter(stream, rows[0].keys(), lineterminator='\n')
        writer.writeheader()
        writer.writerows(rows)


parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--pages', nargs='+', type=Path, required=True)
parser.add_argument('--chrome', nargs='+', type=Path, required=True)
parser.add_argument('--web', type=Path, nargs='+')
parser.add_argument('--flow', type=Path)
parser.add_argument('--seller', type=Path)
parser.add_argument('--people', type=Path)
parser.add_argument('--item-catalogs', type=Path)
parser.add_argument('--catalogs', nargs='+', type=Path, default=[])
parser.add_argument('--pos-history', type=Path)
parser.add_argument('--quotations', type=Path)
parser.add_argument('--reports', type=Path)
parser.add_argument('--write', action='store_true')
args = parser.parse_args()
http = {}
for source in args.pages:
    for line in source.read_text().splitlines():
        path, code, view, private, layout = json.loads(line)
        http[path] = (code, view, private, layout)
screens = table('verificacion_pantallas')
expected = {r['ruta_ensayo'].split('#')[0] for r in screens if r['perfil'] == 'web' and r['ruta_ensayo']}
expected |= {'/services', '/persons/suppliers', '/documents/create', '/reports/purchases/general_items'}
expected = {p for p in expected if p.split('/')[1] not in ('mozo', 'benahiapos', 'vendeya', 'contabilidad')}
if set(http) != expected:
    raise ValueError('Muestra HTTP incompleta o ajena al inventario: ' + str(expected ^ set(http)))

browser = {}
orders = {}
financial_lists = {}
invoices = {}
adjustments = {}
visual = None
for source in args.chrome:
    for line in source.read_text().splitlines():
        if not line.startswith('SWEEP '):
            continue
        result = json.loads(line[6:])
        path = result['url']
        if path not in http:
            raise ValueError(path)
        if not any(m == 'GET' and u == path.split('?')[0] and c == 200 for m, u, c in result['calls']):
            result['errors'].append('Falta GET de la vista')
        if not result['visible']:
            result['errors'].append('Sin contenido verificado')
        if path in ('/finances/income/create', '/bank_loan/create') and (result.get('query') or {}).get('listed') is True:
            financial_lists[path.removesuffix('/create')] = result
        if path == '/order-notes/create' and (result.get('query') or {}).get('action') == 'pedido-guardado':
            advance = result['query'].get('advance')
            if type(advance) is not bool or result['errors']:
                raise ValueError('Pedido sin confirmación del anticipo')
            orders[advance] = result
        if path == '/documents/note/1' and (result.get('query') or {}).get('action') == 'nota-local':
            record = result['query']
            if (type(record.get('debit')) != bool or type(record.get('id')) != int or record['id'] < 2
                    or record.get('total') != '1.25' or result['errors']
                    or result['calls'].count(['POST', '/documents', 200]) != 1
                    or ['GET', '/documents/note/record/1', 200] not in result['calls']
                    or ['GET', f"/documents/record/{record['id']}", 200] not in result['calls']):
                raise ValueError('Sin emisión y relectura de la nota')
            adjustments[record['debit']] = result
            continue
        if (path, (result.get('query') or {}).get('action')) in [
                ('/pos/garage', 'venta-pos'), ('/documents/create', 'venta-formulario'),
                ('/contingencies/create', 'venta-contingencia')]:
            invoices[path] = result
        elif path == '/list-settings' and (result.get('query') or {}).get('action') == 'preferencias-visuales':
            visual = result
        else:
            browser[path] = result

flow = args.flow.read_text() if args.flow else ''
seller = args.seller.read_text() if args.seller else ''
people = args.people.read_text().splitlines() if args.people else []
pos = args.pos_history.read_text().splitlines() if args.pos_history else []
histories = ['/pos/history-sales/records', '/pos/history-purchases/records']
pos_verified = (any(line.startswith('OK POS historiales ') for line in pos)
                and all('GET ' + path + ' 200' in {line.strip() for line in pos} for path in histories))
quotations = args.quotations.read_text().splitlines() if args.quotations else []
reports = args.reports.read_text().splitlines() if args.reports else []
complete = any(line.startswith('OK ') for line in flow.splitlines())
web = {}
for source in args.web or []:
    for line in source.read_text().splitlines():
        if line.startswith('{'):
            row = json.loads(line)
            web[row['v']] = row

catalog_paths = {
    '/transports': 'vehiculos', '/drivers': 'conductores', '/dispatchers': 'transportistas',
    '/categories': 'categorias', '/list-banks': 'bancos', '/web-platforms': 'plataformas',
    '/person-types': 'tipos-cliente', '/documentary-procedure/requirements': 'tramites-requisitos',
    '/documentary-procedure/actions': 'tramites-acciones', '/documentary-procedure/documents': 'tramites-documentos',
    '/documentary-procedure/status': 'tramites-estados',
}
catalog_checks = {}
settings_checks = {}
settings_parts = defaultdict(dict)
settings_groups = {
    '/list-incomes': ['gastos-motivos', 'ingresos-motivos'],
    '/list-vouchers-type': ['gastos-tipos', 'ingresos-tipos'],
    '/list-payment-methods': ['gastos-metodos', 'metodos-cobro'],
}
settings_forms = {
    '/list-bank-accounts': ('Catálogo verificado', '/bank_accounts', ['POST','POST','DELETE'], 'Alta, edición y eliminación de cuenta sin saldo'),
    '/list-attributes': ('Catálogo verificado', '/tribute_concept_types', ['POST','POST','DELETE'], 'Alta, edición y eliminación de atributo de ensayo'),
    '/list-platforms': ('Catálogo editado', '/sab-ui/plataformas/', ['POST','POST'], 'Alta y edición desde Configuración'),
    '/list-currencies': ('Moneda editada y restaurada', '/sab-ui/monedas/guardar', ['POST','POST'], 'Edición y restauración de VES, símbolo y estado conservados'),
    '/list-item-affectations': ('Desactivación rechazada y estado conservado', '/item-affectations-igv/active/10/0', ['POST'], 'Rechazo de desactivación y nueva consulta de Gravado'),
}
for source in args.catalogs:
    lines = source.read_text().splitlines()
    if not any(line.startswith('OK catálogos ') for line in lines):
        raise ValueError(f'Prueba de catálogos incompleta en {source}')
    def writes_for(route, marker, prefix, expected):
        end = lines.index(marker)
        start = max(i for i, line in enumerate(lines[:end]) if line.strip() == 'GET ' + route + ' 200 tenant')
        writes = [(m, u, int(c)) for m, u, c in (line.split() for line in lines[start:end] if len(line.split()) == 3)
                  if m in ('POST', 'PUT', 'DELETE') and u.startswith(prefix)]
        if [(m, c) for m, _, c in writes] != [(m, 200) for m in expected]:
            raise ValueError(f'Secuencia de guardado incompleta en {route}')
        return writes

    for route, (message, prefix, methods, action) in settings_forms.items():
        marker = message + ' ' + route
        if marker in lines:
            settings_checks[route] = (action, writes_for(route, marker, prefix, methods))
    for route, slugs in settings_groups.items():
        for slug in slugs:
            marker = f'Catálogo de configuración verificado {route} {slug}'
            if marker in lines:
                payment = slug == 'metodos-cobro'
                prefix = '/sab-ui/payment-method-types' if payment else '/sab-ui/' + slug + '/'
                settings_parts[route][slug] = writes_for(route, marker, prefix, ['POST', 'PUT' if payment else 'POST', 'DELETE'])
    if any(line.startswith('Escolar verificado ') for line in lines):
        route = '/suscription/grade_section'
        writes = []
        for slug in ['grados','secciones']:
            requests = [line.split() for line in lines if len(line.split()) == 3
                        and line.split()[1].startswith('/sab-ui/' + slug + '/') and line.split()[2] == '200']
            if 'Escolar verificado ' + slug not in lines or [m for m, _, _ in requests] != ['POST','POST','DELETE']:
                raise ValueError(f'Falta comprobar {slug}')
            writes.extend((m, u, int(c)) for m, u, c in requests)
        catalog_checks[route] = (True, writes)
    for route, slug in catalog_paths.items():
        deleted = 'Catálogo verificado ' + route in lines
        if not deleted and 'Catálogo editado ' + route not in lines:
            continue
        marker = ('Catálogo verificado ' if deleted else 'Catálogo editado ') + route
        end = lines.index(marker)
        start = max(i for i, line in enumerate(lines[:end]) if line.strip() == 'GET ' + route + ' 200 tenant')
        requests = [line.split() for line in lines[start:end] if len(line.split()) == 3
                    and line.split()[1].startswith('/sab-ui/' + slug + '/') and line.split()[2] == '200']
        methods = [m for m, _, _ in requests]
        expected_methods = ['POST', 'PUT' if slug.startswith('tramites-') else 'POST']
        if methods != expected_methods + (['DELETE'] if deleted else []):
            raise ValueError(f'Faltan operaciones verificadas para {route}')
        if slug in ('tramites-acciones', 'tramites-documentos'):
            filters = [line.split() for line in lines[start:end] if line.strip() == f'GET {route} 200']
            if len(filters) != 3 or not deleted:
                raise ValueError(f'Falta el filtro de {route}')
            requests.extend(filters)
        catalog_checks[route] = (deleted, [(m, u, int(c)) for m, u, c in requests])

for route, parts in settings_parts.items():
    if set(parts) != set(settings_groups[route]):
        raise ValueError(f'Falta un formulario en {route}')
    settings_checks[route] = ('Alta, edición y eliminación en ambos formularios', sum(parts.values(), []))

extra_checks = {}
if args.item_catalogs:
    lines = args.item_catalogs.read_text().splitlines()
    if not any(line.startswith('OK datos adicionales ') for line in lines):
        raise ValueError('Prueba incompleta de datos adicionales de inventario')
    responses = Counter(line.strip() for line in lines)
    for line in lines:
        if not line.startswith('Inventario verificado '):
            continue
        _, _, route, item_id = line.split()
        writes = [(route + '/save/0', 201), (route + '/record/' + item_id, 200), (route + '/save/' + item_id, 200)]
        if (route not in browser or not route.startswith('/extra_info_items/') or int(item_id) < 1
                or responses['GET ' + route + '/records 200'] < 3
                or not all(responses[f'POST {action} {status}'] for action, status in writes)):
            raise ValueError(f'Faltan respuestas de inventario para {route}')
        extra_checks[route] = [('POST', action, status) for action, status in writes]
    if len(extra_checks) != 9:
        raise ValueError('Se necesitan los nueve catálogos de inventario')

details = {}
for path, (code, view, private, layout) in sorted(http.items()):
    check = browser.get(path, {})
    actions = []
    errors = list(dict.fromkeys(check.get('errors', [])))
    stage = 'Revisar'
    if code == 200 and view and private:
        stage = 'HTTP'
        if check:
            stage = 'Incidencias en Chrome' if errors else 'Montaje en Chrome'
        if complete and not errors:
            if path in ('/dashboard', '/items') and 'Mismo menú y estilos ' + path[1:] + ' ' in flow:
                stage = 'Comparación web y PWA'
                actions.append('Enlaces y estilos')
            if path == '/items' and 'Exportación XLSX de Productos verificada' in flow:
                actions.append('Exportación XLSX')
            if path == '/brands' and 'Marca creada, editada y eliminada' in flow:
                stage = 'Interacción en Chrome'
                actions.append('Alta, edición y eliminación de marca')
            if path.startswith('/hotels/') and 'Hotel verificado ' + path in flow.splitlines():
                stage = 'Interacción en Chrome'
                actions.append('Alta, edición y eliminación en el formulario original')
        directory = check.get('directory')
        if isinstance(directory, dict) and not errors:
            destination = {'/list-extras': '/list-extras', '/list-settings': '/list-bank-accounts',
                           '/list-reports': '/reports/consistency-documents'}[path]
            if (directory['destination'] != destination
                    or check['calls'].count(['GET', destination, 200]) < (2 if path == destination else 1)):
                raise ValueError(f'Falta navegación desde {path}')
            if path == destination:
                if directory['cards'] < 8:
                    raise ValueError('Faltan tarjetas de aplicaciones')
                actions.append(f"Recarga por cabecera y comparación de {directory['cards']} tarjetas, sin abrir enlaces externos")
            else:
                links = set(directory['links'])
                missing = links - {url for url, (status, view, private, _) in http.items() if status == 200 and view and private}
                if missing or destination not in links:
                    raise ValueError(f'Destinos sin verificar desde {path}: {missing}')
                actions.append(f'Navegación a {destination} y contraste de {len(links)} destinos internos con las pruebas HTTP')
            stage = 'Interacción en Chrome'
        switch = check.get('toggle')
        if isinstance(switch, dict) and not errors:
            key, records, writes = {
                '/list-operation-types': ('0101', '/operation-types/records',
                                          ['/operation-types/active/0101/0', '/operation-types/active/0101/1']),
                '/list-transfer-reason-types': ('21', '/transfer-reason-types/records', ['/transfer-reason-types'] * 2),
                '/list-units': ('KG', '/unit_types/records', ['/unit_types/active'] * 2)
            }[path]
            if (switch['key'] != key or type(switch['before']) != bool or switch['before'] is not switch['restored']
                    or check['calls'].count(['GET', records, 200]) < 3
                    or any(check['calls'].count(['POST', endpoint, 200]) != writes.count(endpoint) for endpoint in writes)):
                raise ValueError(f'Cambio y restauración incompletos para {path}')
            stage = 'Interacción en Chrome'
            actions.append(f'Cambio y restauración del interruptor {key} con recarga tras cada guardado')
        query = check.get('query')
        if path == '/dashboard' and isinstance(query, dict) and not errors:
            panels = ['global-data', 'sales-week', 'data', 'debtors', 'payment-methods', 'cash-flow']
            if (query != {'action': 'panel-clasico', 'restored': True}
                    or not all(['POST' if panel == 'data' else 'GET', '/dashboard/' + panel, 200] in check['calls']
                               for panel in panels)):
                raise ValueError('Panel clásico incompleto')
            actions.append('Cambio al panel clásico, consulta de seis indicadores y retorno al panel de widgets')
        elif path in ('/items/show-item-detail/2', '/item-editor-tag') and isinstance(query, dict) and not errors:
            if path == '/item-editor-tag':
                valid = query == {'action': 'zoom-etiqueta', 'restored': True} and ['GET', '/item-editor-tag/records', 200] in check['calls']
                detail = 'Acercar y alejar, recuperación del porcentaje y ancho de la etiqueta'
            else:
                valid = query == {'action': 'ficha-producto', 'tabs': 3, 'unchanged': True} and ['GET', '/items/record/2', 200] in check['calls']
                detail = 'Almacenes y Presentaciones, regreso a General sin cambiar la descripción'
            if not valid:
                raise ValueError(f'Interacción incompleta en {path}')
            stage = 'Interacción en Chrome'
            actions.append(detail)
        elif path == '/expenses' and isinstance(query, dict) and not errors and query.get('action') == 'gasto-listado':
            expense_id = query.get('id')
            if (type(expense_id) is not int or expense_id < 1
                    or query != {'action': 'gasto-listado', 'id': expense_id, 'total': '17.25', 'pdf': True, 'detail': True, 'fromList': True}
                    or check['calls'].count(['GET', '/expenses/records', 200]) < 2
                    or ['GET', '/expenses/create', 200] not in check['calls']
                    or check['calls'].count(['POST', '/expenses', 200]) != 1
                    or check['calls'].count(['GET', f'/expenses/record/{expense_id}', 200]) < 3
                    or ['GET', f'/expense-payments/expense/{expense_id}', 200] not in check['calls']
                    or ['GET', f'/expense-payments/records/{expense_id}', 200] not in check['calls']):
                raise ValueError('Faltan el retorno y el detalle del gasto en el listado')
            stage = 'Interacción en Chrome'
            actions.append('Nuevo desde el listado, registro de 17,25 Bs, verificación del PDF y apertura de la misma fila en el panel de detalle con su importe')
        elif path == '/expenses' and isinstance(query, dict) and not errors:
            if (query != {'action': 'proveedor', 'remote': True, 'selected': True, 'fromList': True}
                    or ['GET', '/expenses/create', 200] not in check['calls']
                    or check['calls'].count(['GET', '/reports/data-table/persons/suppliers', 200]) < 2):
                raise ValueError('Falta navegación y proveedor en Gastos')
            stage = 'Interacción en Chrome'
            actions.append('Nuevo desde el listado y búsqueda de proveedor en el formulario de gastos, sin guardar')
        elif path == '/purchase-quotations/create' and isinstance(query, dict) and not errors and query.get('action') == 'cotizacion-compra-guardada':
            quote_id = query.get('id')
            if (type(quote_id) is not int or quote_id < 1 or query.get('remote') is not True
                    or query.get('selected') is not True or query.get('pdf') is not True
                    or query.get('number') != f'COTC-{quote_id}' or query.get('quantity') != 3
                    or check['calls'].count(['GET','/reports/data-table/persons/suppliers',200]) < 2
                    or ['GET','/purchase-quotations/search-items/',200] not in check['calls']
                    or check['calls'].count(['POST','/purchase-quotations',200]) != 1
                    or check['calls'].count(['GET',f'/purchase-quotations/record/{quote_id}',200]) < 2
                    or not any(method == 'GET' and status == 200 and re.fullmatch(
                        r'/purchase-quotations/print/[a-f0-9-]{36}/a4', endpoint)
                        for method, endpoint, status in check['calls'])):
                raise ValueError('Solicitud de cotización sin partida comprobada o PDF A4')
            stage = 'Interacción en Chrome'
            actions.append(f"Creación de {query['number']} con un proveedor de ensayo y tres unidades, relectura y cotejo del artículo en PDF")
        elif path == '/purchase-orders/generate/1' and isinstance(query, dict) and not errors and query.get('action') == 'orden-desde-cotizacion':
            source = query.get('source')
            order_id = query.get('id')
            if (type(source) is not int or source <= 1 or type(order_id) is not int or order_id < 1
                    or query.get('total') != 120 or query.get('quantity') != 3
                    or ['GET', f'/purchase-orders/generate/{source}', 200] not in check['calls']
                    or ['GET', '/purchase-orders/tables', 200] not in check['calls']
                    or check['calls'].count(['POST', '/purchase-orders', 200]) != 1
                    or ['GET', f'/purchase-orders/record/{order_id}', 200] not in check['calls']):
                raise ValueError('Falta verificar la conversión de cotización en orden de compra')
            stage = 'Interacción en Chrome'
            actions.append(f'Generación desde COTC-{source}, cambio de precio a 40 Bs y relectura de la orden {order_id} con tres unidades por 120 Bs')
        elif path == '/purchase-orders/create' and isinstance(query, dict) and not errors and query.get('action') == 'orden-compra-guardada':
            order_id = query.get('id')
            if (type(order_id) is not int or order_id < 1 or query.get('remote') is not True or query.get('selected') is not True
                    or not re.fullmatch('OC-0*' + str(order_id), query.get('number', ''))
                    or query.get('total') != 55.25 or query.get('pdf') is not True
                    or check['calls'].count(['GET', '/reports/data-table/persons/suppliers', 200]) < 2
                    or ['GET', '/purchase-orders/search-items/', 200] not in check['calls']
                    or check['calls'].count(['POST', '/purchase-orders', 200]) != 1
                    or check['calls'].count(['GET', f'/purchase-orders/record/{order_id}', 200]) < 2
                    or not any(method == 'GET' and status == 200 and re.fullmatch(
                        r'/purchase-orders/print/[0-9a-f-]{36}/a4', endpoint)
                        for method, endpoint, status in check['calls'])):
                raise ValueError('Orden de compra sin alta, consulta o PDF A4')
            stage = 'Interacción en Chrome'
            actions.append(f"Proveedor y artículo por búsqueda, creación de {query['number']} por 55,25 Bs y verificación de la partida y del PDF A4")
        elif path == '/expenses/create' and isinstance(query, dict) and not errors and query.get('action') == 'gasto-guardado':
            entry_id = query.get('id')
            if (type(entry_id) is not int or entry_id < 1 or query.get('total') != '17.25'
                    or query.get('remote') is not True or query.get('selected') is not True or query.get('pdf') is not True
                    or check['calls'].count(['GET', '/reports/data-table/persons/suppliers', 200]) < 2
                    or check['calls'].count(['POST', '/expenses', 200]) != 1
                    or check['calls'].count(['GET', f'/expenses/record/{entry_id}', 200]) < 2
                    or not any(method == 'GET' and status == 200 and re.fullmatch(
                        r'/expenses/print/[0-9a-f-]{36}/a4', endpoint) for method, endpoint, status in check['calls'])):
                raise ValueError('Gasto sin relectura o sin PDF verificado')
            stage = 'Interacción en Chrome'
            actions.append('Búsqueda de proveedor, registro sin pago de una partida por 17,25 Bs, consulta y verificación de la descripción en PDF A4')
        elif path == '/fixed-asset/items' and isinstance(query, dict) and not errors and query.get('action') == 'activo-catalogo':
            asset_id = query.get('id')
            if (type(asset_id) is not int or asset_id < 1 or query.get('deleted') is not True
                    or check['calls'].count(['POST', path, 200]) != 2
                    or ['GET', f'{path}/record/{asset_id}', 200] not in check['calls']
                    or ['DELETE', f'{path}/{asset_id}', 200] not in check['calls']
                    or check['calls'].count(['GET', path+'/records', 200]) < 4):
                raise ValueError('Ciclo de catálogo de activos incompleto')
            stage = 'Interacción en Chrome'
            actions.append('Alta, relectura, edición y eliminación del artículo temporal de activo fijo')
        elif path == '/fixed-asset/purchases/create' and isinstance(query, dict) and not errors and query.get('action') == 'activo-guardado':
            asset_id = query.get('id')
            if (type(asset_id) is not int or asset_id < 1 or query.get('total') != 50 or query.get('selected') is not True
                    or check['calls'].count(['GET', '/reports/data-table/persons/suppliers', 200]) < 2
                    or ['GET', '/fixed-asset/purchases/search-items/', 200] not in check['calls']
                    or check['calls'].count(['POST', '/fixed-asset/purchases', 200]) != 1
                    or check['calls'].count(['GET', f'/fixed-asset/purchases/record/{asset_id}', 200]) < 2):
                raise ValueError('Compra de activo sin confirmación y relectura verificadas')
            stage = 'Interacción en Chrome'
            actions.append('Compra de activo por 50 Bs, confirmación del número, cantidad, precio y total mediante relectura')
        elif path == '/purchase-settlements/create' and query == {'action':'liquidacion-inactiva','selected':True,'total':50,'denied':2} and not errors:
            if (['GET', '/purchase-settlements/tables', 200] not in check['calls']
                    or ['GET', '/purchases/search-items/', 200] not in check['calls']
                    or any(m == 'POST' and u == '/purchase-settlements' for m, u, c in check['calls'])):
                raise ValueError('Liquidación inactiva sin catálogo verificado o intento de emisión desde la interfaz')
            stage = 'Interacción en Chrome'
            actions.append('Borrador de 50 Bs, aviso fiscal y botón inactivo, rechazo del tipo retirado y de su sustitución')
        elif path == '/purchases/create' and isinstance(query, dict) and not errors and query.get('action') == 'compra-guardada':
            purchase_id = query.get('id')
            calls = check['calls']
            if (type(purchase_id) is not int or purchase_id < 1 or query.get('total') != 50
                    or query.get('edited') is not True or query.get('pdf') is not True
                    or ['GET', '/purchases/search-items/', 200] not in calls
                    or calls.count(['POST', '/purchases', 200]) != 1
                    or calls.count(['GET', f'/purchases/record/{purchase_id}', 200]) < 4
                    or ['GET', f'/purchases/edit/{purchase_id}', 200] not in calls
                    or calls.count(['POST', '/purchases/update', 200]) != 1
                    or sum(m == 'GET' and c == 200 and bool(re.fullmatch(r'/purchases/print/[0-9a-f-]{36}/a4', u))
                           for m, u, c in calls) != 1):
                raise ValueError('Compra sin evidencia de alta, edición, relectura o impresión')
            stage = 'Interacción en Chrome'
            actions.append(f'Compra {purchase_id} de 50 Bs sin pagos, PDF A4, edición de observación y relectura de la partida original')
        elif path in ('/purchases/create', '/purchase-settlements/create', '/fixed-asset/purchases/create') and isinstance(query, dict) and not errors and query.get('action') == 'compra-borrador':
            remote = path != '/purchase-settlements/create'
            endpoint = '/fixed-asset/purchases/search-items/' if path == '/fixed-asset/purchases/create' else '/purchases/search-items/'
            if (query != {'action': 'compra-borrador', 'remote': remote, 'selected': True, 'total': 50}
                    or (remote and check['calls'].count(['GET', '/reports/data-table/persons/suppliers', 200]) < 2)
                    or ['GET', endpoint, 200] not in check['calls']
                    or any(m == 'POST' and u == path.removesuffix('/create') for m, u, c in check['calls'])):
                raise ValueError('Borrador de compra sin consulta de proveedor y producto')
            stage = 'Interacción en Chrome'
            actions.append('Selección de proveedor y artículo, comprobación de la partida de 50 Bs sin guardar')
        elif path in ('/expenses/create', '/fixed-asset/purchases/create', '/purchases/create', '/purchases/edit/1',
                      '/purchase-orders/create', '/purchase-orders/generate/1', '/purchase-quotations/create',
                      '/purchase-settlements/create') and isinstance(query, dict) and not errors:
            remote = path not in ('/purchases/edit/1', '/purchase-orders/generate/1', '/purchase-settlements/create')
            if (query != {'action': 'proveedor', 'remote': remote, 'selected': True}
                    or (remote and check['calls'].count(['GET', '/reports/data-table/persons/suppliers', 200]) < 2)):
                raise ValueError(f'Falta búsqueda de proveedor para {path}')
            stage = 'Interacción en Chrome'
            actions.append('Búsqueda de proveedor ' + ('remota' if remote else 'local') + ' sin resultados y selección por nombre, sin guardar')
        elif path == '/advanced' and isinstance(query, dict) and not errors and query.get('action') == 'decimales-restaurados':
            previous = query.get('previous')
            if (type(previous) is not int or not 2 <= previous <= 10 or query.get('tabs') != ['PDF','POS','Visual']
                    or query.get('next') != (previous - 1 if previous == 10 else previous + 1)
                    or check['calls'].count(['POST', '/configurations/price-display-decimals', 200]) != 2
                    or check['calls'].count(['GET', '/configurations/record', 200]) < 3):
                raise ValueError('Falta el cambio de decimales y su restauración')
            stage = 'Interacción en Chrome'
            actions.append('PDF, POS y Visual, cambio y restauración de los decimales de precio y dos relecturas')
        elif path == '/whatsapp-bot/configuration' and isinstance(query, dict) and not errors and query.get('action') == 'comandos-restaurados':
            if (query.get('tabs') != ['Bot conversacional','Envío de comprobantes']
                    or check['calls'].count(['POST', '/whatsapp-bot/commands', 200]) != 2
                    or check['calls'].count(['GET', path, 200]) != 3):
                raise ValueError('Falta la prueba de persistencia y restauración de comandos')
            stage = 'Interacción en Chrome'
            actions.append('Navegación por tres pestañas, modificación y restauración de un comando local con dos recargas')
        elif path in ('/advanced', '/whatsapp-bot/configuration') and isinstance(query, dict) and not errors:
            titles = ['PDF', 'POS', 'Visual'] if path == '/advanced' else ['Bot conversacional', 'Envío de comprobantes']
            if query != {'action': 'ajustes-pestanas', 'tabs': titles}:
                raise ValueError(f'Faltan pestañas de {path}')
            stage = 'Interacción en Chrome'
            actions.append('Navegación sin guardar por ' + ', '.join(titles))
        elif path == '/app/configuration' and isinstance(query, dict) and not errors and query.get('action') == 'tema-restaurado':
            if (query.get('count') != 3 or query.get('original') not in ('blue', 'dark', 'red')
                    or query.get('target') not in ('red', 'dark') or query['original'] == query['target']
                    or check['calls'].count(['POST', '/app/configurations', 200]) != 2
                    or check['calls'].count(['GET', '/app/configurations', 200]) < 4):
                raise ValueError('Falta acreditar el cambio de tema y su restauración')
            stage = 'Interacción en Chrome'
            actions.append('Cambio de tema desde el selector, relectura, restauración y cotejo de la configuración completa')
        elif path == '/series-configurations' and isinstance(query, dict) and not errors and query.get('action') == 'serie-restaurada':
            key = query.get('id')
            if (type(key) is not int or key < 1 or query.get('number') != 7102
                    or ['POST',path,200] not in check['calls'] or ['DELETE',f'{path}/{key}',200] not in check['calls']
                    or check['calls'].count(['GET',path+'/records',200]) < 3):
                raise ValueError('Falta alta, relectura o eliminación del correlativo de ensayo')
            stage = 'Interacción en Chrome'
            actions.append('Alta del correlativo inicial 7102 en serie de ensayo sin emisiones, relectura y eliminación de la configuración creada')
        elif path == '/tasks' and isinstance(query, dict) and not errors and query.get('action') == 'tarea-retirada':
            key = query.get('id')
            if (type(key) is not int or key < 1 or type(query.get('count')) is not int or query['count'] < 1
                    or check['calls'].count(['POST', path, 200]) != 1
                    or check['calls'].count(['POST', path + '/tables', 200]) < 3
                    or ['DELETE', f'{path}/{key}', 200] not in check['calls']):
                raise ValueError('Agenda sin alta, baja y relectura posterior')
            stage = 'Interacción en Chrome'
            actions.append('Programación de la tarea local de estadísticas del servidor a las 23:51, relectura y eliminación antes de ejecutarse')
        elif path in ('/app/configuration', '/tasks', '/series-configurations') and isinstance(query, dict) and not errors:
            if query.get('action') != 'ajuste-cancelado' or query.get('count', 0) < 1:
                raise ValueError(f'Selector sin opciones en {path}')
            stage = 'Interacción en Chrome'
            actions.append(f"Apertura del formulario, verificación de {query['count']} opciones y cierre sin guardar")
        elif path == '/offline-configurations' and query == {'action':'offline-guardado','restored': True} and not errors:
            if (check['calls'].count(['POST', path, 200]) != 2 or check['calls'].count(['GET', path + '/record', 200]) < 3):
                raise ValueError('Modo cliente sin dos escrituras y relecturas')
            stage = 'Interacción en Chrome'
            actions.append('Activación, relectura y restauración del modo cliente sin exponer dirección ni token del servidor')
        elif path == '/offline-configurations' and isinstance(query, dict) and not errors:
            if query != {'action': 'offline-restaurado'} or any(m == 'POST' and u == path for m, u, c in check['calls']):
                raise ValueError('Falta restaurar el modo cliente')
            stage = 'Interacción en Chrome'
            actions.append('Cambio y restauración del modo cliente sin guardar')
        elif path == '/charge_discounts' and isinstance(query, dict) and not errors:
            if query.get('action') != 'catalogo-fiscal' or query.get('rows', 0) < 1:
                raise ValueError('Catálogo sin cotejo web')
            stage = 'Comparación web y PWA'
            actions.append('Comparación de cabecera y contenido completo del catálogo fiscal de solo lectura')
        elif path == '/bussiness_turns' and isinstance(query, dict) and not errors and query.get('action') == 'giro-restaurado':
            if (query.get('id') not in (1,3) or query.get('restored') is not True
                    or check['calls'].count(['POST',path,200]) != 2
                    or check['calls'].count(['GET',path+'/records',200]) < 3):
                raise ValueError('Giro sin restauración tras las dos escrituras')
            stage = 'Interacción en Chrome'
            actions.append('Recorrido de pestañas y cambio reversible del giro, relectura después de cada guardado')
        elif path == '/bussiness_turns' and isinstance(query, dict) and not errors:
            if query != {'action': 'giros', 'changed': False}:
                raise ValueError('Falta recorrer giros de negocio')
            stage = 'Interacción en Chrome'
            actions.append('Cambio de pestaña y retorno sin activar o desactivar giros')
        elif path == '/mi_tienda_pe' and isinstance(query, dict) and not errors and query.get('action') == 'tienda-guardada':
            if (type(query.get('branch')) is not int or query['branch'] < 1 or query.get('saved') is not True
                    or not re.fullmatch('[A-Z]{3}', query.get('currency', ''))
                    or check['calls'].count(['POST',path+'/save',200]) != 1
                    or check['calls'].count(['POST',path+'/getdata',200]) < 2):
                raise ValueError('Falta guardar y releer la configuración de pedidos')
            stage = 'Interacción en Chrome'
            actions.append(f"Sucursal de sesión, moneda {query['currency']}, guardado y relectura tras recargar con generación automática inactiva")
        elif path == '/mi_tienda_pe' and isinstance(query, dict) and not errors:
            if query != {'action': 'tienda-sucursal', 'saved': False}:
                raise ValueError('Falta comprobar la sucursal de pedidos')
            stage = 'Interacción en Chrome'
            actions.append('Selección de sucursal sin guardar la integración')
        elif path in ('/users', '/establishments') and isinstance(query, dict) and not errors:
            if query != {'action': 'ficha-admin', 'saved': False} or ['GET', path + '/records', 200] not in check['calls']:
                raise ValueError(f'Ficha de administración incompleta en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Alta cancelada tras editar nombre y abrir Permisos, sin tokens de API' if path == '/users'
                           else 'Alta cancelada tras editar descripción y abrir Dirección secundaria')
        elif path == '/companies/create' and query == {'action': 'empresa-restaurada', 'restored': True} and not errors:
            if (check['calls'].count(['POST', '/companies', 200]) != 2
                    or check['calls'].count(['GET', '/companies/record', 200]) < 4):
                raise ValueError('Faltan las dos escrituras y relecturas del nombre comercial')
            stage = 'Interacción en Chrome'
            actions.append('Cambio del nombre comercial, relectura, restauración y comprobación de la ficha de la empresa')
        elif path == '/companies/create' and isinstance(query, dict) and not errors:
            if query != {'action': 'nombre-comercial', 'restored': True}:
                raise ValueError('Falta restablecer el nombre comercial')
            stage = 'Interacción en Chrome'
            actions.append('Edición y restauración del nombre comercial sin guardar')
        elif path == '/configurations/webhooks' and isinstance(query, dict) and not errors and query.get('action') == 'webhook-inactivo':
            key = query.get('id')
            if (type(key) is not int or key < 1 or check['calls'].count(['POST','/configurations/webhooks/store',200]) != 2
                    or check['calls'].count(['POST','/configurations/webhooks/records',200]) < 4
                    or ['DELETE', f'/configurations/webhooks/destroy/{key}', 200] not in check['calls']
                    or any('/toggle/' in u or '/deliveries/' in u for m, u, c in check['calls'])):
                raise ValueError('Falta alta, edición o baja del webhook inactivo')
            stage = 'Interacción en Chrome'
            actions.append('Alta inactiva, secreto de una sola lectura, edición, eliminación y recargas con dominio reservado de prueba')
        elif path == '/configurations/webhooks' and isinstance(query, dict) and not errors:
            if query != {'action': 'webhook-cancelado'} or any(u.endswith('/webhooks/store') for m, u, c in check['calls']):
                raise ValueError('Falta verificar el formulario de webhook sin envío')
            stage = 'Interacción en Chrome'
            actions.append('Nuevo webhook con URL reservada de prueba, sin guardar ni enviar')
        elif path in ('/configurations/product-variables', '/configurations/custom-fields') and isinstance(query, dict) and not errors:
            variable = path.endswith('variables')
            endpoint = '/product-variables' if variable else path + '/store'
            if (query != {'action': 'alta-configuracion', 'variable': variable, 'listed': True}
                    or ['POST', endpoint, 200] not in check['calls']):
                raise ValueError(f'Falta confirmar el alta en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Creación de variable con dos valores y comprobación en el listado' if variable
                           else 'Creación de campo de texto y comprobación en el listado')
        elif path == '/configurations/pdf_guide_templates' and isinstance(query, dict) and not errors:
            if query != {'action': 'guias-sin-imagen', 'refreshed': True} or check['calls'].count(['GET', '/configurations/getFormats', 200]) < 2:
                raise ValueError('Falta actualizar las plantillas de órdenes de entrega')
            stage = 'Interacción en Chrome'
            actions.append('Actualización del listado y comprobación del aviso sin vistas previas de guías')
        elif path in ('/configurations/pdf_templates','/configurations/pdf_templates/ticket') and isinstance(query, dict) and not errors and query.get('action') == 'plantilla-restaurada':
            post = '/configurations/templates/ticket/update' if path.endswith('/ticket') else '/configurations/changeFormat'
            if (query.get('decoded') is not True or query.get('original') == query.get('target')
                    or not all(re.fullmatch('[a-zA-Z0-9_-]+',query.get(k,'')) for k in ['original','target'])
                    or check['calls'].count(['POST',post,200]) != 2 or check['calls'].count(['GET',path,200]) < 3):
                raise ValueError(f'Falta comprobar original y cambio en {path}')
            stage = 'Interacción en Chrome'
            actions.append(f"Decodificación de la vista previa, selección de {query['target']}, recarga, restauración y relectura de {query['original']} en la misma sucursal")
        elif path == '/configurations/pdf_preprinted_templates' and isinstance(query, dict) and not errors and query.get('action') == 'preimpreso-pdf':
            sample = query.get('label')
            if (not re.fullmatch('[a-zA-Z0-9_-]{1,75}', sample or '') or query.get('decoded') is not True
                    or check['calls'].count(['POST','/configurations/preprinted/generateDispatch',200]) != 1
                    or check['calls'].count(['GET','/configurations/preprinted/'+sample,200]) != 1):
                raise ValueError('Falta descarga y comprobación del preimpreso de Orden de entrega')
            stage = 'Interacción en Chrome'
            actions.append('Vista previa, descarga y extracción de los campos de salida, llegada y peso del PDF de Orden de entrega')
        elif path.startswith('/configurations/pdf_') and isinstance(query, dict) and not errors:
            if query != {'action': 'plantilla-vista', 'decoded': True}:
                raise ValueError(f'Vista previa incompleta en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Apertura de plantilla, decodificación de imagen original y cierre sin activar')
        elif path == '/inventory-review' and isinstance(query, dict) and not errors:
            counts = query.get('counts', [])
            if (query.get('action') != 'revision-variantes' or len(counts) != 3 or counts[0] < 1
                    or counts[0] != counts[2] or check['calls'].count(['GET', path + '/records', 200]) < 3):
                raise ValueError('Falta comprobar las existencias por variantes')
            stage = 'Interacción en Chrome'
            actions.append('Consulta de almacén con y sin variantes y recuperación del recuento inicial')
        elif path == '/item-lots' and isinstance(query, dict) and not errors:
            if query != {'action': 'buscar-lote', 'restored': True} or check['calls'].count(['GET', path + '/records', 200]) < 3:
                raise ValueError('Falta buscar y restablecer la serie de lote')
            stage = 'Interacción en Chrome'
            actions.append('Búsqueda por serie de lote y restauración del filtro')
        elif path == '/accounting_ledger' and isinstance(query, dict) and not errors:
            if query != {'action': 'mes-libro', 'matched': True} or ['POST', path + '/record', 200] not in check['calls']:
                raise ValueError('Falta seleccionar meses del libro')
            stage = 'Interacción en Chrome'
            actions.append('Cotejo de períodos con el servidor y selección del primero, sin exportación')
        elif path == '/full-suscription/payment-reminders' and isinstance(query, dict) and not errors:
            if (query != {'action': 'anticipacion', 'days': 3}
                    or ['POST', path + '/save-configuration', 200] not in check['calls']
                    or check['calls'].count(['GET', path + '/configuration', 200]) < 2):
                raise ValueError('Falta comprobar días de anticipación tras recargar')
            stage = 'Interacción en Chrome'
            actions.append('Guardar tres días de anticipación y verificar el valor tras recargar, sin notificaciones')
        elif path in ('/full_suscription/payments', '/full_suscription/plans') and isinstance(query, dict) and not errors:
            if query != {'action': 'filtro-suscripcion', 'restored': True} or check['calls'].count(['POST', path + '/records', 200]) < 3:
                raise ValueError(f'Filtro remoto incompleto en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Filtro remoto de suscripción y recuperación del listado')
        elif path in ('/full_suscription/client', '/full_suscription/client/childrens') and isinstance(query, dict) and not errors:
            if query != {'action': 'cliente-suscripcion', 'saved': False} or ['POST', '/full_suscription/client', 200] in check['calls']:
                raise ValueError(f'Formulario de cliente incompleto en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Apertura de Nuevo Cliente, edición del nombre y cancelación')
        elif path == '/full-suscription/pending-payments' and isinstance(query, dict) and not errors:
            if query != {'action': 'limpiar-pendientes'} or ['GET', path + '/records', 200] not in check['calls']:
                raise ValueError('Faltan filtros de pendientes')
            stage = 'Interacción en Chrome'
            actions.append('Edición y limpieza de filtros locales de cliente y plan')
        elif path == '/full-suscription/receipts' and isinstance(query, dict) and not errors:
            if query != {'action': 'columnas-recibos', 'restored': True} or ['GET', path + '/statistics', 200] not in check['calls']:
                raise ValueError('Faltan columnas de recibos')
            stage = 'Interacción en Chrome'
            actions.append('Cambio y restauración de visibilidad de columna')
        elif path == '/full_suscription/plans/1' and isinstance(query, dict) and not errors:
            if query != {'action': 'datos-plan', 'sent': False} or any(m == 'POST' for m, u, c in check['calls']):
                raise ValueError('Falta verificar el formulario sin envío')
            stage = 'Interacción en Chrome'
            actions.append('Datos de ensayo y selección de RIF, sin iniciar pago')
        elif path in ('/restaurant/supplies', '/restaurant/modifier-groups') and isinstance(query, dict) and not errors:
            supply = path.endswith('/supplies')
            if (query != {'action': 'alta-restaurante', 'supply': supply, 'listed': True}
                    or ['POST', path, 200 if supply else 201] not in check['calls']
                    or check['calls'].count(['GET', path + '/records', 200]) < 2):
                raise ValueError(f'Alta sin confirmar en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Alta de insumo con unidad y costo y comprobación en el listado' if supply else 'Alta de modificador con opción manual y comprobación en el listado')
        elif path == '/restaurant/configuration' and isinstance(query, dict) and not errors:
            if query != {'action': 'restaurante-panel', 'tabs': 3}:
                raise ValueError('Falta comprobar pestañas de restaurante')
            stage = 'Interacción en Chrome'
            actions.append('Navegación por Usuarios, Notas rápidas y Ambientes')
        elif path == '/restaurant/promotions' and isinstance(query, dict) and not errors:
            if query != {'action': 'banner-cancelado'}:
                raise ValueError('Falta comprobar formulario de promoción')
            stage = 'Interacción en Chrome'
            actions.append('Apertura de Nuevo Banner, edición de nombre y cancelación')
        elif path in ('/machine-production/create', '/machine-type-production/create') and isinstance(query, dict) and not errors:
            is_type = path == '/machine-type-production/create'
            base = path.removesuffix('/create')
            if (query != {'action': 'alta-maquina', 'type': is_type, 'listed': True}
                    or ['POST', path if is_type else base, 200] not in check['calls']
                    or ['GET', base + '/records', 200] not in check['calls']):
                raise ValueError(f'Alta sin confirmar en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Alta de tipo activo y consulta del listado' if is_type else 'Selección del tipo, alta de máquina y verificación del nombre en el listado')
        elif path in ('/production', '/mill-production') and isinstance(query, dict) and not errors:
            if (query != {'action': 'produccion-fecha', 'period': 'date'}
                    or check['calls'].count(['GET', path + '/records', 200]) < 2):
                raise ValueError(f'Falta consulta por fecha en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Cambio de mes a fecha y consulta de registros')
        elif path in ('/production/create', '/packaging/create') and isinstance(query, dict) and not errors:
            counts = query.get('counts')
            if (query.get('action') != 'buscar-produccion' or not isinstance(counts, list)
                    or len(counts) != 2 or counts[0] != 0 or counts[1] < 1
                    or check['calls'].count(['POST', path.replace('/create', '/search_items'), 200]) < 2):
                raise ValueError(f'Falta búsqueda con y sin coincidencias en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Búsqueda sin coincidencias y recuperación del producto sintético, sin alterar inventario')
        elif path == '/packaging' and isinstance(query, dict) and not errors:
            if query != {'action': 'abrir-embalaje'} or ['GET', '/packaging/create', 200] not in check['calls']:
                raise ValueError('Falta abrir el formulario de embalaje')
            stage = 'Interacción en Chrome'
            actions.append('Apertura del formulario con Nuevo y comprobación del selector')
        elif path == '/mill-production/create' and query == {'action':'molino-guardado','input':12,'output':10} and not errors:
            if (['GET','/mill-production/item/tables',200] not in check['calls']
                    or check['calls'].count(['POST','/mill-production',200]) != 1):
                raise ValueError('Falta alta o catálogo original de Molino')
            stage = 'Interacción en Chrome'
            actions.append('Selección del insumo, ingreso de 12 unidades, rendimiento de 10 y confirmación del movimiento de almacén')
        elif path == '/mill-production/create' and isinstance(query, dict) and not errors:
            if query != {'action': 'molino-insumo', 'input': 12, 'output': 10} or ['GET', '/mill-production/item/tables', 200] not in check['calls']:
                raise ValueError('Falta comprobar cantidades en el diálogo de molienda')
            stage = 'Interacción en Chrome'
            actions.append('Apertura de insumos, edición de cantidades a moler y obtenida y cierre sin registrar')
        elif path == '/search' and isinstance(query, dict) and not errors:
            if query != {'action': 'buscar-factura', 'total': 232} or check['calls'].count(['POST', '/search', 200]) != 2:
                raise ValueError('Falta la comparación de importes en la búsqueda')
            stage = 'Interacción en Chrome'
            actions.append('Factura FF01-100 rechazada con importe 231 y encontrada con 232 Bs')
        elif path == '/dashboard/sales-by-product' and isinstance(query, dict) and not errors:
            endpoint = '/dashboard/data_aditional'
            if (query.get('action') != 'movimientos' or query.get('endpoint') != endpoint
                    or query.get('method') != 'POST' or type(query.get('rows')) != int or query['rows'] < 0
                    or check['calls'].count(['POST', endpoint, 200]) < 3):
                raise ValueError(f'Consulta incompleta para {path}')
            stage = 'Interacción en Chrome'
            actions.append(f"Consulta mediante Ordenar por movimientos, restauración y cotejo de {query['rows']} filas")
        elif path in ('/lista', '/extra_info_items', '/cuenta/payment_index', '/cuenta/configuration',
                      '/guest-register/pending-payment', '/pos/payment') and isinstance(query, dict) and not errors:
            if query.get('action') != 'contenido-web' or query.get('texts', 0) < 1 or query.get('controls', -1) < 0:
                raise ValueError(f'Comparación web incompleta para {path}')
            stage = 'Comparación web y PWA'
            actions.append(f"Cotejo de {query['texts']} textos y {query['controls']} elementos con sus estilos y enlaces")
        elif path in ('/devolutions/create', '/transfers/create') and isinstance(query, dict) and not errors:
            transfer = path == '/transfers/create'
            endpoint = path.replace('/create', '/search-items')
            if check['calls'].count(['POST' if transfer else 'GET', endpoint, 200]) < 2:
                raise ValueError(f'Búsqueda de producto incompleta para {path}')
            if transfer:
                stock = query.get('stock', '')
                if (query.get('action') != 'consulta-stock' or not re.fullmatch(r'/transfers/stock/[1-9][0-9]*/[1-9][0-9]*', stock)
                        or ['GET', stock, 200] not in check['calls']
                        or ['GET', '/transfers/items/' + stock.split('/')[-1], 200] not in check['calls']):
                    raise ValueError('Falta cotejar el almacén del traslado')
            elif query != {'action': 'seleccion-producto', 'selected': True}:
                raise ValueError('Falta seleccionar producto de devolución')
            stage = 'Interacción en Chrome'
            actions.append('Búsqueda vacía y selección de producto con ' + ('consulta de stock' if transfer else 'cierre del diálogo'))
        elif path == '/inventories/configuration' and isinstance(query, dict) and not errors:
            if (query.get('action') != 'revision-inventario' or query.get('restored') is not True or query.get('controls', 0) < 3
                    or check['calls'].count(['POST', path, 200]) != 2
                    or check['calls'].count(['GET', path + '/record', 200]) < 3):
                raise ValueError('Falta comprobar la restauración de la revisión de inventario')
            stage = 'Interacción en Chrome'
            actions.append('Comparación web, cambio y restauración de Revisión de inventario con recargas')
        elif path == '/company_accounts/create' and isinstance(query, dict) and not errors:
            if (query != {'action': 'cuentas-restauradas', 'fields': 8}
                    or check['calls'].count(['POST', '/company_accounts', 200]) != 2
                    or check['calls'].count(['GET', '/company_accounts/record', 200]) < 3):
                raise ValueError('Falta comprobar el guardado y la restauración de cuentas contables')
            stage = 'Interacción en Chrome'
            actions.append('Guardado de código con ceros iniciales y restauración, ocho campos comprobados tras cada recarga')
        elif path == '/login-page' and isinstance(query, dict) and not errors:
            if (query != {'action': 'login-guardado', 'restoredLink': True, 'formats': ['png', 'svg', 'webp']}
                    or check['calls'].count(['POST', '/login-page/update', 200]) != 2
                    or check['calls'].count(['POST', '/login-page/upload-bg-image', 200]) != 3
                    or check['calls'].count(['GET', path, 200]) < 6):
                raise ValueError('Falta comprobar el diseño del acceso tras las recargas')
            stage = 'Interacción en Chrome'
            actions.append('Guardado y restauración de enlace, carga de fondo y verificación de imagen tras recargar')
        elif path == '/claims' and isinstance(query, dict) and not errors:
            state, channel = query.get('state'), query.get('channel')
            if (query.get('action') != 'reclamos-catalogos' or query.get('restored') is not True
                    or type(state) != int or state < 1 or type(channel) != int or channel < 1):
                raise ValueError('Faltan identificadores de ensayo o restauración del widget de reclamos')
            checks = [('GET', '/claims/records', 3), ('GET', '/claimChannels/records', 3),
                      ('POST', '/claimChannels/store', 1), ('DELETE', f'/claimChannels/destroy/{channel}', 1),
                      ('GET', '/statusClaim/records', 4), ('POST', '/statusClaim/store', 1),
                      ('PUT', f'/statusClaim/update/{state}', 1), ('DELETE', f'/statusClaim/destroy/{state}', 1),
                      ('GET', '/claims/widget-settings', 3), ('PUT', '/claims/widget-settings', 2)]
            for method, endpoint, count in checks:
                if check['calls'].count([method, endpoint, 200]) < count:
                    raise ValueError(f'Prueba incompleta de reclamos en {endpoint}')
            stage = 'Interacción en Chrome'
            actions.append('Filtro y limpieza, alta y baja de canal, alta, edición y baja de estado y restauración de visibilidad de empresa')
        elif path == '/finances/income/create' and isinstance(query, dict) and not errors and query.get('action') == 'ingreso-guardado':
            income_id = query.get('id')
            if (type(income_id) is not int or income_id < 1
                    or query != {'action':'ingreso-guardado', 'id':income_id, 'total':'23.15', 'pdf':True, 'cash':True, 'listed':True}
                    or ['GET', '/finances/income/records', 200] not in check['calls']
                    or check['calls'].count(['POST', '/finances/income', 200]) != 1
                    or check['calls'].count(['GET', f'/finances/income/record/{income_id}', 200]) < 2
                    or not any(method == 'GET' and status == 200 and re.fullmatch(
                        r'/finances/income/print/[a-f0-9-]{36}/a4', endpoint)
                        for method, endpoint, status in check['calls'])):
                raise ValueError('Ingreso sin asiento de caja comprobado o sin descarga verificada')
            stage = 'Interacción en Chrome'
            actions.append('Alta y relectura de un ingreso por 23,15 Bs con una partida, un cobro en caja y descarga del PDF A4')
        elif path == '/bank_loan/create' and isinstance(query, dict) and not errors and query.get('action') == 'prestamo-guardado':
            loan_id = query.get('id')
            if (type(loan_id) is not int or loan_id < 1 or query.get('total') != '100.01'
                    or query.get('fees') != ['33.34', '33.34', '33.33']
                    or query.get('listed') is not True or ['GET', '/bank_loan/records', 200] not in check['calls']
                    or check['calls'].count(['POST', '/bank_loan', 200]) != 1
                    or ['GET', '/bank_loan/tables', 200] not in check['calls']
                    or check['calls'].count(['GET', f'/bank_loan/record/{loan_id}', 200]) < 2):
                raise ValueError('Falta validar el préstamo y sus tres cuotas')
            stage = 'Interacción en Chrome'
            actions.append('Registro de préstamo de ensayo y lectura posterior de capital de 100 Bs, interés de 0,01 Bs y tres cuotas por 100,01 Bs')
        elif (path in ('/dispatches/create', '/dispatches/create_new/quotation/1', '/order-forms/dispatch-create/1')
              and isinstance(query, dict) and not errors and query.get('action') == 'entrega-local'):
            delivery = query.get('id')
            relation, description = {
                '/dispatches/create': (None, 'directa'),
                '/dispatches/create_new/quotation/1': ('reference_quotation_id', 'desde cotización'),
                '/order-forms/dispatch-create/1': ('reference_order_form_id', 'desde pedido'),
            }[path]
            if (type(delivery) is not int or delivery < 1 or query.get('source') != relation
                    or not re.fullmatch('TT01-[0-9]{8,}', query.get('number',''))
                    or check['calls'].count(['POST','/dispatches',200]) != 1
                    or check['calls'].count(['GET',f'/dispatches/record/{delivery}',200]) < 2
                    or ['GET','/dispatches/get_delivery_addresses/2',200] not in check['calls']
                    or (not relation and ['GET','/documents/search-items',200] not in check['calls'])):
                raise ValueError(f'Falta el registro local de entrega en {path}')
            stage = 'Interacción en Chrome'
            actions.append(f"Orden de entrega {description} {query['number']}, motivo 22, transporte público, consulta y reintento con la misma clave sin descuento de existencias")
        elif path in ('/bank_loan/create', '/order-forms/dispatch-create/1',
                      '/live-app', '/order-forms/create', '/finances/income/create', '/documents/note/1',
                      '/ecommerce/configuration') and isinstance(query, dict) and not errors:
            action, label = {
                '/live-app': ('correo-local', 'Escritura y borrado del correo de ensayo'),
                '/order-forms/create': ('cliente-pedido', 'Selección local del cliente de ensayo'),
                '/finances/income/create': ('detalle-ingreso', 'Edición del cliente y apertura y cierre del detalle'),
                '/documents/note/1': ('partida-original', 'Agregar y quitar una partida sin emitir la nota'),
                '/ecommerce/configuration': ('pestanas-tienda', 'Recorrido de pestañas y retorno al inicio'),
            }.get(path, ('edicion-reversible', 'Edición de campo y restauración sin guardar'))
            if query.get('action') != action or (action == 'pestanas-tienda' and query.get('count', 0) < 5):
                raise ValueError(f'Acción incompleta para {path}')
            stage = 'Interacción en Chrome'
            actions.append(label)
        elif path == '/sale-opportunities/create' and isinstance(query, dict) and not errors:
            record_id = query.get('id')
            if (query.get('action') != 'oportunidad' or type(record_id) != int or record_id < 1
                    or not query.get('number', '').startswith('CASO-') or query.get('total') != '116.00'
                    or check['calls'].count(['GET', '/sale-opportunities/search/customers', 200]) < 2
                    or query.get('pdf') is not True or query.get('edited') is not True
                    or check['calls'].count(['POST', '/sale-opportunities', 200]) != 2
                    or ['GET', f'/sale-opportunities/create/{record_id}', 200] not in check['calls']
                    or ['GET', '/sale-opportunities/search-items/', 200] not in check['calls']
                    or not any(m == 'GET' and status == 200 and re.fullmatch(
                        r'/sale-opportunities/print/[0-9a-f-]{36}/a4', url
                    ) for m, url, status in check['calls'])
                    or ['GET', f'/sale-opportunities/record/{record_id}', 200] not in check['calls']
                    or ['GET', '/sale-opportunities/records', 200] not in check['calls']):
                raise ValueError('Alta de oportunidad incompleta')
            stage = 'Interacción en Chrome'
            actions.append(f"Alta de {query['number']} por 116,00, descarga de PDF A4, cotejo del listado y edición conservando número, UUID y total")
        elif path == '/contracts/create' and isinstance(query, dict) and not errors:
            key = query.get('id')
            if (type(key) is not int or key < 1 or query.get('action') != 'contrato-guardado'
                    or query.get('total') != 116 or not re.fullmatch(r'CNT-0*' + str(key), query.get('number', ''))
                    or query.get('pdf') is not True or query.get('download') is not True
                    or check['calls'].count(['GET', '/contracts/search/customers', 200]) < 2
                    or ['GET', '/contracts/search-items/', 200] not in check['calls']
                    or check['calls'].count(['POST', '/contracts', 200]) != 1
                    or check['calls'].count(['GET', f'/contracts/record/{key}', 200]) < 2
                    or not all(any(m == 'GET' and status == 200 and re.fullmatch(
                        rf'/contracts/{name}/[0-9a-f-]{{36}}/a4', url
                    ) for m, url, status in check['calls']) for name in ['print', 'download'])):
                raise ValueError('Contrato sin confirmación, consulta o PDF A4')
            stage = 'Interacción en Chrome'
            actions.append(f"Alta de {query['number']} por 116 Bs sin cobro, consulta y verificación del PDF con Imprimir A4 y Descargar A4")
        elif path == '/order-notes/create' and isinstance(query, dict) and not errors:
            if set(orders) != {True, False}:
                raise ValueError('Faltan pedidos con o sin anticipo')
            records = set()
            for advance, sample in orders.items():
                record_id = sample['query'].get('id')
                events = sample['calls']
                if (type(record_id) is not int or record_id < 1 or record_id in records
                        or sample['query'] != {'action': 'pedido-guardado', 'endpoint': '/order-notes/search/customers',
                                               'itemSearch': '/order-notes/search-items', 'total': 116,
                                               'id': record_id, 'advance': advance, 'edited': True,
                                               'updatedTotal': 116 if advance else 200}
                        or events.count(['GET', '/order-notes/search/customers', 200]) < 2
                        or ['GET', '/order-notes/search-items/', 200] not in events
                        or events.count(['POST', '/order-notes', 200]) != 1
                        or ['GET', '/order-notes/option/tables', 200] not in events
                        or ['GET', f'/order-notes/record2/{record_id}', 200] not in events
                        or ['GET', f'/order-notes/edit/{record_id}', 200] not in events
                        or events.count(['GET', f'/order-notes/record/{record_id}', 200]) < 2
                        or (not advance and ['GET', '/order-notes/table/items', 200] not in events)
                        or events.count(['POST', '/order-notes/update', 200]) != 1):
                    raise ValueError('Guardado de pedido incompleto')
                records.add(record_id)
            check = dict(check, calls=orders[False]['calls'] + orders[True]['calls'])
            stage = 'Interacción en Chrome'
            actions.append('Dos pedidos distintos por 116 Bs cada uno, confirmación y relectura de una partida por pedido, uno sin anticipo y otro con anticipo en efectivo por el total')
        elif path in ('/order-notes/edit/1', '/quotations/edit/1',
                      '/contingencies/create', '/dispatches/create',
                      '/dispatches/create_new/quotation/1') and isinstance(query, dict) and not errors:
            endpoint = '/' + path.split('/')[1] + '/search/customers'
            if path.startswith('/dispatches/'):
                endpoint = '/store/get_customers'
            elif path == '/contingencies/create':
                endpoint = '/documents/search/customers'
            if (query != {'action': 'busqueda-cliente', 'endpoint': endpoint, 'selected': True}
                    or check['calls'].count(['POST' if path.startswith('/dispatches/') else 'GET', endpoint, 200]) < 2):
                raise ValueError(f'Búsqueda de cliente incompleta para {path}')
            stage = 'Interacción en Chrome'
            actions.append('Búsqueda remota sin coincidencias y selección de un cliente, sin guardar')
        elif path == '/sale-notes/create' and isinstance(query, dict) and not errors and query.get('action') == 'nota-guardada':
            note_id = query.get('id')
            if (type(note_id) is not int or note_id <= 0 or query.get('total') != 100 or query.get('selected') is not True
                    or query.get('cash') is not True or query.get('pdf') is not True
                    or check['calls'].count(['POST', '/sale-notes', 200]) != 1
                    or check['calls'].count(['POST', '/cash/cash_document', 200]) != 1
                    or check['calls'].count(['GET', f'/sale-notes/record/{note_id}', 200]) < 2
                    or ['GET', '/sale-notes/search/customers', 200] not in check['calls']
                    or ['GET', '/sale-notes/table/items', 200] not in check['calls']
                    or ['GET', '/consigneds/addresses/', 200] not in check['calls']):
                raise ValueError('Falta la emisión, confirmación de caja o PDF de la nota')
            stage = 'Interacción en Chrome'
            actions.append('Cliente, consignatario y dirección, emisión al contado por 100 Bs, vínculo de caja y PDF A4 privado')
        elif path == '/sale-notes/create' and query == {'action': 'nota-borrador', 'selected': True, 'total': 100} and not errors:
            if (['GET', '/sale-notes/search/customers', 200] not in check['calls']
                    or ['POST', '/documents/item_lots', 200] not in check['calls']
                    or not any(m == 'GET' and u.startswith('/consigneds/search_by_customer/') and c == 200
                               for m, u, c in check['calls'])
                    or not any(m == 'GET' and u.rstrip('/') == '/consigneds/addresses' and c == 200
                               for m, u, c in check['calls'])
                    or any(m == 'POST' and u == '/sale-notes' for m, u, c in check['calls'])):
                raise ValueError('Selección o partida incompleta para la nota de venta')
            stage = 'Interacción en Chrome'
            actions.append('Cliente, artículo de 100 Bs y selección de consignatario y dirección con la partida en pantalla, sin emitir')
        elif path in ('/documents/create', '/documents/create_tensu', '/sale-notes/create') and isinstance(query, dict) and not errors:
            if path.endswith('tensu'):
                valid = (query == {'action': 'cliente', 'selected': True}
                         and ['GET', '/documents/search/customers', 200] in check['calls'])
                action = 'Búsqueda remota y selección del cliente. El formulario Tensu original detiene el envío en submit()'
            else:
                valid = (query == {'action': 'consignado', 'selected': True}
                         and any(m == 'GET' and u.startswith('/consigneds/search_by_customer/') and c == 200
                                 for m, u, c in check['calls'])
                         and any(m == 'GET' and u.rstrip('/') == '/consigneds/addresses' and c == 200
                                 for m, u, c in check['calls']))
                action = 'Selección de cliente, consignatario y dirección vinculada, sin emitir'
            if not valid:
                raise ValueError(f'Falta selección en {path}')
            stage = 'Interacción en Chrome'
            actions.append(action)
        elif path in ('/pos', '/pos/fast', '/pos/garage', '/pos?fullscreen=1') and isinstance(query, dict) and not errors:
            if (query != {'action': 'catalogo-pos', 'found': True, 'restored': True}
                    or check['calls'].count(['GET', '/pos/search_items_cat', 200]) < 2
                    or ['GET', '/pos/items', 200] not in check['calls']):
                raise ValueError(f'Catálogo POS incompleto para {path}')
            stage = 'Interacción en Chrome'
            actions.append('Búsqueda sin coincidencias, producto por código y recuperación del catálogo')
        elif path in ('/hotels/rooms', '/hotels/reception') and isinstance(query, dict) and not errors:
            method, endpoint = ('GET', path) if path == '/hotels/rooms' else ('POST', path + '/search')
            if (query != {'action': 'habitaciones', 'method': method, 'endpoint': endpoint, 'rows': 2}
                    or check['calls'].count([method, endpoint, 200]) < (4 if method == 'GET' else 3)):
                raise ValueError(f'Filtro de habitaciones incompleto en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Consulta mediante filtro de habitación, cero resultados, una coincidencia y recuperación de dos filas')
        elif path == '/hotels/reception/1/rent/checkout' and isinstance(query, dict) and not errors and query.get('action') == 'hotel-cerrado':
            receipt = query.get('id')
            post = path + '/operation'
            if (type(receipt) is not int or receipt < 1 or query.get('initial') != 232
                    or query.get('restored') is not True or query.get('paid') is not True
                    or check['calls'].count(['POST',post,200]) != 1
                    or check['calls'].count(['POST','/cash/cash_document',200]) != 1
                    or ['GET',f'/sale-notes/record/{receipt}',200] not in check['calls']
                    or not any(m == 'GET' and re.fullmatch(post + '/[a-f0-9-]{36}', u) and c == 200 for m,u,c in check['calls'])):
                raise ValueError('Falta el cierre de la estancia, la consulta de estado o la caja')
            stage = 'Interacción en Chrome'
            actions.append('Recargo de 2,25 Bs y restauración, nota de venta de 232 Bs, estancia pagada, caja y comprobación del mismo cierre al reintentar')
        elif path == '/hotels/reception/1/rent/products' and query == {'action':'hotel-consumo','total':100,'debt':True,'restored':True} and not errors:
            if (check['calls'].count(['POST',path+'/store',200]) != 1 or check['calls'].count(['GET',path,200]) < 2
                    or ['GET','/documents/search-items/',200] not in check['calls']
                    or any(m == 'POST' and u in ('/cash/cash_document','/sale-notes','/documents') for m,u,c in check['calls'])):
                raise ValueError('Consumo sin registro, búsqueda o relectura')
            stage = 'Interacción en Chrome'
            actions.append('Cargo pendiente de 100 Bs a la habitación, relectura tras recargar, reintento y comprobación del importe')
        elif path.startswith('/hotels/reception/1/rent') and isinstance(query, dict) and not errors:
            if path.endswith('/checkout'):
                valid = query == {'action': 'recargo', 'initial': 232, 'restored': True}
                detail = 'recargo de 2,25 Bs y restauración del total inicial de 232 Bs, sin emitir'
            elif path.endswith('/products'):
                valid = query == {'action': 'productos', 'closed': True}
                detail = 'apertura y cierre del selector de productos, sin registrar consumos'
            else:
                endpoint = '/hotels/reception/2/rent/store'
                save_call = ['POST', endpoint, 200]
                valid = (query == {'action': 'huesped', 'selected': True, 'endpoint': endpoint, 'payment': 'DEBT', 'total': 116}
                         and save_call in check['calls']
                         and ['GET', '/hotels/reception/data', 200] in check['calls'][check['calls'].index(save_call)+1:]
                         and ['GET', '/hotels/reception', 200] in check['calls']
                         and ['GET', '/hotels/reception/2/rent', 200] in check['calls'])
                detail = 'retorno desde habitación ocupada, selección de disponible y registro del huésped con deuda de 116 Bs y regreso a Recepción sin habitaciones disponibles'
            if not valid:
                raise ValueError(f'Prueba incompleta en {path}')
            stage = 'Interacción en Chrome'
            actions.append('Consulta mediante ' + detail)
        elif path == '/documentary-procedure/files_simplify/create' and isinstance(query, dict) and not errors:
            endpoint = '/documentary-procedure/files_simplify/store'
            if (query != {'action': 'guardar', 'process': 'Proceso QA', 'endpoint': endpoint, 'method': 'POST', 'listed': True}
                    or ['POST', endpoint, 200] not in check['calls']
                    or ['GET', '/documentary-procedure/files_simplify', 200] not in check['calls']
                    or ['POST', '/documentary-procedure/files/calculateDays', 200] not in check['calls']):
                raise ValueError('Alta simplificada incompleta')
            stage = 'Interacción en Chrome'
            actions.append('Consulta mediante alta de expediente con etapa, responsable y verificación en la lista')
        elif path in ('/documentary-procedure/files', '/documentary-procedure/files_simplify', '/documentary-procedure/stadistic') and isinstance(query, dict) and not errors:
            stats = path.endswith('/stadistic')
            endpoint = path if stats else '/documentary-procedure/file/reload'
            if (query.get('method') != 'POST' or query.get('endpoint') != endpoint or query.get('rows') != 1
                    or query.get('action') != ('estadistica' if stats else 'expedientes')
                    or check['calls'].count(['POST', endpoint, 200]) < (1 if stats else 3)):
                raise ValueError(f'Falta verificar el aislamiento de {path}')
            stage = 'Interacción en Chrome'
            actions.append('Consulta mediante Buscar, total de la sucursal sin datos personales' if stats else
                           'Consulta mediante número de expediente, exclusión de otra sucursal y limpieza del filtro')
        elif path in ('/documentary-procedure/offices', '/documentary-procedure/processes') and isinstance(query, dict) and not errors:
            if (query.get('action') != 'filtrar' or query.get('endpoint') != path or query.get('method') != 'GET'
                    or query.get('positive') != ('Caja' if path.endswith('/offices') else 'Proceso QA')
                    or type(query.get('rows')) != int or query['rows'] < 1 or check['calls'].count(['GET', path, 200]) < 4):
                raise ValueError(f'Falta comprobar el filtro de {path}')
            stage = 'Interacción en Chrome'
            actions.append(f"Consulta mediante filtro de nombre y limpieza, {query['rows']} filas recuperadas")
        elif path in ('/account', '/account/format') and isinstance(query, dict) and not errors:
            formats = (['concar', 'concar_simple', 'siscont', 'siscont_excel', 'foxcont', 'contasis', 'adsoft', 'sumerius', 'ejb_excel']
                       if path == '/account' else ['sale', 'purchase', 'garage-gll'])
            if (query.get('action') != 'exportar' or query.get('method') != 'GET' or query.get('verified') != formats
                    or query.get('endpoint') != path + '/download'
                    or check['calls'].count(['GET', path + '/download', 200]) < len(formats)):
                raise ValueError(f'Exportaciones incompletas para {path}')
            stage = 'Interacción en Chrome'
            actions.append('Consulta mediante Generar, archivos verificados de ' + ', '.join(formats))
        elif isinstance(query, dict) and not errors:
            resource = {'/reports/purchases/general_items': '/reports/general-items', '/reports/inventory': '/inventory/report', '/reports/purchases/items': '/reports/items',
                        '/reports/guides/general-items': '/reports/guides'}.get(path, path)
            method = 'POST' if path in ('/finances/to-pay', '/reports/extra-general-items/items', '/reports/consistency-documents') else 'GET'
            suffix = '/lists' if path == '/reports/consistency-documents' else '/records'
            count = query['rows']
            action = {'/reports/inventory': 'inventario', '/finances/unpaid': 'vigente', '/reports/massive-downloads': 'contar',
                      '/reports/download-tray': 'bandeja'}.get(path, 'buscar')
            if (query['endpoint'] != resource + suffix or query['method'] != method
                    or query['action'] != action or type(count) != int or count < 0
                    or [method, query['endpoint'], 200] not in check['calls']):
                raise ValueError(f'Consulta incompleta para {path}')
            stage = 'Interacción en Chrome'
            detail = 'Estado Vigente' if action == 'vigente' else 'Buscar'
            result = ('1 fila' if count == 1 else f'{count} filas') if count else 'sin filas en la muestra'
            if action == 'inventario':
                if (type(query['positive']) != int or not 0 <= query['positive'] <= count
                        or check['calls'].count(['GET', query['endpoint'], 200]) < 3):
                    raise ValueError('Filtro de stock incompleto')
                actions.append(f"Consulta mediante almacén y filtro de stock positivo ({query['positive']} de {count}), regreso a Todos")
            elif path == '/account/summary-report':
                if count < 1 or query.get('excel') is not True or ['GET', path + '/format/download', 200] not in check['calls']:
                    raise ValueError('Falta el Excel del resumen de ventas')
                actions.append('Consulta mediante Buscar, cotejo de la serie y del importe de 232 Bs en Excel')
            elif action == 'contar':
                actions.append(f'Consulta mediante Buscar, contador de documentos verificado ({count})')
            elif action == 'bandeja':
                if count != 1 or check['calls'].count(['GET', query['endpoint'], 200]) < 2:
                    raise ValueError('Falta recarga de la bandeja propia')
                actions.append('Consulta mediante recarga de la bandeja, paginación y aislamiento entre usuarios')
            else:
                actions.append(f'Consulta mediante {detail}, {result}')
        search = check.get('filter')
        if isinstance(search, dict) and not errors:
            endpoint = search['endpoint']
            count = search['rows']
            if (not endpoint.endswith('/records') or not search['column'] or type(count) != int or count < 0
                    or check['calls'].count([search.get('method','GET'), endpoint, 200]) < 3):
                raise ValueError(f'Secuencia de filtro incompleta para {path}')
            stage = 'Interacción en Chrome'
            result = ('0 y recuperación de 1 fila' if count == 1 else f'0 y recuperación de {count} filas')
            if not count:
                result = 'lista inicialmente vacía, sin coincidencia positiva'
            actions.append(f"Filtro y limpieza por {search['column']} en {endpoint}, {result}")
            if path == '/fixed-asset/items' and search.get('positive') is True:
                if not count or search['column'] != 'name' or check['calls'].count(['GET', endpoint, 200]) < 4:
                    raise ValueError('Falta la búsqueda positiva del activo de ensayo')
                actions.append('Filtro por nombre exacto del activo de ensayo con una coincidencia visible')
            if path == '/documents' and search.get('detail'):
                if ['GET', search['detail'], 200] not in check['calls'] or not search['detail'].startswith('/documents/record/'):
                    raise ValueError('Falta el detalle del comprobante')
                actions.append('Apertura del detalle, cotejo de producto y cierre del panel')
                if search.get('pdf'):
                    if not any(m == 'GET' and u.startswith('/downloads/document/pdf/') and c == 200 for m, u, c in check['calls']):
                        raise ValueError('Falta la descarga de la factura')
                    actions.append('Descarga PDF desde el panel y verificación de páginas con pdfinfo')
        if path == '/list-settings' and visual:
            if (visual['errors'] or visual['query'].get('theme') != 'navy'
                    or type(visual['query'].get('compact')) != bool
                    or visual['calls'].count(['POST', '/configurations/visual_settings', 200]) != 2
                    or visual['calls'].count(['GET', '/configurations/record', 200]) < 2):
                raise ValueError('Falta confirmar las preferencias visuales después de recargar')
            check = dict(check, calls=check.get('calls', []) + visual['calls'])
            actions.append('Tema Marino y cambio del menú lateral verificados al recargar')
        if path == '/documents/note/1' and adjustments:
            if set(adjustments) != {False, True} or len({row['query']['id'] for row in adjustments.values()}) != 2:
                raise ValueError('Faltan las dos notas de la factura de ensayo')
            check = dict(check, calls=[call for row in adjustments.values() for call in row['calls']])
            actions = ['Crédito y débito de 1,25 Bs cada uno, relectura desde la factura, siete rechazos por nota y reintento con el mismo identificador']
        if path in invoices:
            invoice = invoices[path]
            required = [['POST', '/documents', 200], ['POST', '/cash/cash_document', 200]]
            if path == '/pos/garage':
                required.append(['GET', '/pos/status_configuration', 200])
            else:
                required.extend([['GET', '/documents/table/items', 200], ['GET', '/documents/locked_emission', 200]])
            kind = {'/pos/garage': 'venta-pos', '/documents/create': 'venta-formulario',
                    '/contingencies/create': 'venta-contingencia'}[path]
            if (invoice['errors'] or invoice['query'] != {'action': kind, 'total': 100,
                    'confirmed': True, 'rejected': [403, 403, 403, 403, 403, 403, 409]}
                    or not all(call in invoice['calls'] for call in required)
                    or not any(m == 'GET' and u.startswith('/documents/record/') and c == 200 for m, u, c in invoice['calls'])):
                raise ValueError(f'Factura incompleta en {path}')
            check = dict(check, calls=check.get('calls', []) + invoice['calls'])
            description = 'Factura de 100 Bs en caja, número confirmado en pantalla, seis rechazos y reenvío 409'
            if path == '/contingencies/create':
                description += ', serie de contingencia 0071'
            actions = [label.removesuffix(', sin emitir').removesuffix(', sin guardar') for label in actions]
            actions.append(description)
        if check and not errors and path in extra_checks:
            stage = 'Interacción en Chrome'
            actions.append('Alta, reapertura y edición con el mismo identificador y recarga de la tabla')
            check = dict(check, calls=check.get('calls', []) + extra_checks[path])
        if check and not errors and path in settings_checks:
            action, writes = settings_checks[path]
            stage = 'Interacción en Chrome'
            actions.append(action)
            check = dict(check, calls=check.get('calls', []) + writes)
        if check and not errors and path in catalog_checks:
            deleted, writes = catalog_checks[path]
            stage = 'Interacción en Chrome'
            actions.append('Alta, edición y eliminación' if deleted else 'Alta y edición')
            if path in ('/documentary-procedure/actions', '/documentary-procedure/documents'):
                actions.append('Filtro de nombre sin coincidencia, con coincidencia y limpieza')
            check = dict(check, calls=check.get('calls', []) + writes)
        if (not errors and path in ('/persons/customers', '/persons/suppliers')
                and 'Persona verificada ' + path in people and any(line.startswith('OK ') for line in people)):
            stage = 'Interacción en Chrome'
            actions.append('Alta, apertura de la ficha, edición y recarga del listado')
        if not errors and path == '/pos/fast' and pos_verified:
            actions.append('Consultas de ambos historiales desde Chrome, sin interacción con los diálogos')
            check = dict(check, calls=check.get('calls', []) + [('GET', endpoint, 200) for endpoint in histories])
        if (not errors and path == '/quotations/create'
                and any(line.startswith('OK Cotizaciones alta y edición ') for line in quotations)
                and {'POST /quotations 200', 'POST /quotations/update 200'} <= {line.strip() for line in quotations}):
            stage = 'Interacción en Chrome'
            actions.append('Alta sin cobros, edición y relectura de observación, partida e importe')
            check = dict(check, calls=check.get('calls', []) + [('POST', '/quotations', 200), ('POST', '/quotations/update', 200)])
        if not errors and path in financial_lists:
            form = financial_lists[path]
            if (form['errors'] or ['GET', path + '/records', 200] not in form['calls']
                    or ['POST', path, 200] not in form['calls']):
                raise ValueError('Listado sin fila guardada en ' + path)
            actions.append('Recarga desde la confirmación del alta y cotejo de número y monto en la fila del mismo identificador')
        purchase = browser.get('/purchases/create', {})
        if (not errors and path == '/purchases/edit/1' and not purchase.get('errors')
                and (purchase.get('query') or {}).get('action') == 'compra-guardada'):
            actions = [action.removesuffix(', sin guardar') for action in actions]
            actions.append(f"Edición directa de la compra de ensayo {purchase['query']['id']} con relectura de observación, partida y total")
            check = dict(check, calls=check.get('calls', []) + [
                call for call in purchase['calls']
                if call[1].startswith(('/purchases/edit/', '/purchases/record/', '/purchases/update'))])
        if not errors and path == '/order-notes/edit/1' and set(orders) == {True, False}:
            actions = [entry.removesuffix(', sin guardar') for entry in actions]
            actions.append('Edición y relectura de dos pedidos de ensayo, uno por 116 Bs con anticipo conservado y otro de 1,16 a 2 unidades por 200 Bs')
            check = dict(check, calls=check.get('calls', []) + [
                call for sample in orders.values() for call in sample['calls']
                if call[1].startswith(('/order-notes/edit/', '/order-notes/record/', '/order-notes/update'))])
        if not errors and path == '/quotations/edit/1':
            direct = next((entry.split()[-1] for entry in quotations
                           if re.fullmatch(r'OK Cotizaciones edición directa [1-9][0-9]*', entry)), None)
            if direct and any(entry.startswith('OK Cotizaciones alta y edición ') for entry in quotations):
                edit_url = '/quotations/edit/' + direct
                record_url = '/quotations/record/' + direct
                entries = [entry.strip() for entry in quotations]
                if (f'GET {edit_url} 200 tenant' not in entries or entries.count('POST /quotations/update 200') < 2
                        or entries.count(f'GET {record_url} 200') < 4):
                    raise ValueError('Evidencia incompleta de edición directa de cotización')
                actions = [action.removesuffix(', sin guardar') for action in actions]
                actions.append('Guardado desde edición directa de una cotización de ensayo y relectura de observación, partida y total')
                check = dict(check, calls=check.get('calls', []) + [
                    ('GET', edit_url, 200), ('POST', '/quotations/update', 200), ('GET', record_url, 200)])
        if not errors and path.startswith('/reports/') and any(line.startswith('OK ') for line in reports):
            formats = ['pdf', 'excel'] + (['pdf-simple'] if path == '/reports/sales' else [])
            downloads = [line.split() for line in reports if line.startswith('GET ' + path + '/')
                         and len(line.split()) == 3 and line.split()[2] == '200']
            if all('Descarga verificada ' + path + ' ' + fmt in reports and
                   ['GET', path + '/' + fmt + '/', '200'] in downloads for fmt in formats):
                stage = 'Interacción en Chrome'
                actions.append('Consulta y descargas PDF y XLSX' + (' y PDF simple' if path == '/reports/sales' else ''))
                check = dict(check, calls=check.get('calls', []) + [(m, u, int(c)) for m, u, c in downloads])
    calls = {}
    for method, endpoint, status in check.get('calls', []):
        if endpoint.startswith('/downloads/document/pdf/'):
            endpoint = '/downloads/document/pdf/{uuid}'
        elif endpoint.startswith('/finances/income/print/'):
            endpoint = '/finances/income/print/{uuid}/a4'
        elif endpoint.startswith('/purchase-quotations/print/'):
            endpoint = '/purchase-quotations/print/{uuid}/a4'
        elif '/rent/checkout/operation/' in endpoint:
            endpoint = endpoint.rsplit('/',1)[0]+'/{uuid}'
        elif endpoint.startswith('/dispatches/record/'):
            endpoint = '/dispatches/record/{id}'
        elif endpoint.startswith('/tasks/') and method == 'DELETE':
            endpoint = '/tasks/{id}'
        elif endpoint.startswith('/series-configurations/') and method == 'DELETE':
            endpoint = '/series-configurations/{id}'
        elif endpoint.startswith('/configurations/webhooks/destroy/'):
            endpoint = '/configurations/webhooks/destroy/{id}'
        elif endpoint.startswith('/purchases/print/'):
            endpoint = '/purchases/print/{uuid}/a4'
        elif endpoint.startswith('/purchase-orders/print/'):
            endpoint = '/purchase-orders/print/{uuid}/a4'
        elif endpoint.startswith('/expenses/print/'):
            endpoint = '/expenses/print/{uuid}/a4'
        elif endpoint.startswith(('/contracts/print/', '/contracts/download/')):
            endpoint = '/contracts/' + endpoint.split('/')[2] + '/{uuid}/a4'
        elif endpoint.startswith('/sale-opportunities/print/'):
            endpoint = '/sale-opportunities/print/{uuid}/a4'
        calls[f'{method}:{endpoint}={status}'] = None
    details[path] = dict(ruta=path, estado=stage, http=code, vista_laravel=int(view), no_store=int(private),
                         layout_tenant=int(layout), incidencias=' '.join(errors), peticiones=' '.join(calls),
                         acciones=', '.join(actions))

lookup = {r['vista']: r for r in screens if r['tipo'] == 'Pantalla'}
views = table('fase_4_cobertura')
areas = defaultdict(set)
areas['Report'].add('/reports/purchases/general_items')
# Legacy names detected by the inventory describe redirects or dead code.
# Only link their tested destinations, never count aliases as another screen.
destinations = {
    'ecommerce::configuration_digital_coupon.index': ('/ecommerce/configuration', 'DiscountCouponController@index redirige a la pestaña discount-coupons.'),
    'hotel::report_hotels.index': ('/reports/report_hotels', 'ReportHotelController@index devuelve report::report_hotels.index antes del retorno antiguo si el giro está activo.'),
    'template::index': ('/advanced', 'TemplateController@index redirige a la configuración avanzada.'),
    'tenant.bank_accounts.index': ('/list-bank-accounts', 'BankAccountController@index y create redirigen al listado de cuentas.'),
    'tenant.charge_discounts.form': ('/charge_discounts', 'ChargeDiscountController@create redirige al índice de reglas fiscales.'),
    'tenant.charge_discounts.index': ('/charge_discounts', 'El índice usa tenant.settings.charge_discounts.'),
    'tenant.configurations.form': ('/advanced', 'ConfigurationController@create redirige a la configuración avanzada.'),
    'tenant.items.form': ('/cash', 'El único GET de esta referencia en el inventario es /cash/create. CashController@create redirige a Caja. Los demás métodos carecen de GET asociado.'),
}
for row in views:
    if row['tipo'] == 'Referencia':
        path, note = destinations[row['vista']]
        if details[path]['http'] != 200 or details[path]['incidencias']:
            raise ValueError(f'Destino de referencia pendiente de comprobación en {path}')
        row.update(estado='Referencia resuelta', pantalla_pwa=path,
                   observacion=note + ' Destino con HTTP 200 en Chrome. Referencia revisada en código.')
        continue
    if row['tipo'] != 'Pantalla' or row['estado'] == 'PWA independiente':
        continue
    name = row['vista']
    reference = lookup.get(name)
    if not reference:
        continue
    path = reference['ruta_ensayo'].split('#')[0]
    if reference['resultado'] == 'Sin ruta propia' and not path:
        row.update(estado='Sin ruta propia', observacion=reference['observacion'])
    elif reference['perfil'] == 'web' and path in details:
        rec = details[path]
        row.update(pantalla_pwa=path, estado=rec['estado'])
        row['observacion'] = 'HTTP ' + str(rec['http']) + '. ' + (rec['acciones'] or (
            'Revisar consultas y acciones.' if rec['http'] == 200 else 'Revisar permiso, perfil o contexto.'))
        if rec['http'] == 200:
            areas[row['area']].add(path)
    elif name == 'dashboard::seller' and 'Acceso y cierre de vendedor' in seller:
        row.update(pantalla_pwa=path, estado='Interacción en Chrome',
                   observacion='Inicio de vendedor. Usuarios oculto y acceso directo denegado. Cierre de sesión.')
    elif name == 'tenant.auth.login' and complete:
        row.update(pantalla_pwa='/sab-ui/acceso', estado='Interacción en Chrome',
                   observacion='Formulario Blade original, sesión y cierre.')
    elif name in web and reference['perfil'] in ('guest', 'client'):
        check = web[name]
        ok = check['status'] == 200 and check['content'] and not check['errors'] and all(c < 400 for c, _ in check['req'])
        row.update(estado='Web separada' if ok else 'Revisar web separada',
                   observacion=f"{reference['perfil']} {path} HTTP {check['status']}. Recursos bloqueados: {len(check['blocked'])}. Sin sesión de empleado.")
    elif name in ('ecommerce::document_list.order_detail', 'ecommerce::document_list.quotation_detail'):
        parent = web.get(name.removesuffix('_detail'), {})
        if 'detalle' in parent.get('actions', []):
            row.update(estado='Web separada', observacion='Detalle abierto en el portal de clientes.')
    if name in web and reference['perfil'] == 'web' and row['estado'] == 'Revisar':
        check = web[name]
        ok = check['status'] == 200 and check['content'] and not check['errors'] and all(c < 400 for c, _ in check['req'])
        if ok and details[path]['http'] == 403:
            details[path].update(estado='Acceso separado', acciones='Empleado rechazado con 403 y acceso web independiente verificado con HTTP 200')
        row.update(estado='Web separada' if ok else 'Revisar web separada',
                   observacion=f"Sesión de empleado HTTP {details[path]['http']}. Acceso web separado HTTP {check['status']}.")


# The Blade namespace can differ from the module that handles a request.
# Match calls observed in this run, never infer success from the route list.
services = {
    'Dispatch': 'GET /drivers/columns',
    'DocumentFormLayout': 'GET /document-form-layout/invoice',
    'ItemFormLayout': 'GET /item-form-layout/standard',
    'OrderNote': 'GET /order-notes/records',
    'QrApi': 'GET /qrapi/configuration',
    'Services': 'GET /services/exchange/',
    'Store': 'POST /store/get_igv',
}
prior = {row['area']: row['complemento'] for row in table('verificacion_modulos')}
modules = table('fase_4_modulos')
for row in modules:
    paths = areas.get(row['area'], set())
    row['rutas_originales_en_prueba'] = ' '.join(sorted(paths))
    row['referencia_web_previa'] = prior[row['area']]
    target = services.get(row['area'])
    observed = {f'{method} {uri}' for check in browser.values() for method, uri, code in check['calls']
                if target and code == 200 and (f'{method} {uri}' == target or
                   (target.endswith('/') and f'{method} {uri}'.startswith(target)))}
    if pos_verified and row['area'] in ('ApiPeruDev', 'CashReport'):
        prefix = 'GET /service/exchange/' if row['area'] == 'ApiPeruDev' else 'GET /cash-reports/catalog'
        observed.update(line.strip()[:-4] for line in pos if line.startswith(prefix) and line.strip().endswith(' 200'))
    if row['area'] == 'Pos' and pos_verified:
        observed.update('GET ' + endpoint for endpoint in histories)
    row['consultas_auxiliares_pwa_200'] = ' '.join(sorted(observed))
    if not paths:
        row['estado_fase_4'] = 'Consulta auxiliar en Chrome' if observed else 'Sin ruta propia verificada en PWA'
    if paths:
        row['estado_fase_4'] = 'Parcial, ver matriz de rutas'
    row['montajes_sin_incidencias'] = sum(details[p]['estado'] in (
        'Comparación web y PWA', 'Montaje en Chrome', 'Interacción en Chrome') for p in paths)
    row['con_incidencias'] = sum(details[p]['estado'] == 'Incidencias en Chrome' for p in paths)
if len(modules) != 49 or sum(r['tipo'] == 'Pantalla' for r in views) != 317:
    raise ValueError('Cambió el inventario de referencia. Revisar las áreas y las vistas.')
print(len(details), Counter(r['estado'] for r in details.values()))
print(len(areas), 'áreas con rutas', Counter(r['estado'] for r in views))
if args.write:
    save('rutas', list(details.values()))
    save('cobertura', views)
    save('modulos', modules)
