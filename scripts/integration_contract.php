<?php

// Load only the versioned route file. No hostname, DB or credentials required.
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use App\Http\Controllers\Tenant\Api\V1\DirectoryController;
use App\Http\Middleware\IntegrationWrite;
use App\Http\Middleware\SubscriptionInput;

require dirname(__DIR__).'/vendor/autoload.php';

$app = new Application(dirname(__DIR__));
$router = new Router(new Dispatcher($app), $app);
$app->instance('router', $router);
Facade::setFacadeApplication($app);
$router->namespace('App\Http\Controllers')->prefix('api/v1')->group(base_path('routes/tenant-v1.php'));

$path = base_path('docs/sab-v1.openapi.json');
$spec = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$old = $spec['paths'];
$paths = [];
$spec['info']['description'] = 'Empresa por hostname. Bearer limitado a la sucursal y los permisos del administrador. Escrituras con Idempotency-Key UUID. Los importes se transportan como cadenas decimales.';
$subscriptionLine = [
    'type'=>'object','additionalProperties'=>false,
    'required'=>['item_id','quantity','unit_value','unit_price','price_type_id','affectation_igv_type_id','total'],
];
foreach (explode(',',SubscriptionInput::LINE_FIELDS) as $field) {
    $subscriptionLine['properties'][$field] = match ($field) {
        'item_id'=>['type'=>'integer','minimum'=>1],
        'warehouse_id'=>['type'=>'integer','minimum'=>1,'nullable'=>true],
        default=>['type'=>'string'],
    };
}
foreach ($router->getRoutes() as $route) {
    $controller = $route->getActionName();
    $uri = substr($route->uri(),3);
    $verb = strtolower($route->methods()[0]);
    if (isset($paths[$uri][$verb])) throw new RuntimeException('Duplicado '.$uri);
    $method = new ReflectionMethod(...explode('@',$controller));
    $access = array_values(array_filter($route->middleware(), fn ($name) => str_starts_with($name, 'tenant.access:')));
    $write = $verb !== 'get';
    $resource = $route->getAction('resource');
    $area = explode('/', $uri)[2];
    $id = str_replace(['/', '-', '{', '}'], ['_', '_', '', ''], $verb.$uri);
    $operation = [
        'operationId'=>$id, 'tags'=>[$area], 'x-sab-controller'=>$controller, 'x-sab-access'=>$access,
        'x-sab-scope'=>$area.($write ? ':write' : ':read'),
        'parameters'=>[], 'responses'=>[],
    ];
    foreach ($route->parameterNames() as $key) {
        $operation['parameters'][] = [
            'in'=>'path','name'=>$key,'required'=>true,'schema'=>['type'=>'string','pattern'=>'^('.($route->wheres[$key] ?? '[^/]+').')$'],
        ];
    }
    if ($write) {
        $operation['parameters'][] = ['in'=>'header','name'=>'Idempotency-Key','required'=>true,'schema'=>['type'=>'string','format'=>'uuid']];
        if ($verb !== 'delete') {
            $fields = IntegrationWrite::FIELDS[$resource] ?? '';
            if ($resource === 'users' && $verb === 'put') $fields = 'name';
            if ($resource === 'users' && str_ends_with($uri, '/toggle')) $fields = 'active';
            if ($resource === 'payment-method-types' && $verb === 'post') $fields .= ' id';
            if (in_array($area, ['brands','categories'],true)) $fields = 'name';
            $kind = $route->getAction('operation');
            if ($kind === 'payment') $fields = \App\Http\Middleware\IntegrationOperation::MONEY;
            if ($kind === 'payment-alias') $fields = 'document_id '.\App\Http\Middleware\IntegrationOperation::MONEY;
            if ($kind === 'reverse') $fields = 'reason';
            if ($route->getAction('report')) $fields = 'date_start date_end';
            if ($area === 'cash-settings') $fields = 'available_cash_report_seller';
            if ($area === 'subscriptions' && str_ends_with($uri,'/pay')) $fields = 'amount';
            if ($area === 'subscriptions' && str_ends_with($uri,'/notify')) $fields = str_contains($uri,'{id}') ? 'medium' : 'medium ids';
            if ($area === 'subscriptions' && str_ends_with($uri,'/status')) $fields = 'status';
            if ($uri === '/v1/price-labels/order') $fields='labels';
            if ($area === 'inventory' && str_ends_with($uri,'/reverse')) $fields='reason';
            $schema = ['type'=>'object'];
            if ($fields) {
                $schema['additionalProperties'] = false;
                foreach (explode(' ', $fields) as $key) {
                    $schema['properties'][$key] = match ($key) {
                        'ids','labels'=>['type'=>'array','items'=>['type'=>$key === 'ids' ? 'integer' : 'object']],
                        'available_cash_report_seller'=>['type'=>'boolean'],
                        'date_start','date_end'=>['type'=>'string','format'=>'date'],
                        'amount','reason','medium'=>['type'=>'string'],
                        'levels','modules'=>['type'=>'array','items'=>['type'=>'integer']],
                        'password','password_confirmation'=>['type'=>'string','format'=>'password','writeOnly'=>true],
                        'is_active','active','is_default','available_for_change','dedicated','contingency','show_in_documents'=>['type'=>'boolean'],
                        'initial_balance','minimum_commission','commission_percentage'=>['type'=>'string','example'=>'10.00'],
                        default=>['description'=>'Valor admitido por el formulario de SAB'],
                    };
                }
            }
            $operation['requestBody'] = ['required'=>true,'content'=>['application/json'=>['schema'=>$schema]]];
        }
    }
    if ($resource && $method->getName() === 'index') {
        foreach (['cursor'=>['type'=>'string'], 'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>30]] as $name=>$schema) {
            $operation['parameters'][] = ['name'=>$name,'in'=>'query','schema'=>$schema];
        }
        $operation['x-sab-columns'] = explode(' ',DirectoryController::RESOURCES[$resource][1]);
    }
    if ($uri === '/v1/customers' && $verb === 'get') $resource = 'customers';
    if (!empty($old[$uri][$verb]) && $controller === ($old[$uri][$verb]['x-sab-controller'] ?? null)) {
        foreach (['summary','description','requestBody','parameters'] as $field) {
            if (!$resource && !$route->getAction('operation') && !$route->getAction('report') && isset($old[$uri][$verb][$field])) $operation[$field]=$old[$uri][$verb][$field];
        }
    }
    $operation['responses']['200'] = ['description'=>'Operación procesada por SAB'];
    foreach ([401=>'UNAUTHENTICATED',403=>'FORBIDDEN',404=>'NOT_FOUND',409=>'CONFLICT',415=>'UNSUPPORTED_MEDIA_TYPE',422=>'VALIDATION_ERROR',429=>'TOO_MANY_REQUESTS',503=>'UNAVAILABLE'] as $code=>$label) {
        $operation['responses'][$code] = ['description'=>$label];
    }
    if ($route->getAction('report')) {
        unset($operation['responses']['200']);
        $operation['responses']['202'] = ['description'=>'Trabajo aceptado en la bandeja privada'];
    }
    if (str_ends_with($uri,'/download')) {
        $operation['responses']['200']['content'] = array_fill_keys(['text/csv','application/zip'],['schema'=>['type'=>'string','format'=>'binary']]);
    }
    if ($resource && $method->getName() === 'index') {
        $operation['responses']['200']['content']['application/json']['schema'] = [
            'type'=>'object','required'=>['success','data','pagination'],
            'properties'=>[
                'success'=>['type'=>'boolean'],
                'data'=>['type'=>'array','items'=>['type'=>'object','properties'=>array_fill_keys(
                    $operation['x-sab-columns'],['description'=>'Columna pública del recurso en la sucursal']
                )]],
                'pagination'=>['type'=>'object','properties'=>[
                    'has_more'=>['type'=>'boolean'],'next_cursor'=>['type'=>'string','nullable'=>true],
                ]],
            ],
        ];
    }
    if ($write && $verb !== 'delete' && $area === 'subscriptions') {
        $body = &$operation['requestBody']['content']['application/json']['schema'];
        if (in_array(SubscriptionInput::class,$route->middleware(),true)) {
            $plan = str_starts_with($uri,'/v1/subscriptions/plans');
            $body = ['type'=>'object','additionalProperties'=>false,'required'=>$plan ? [
                'name','description','currency_type_id','payment_method_type_id','quantity_period','items','total',
            ] : ['suscription_plan_id','start_date','parent_customer_id']];
            foreach ($plan ? SubscriptionInput::PLAN_FIELDS : SubscriptionInput::SUBSCRIBER_FIELDS as $field) {
                $body['properties'][$field] = match ($field) {
                    'quantity_period'=>['type'=>'integer','minimum'=>1,'maximum'=>120],
                    'trial_days'=>['type'=>'integer','minimum'=>0,'maximum'=>365],
                    'unlimited'=>['type'=>'boolean'],
                    'items'=>['type'=>'array','minItems'=>1,'maxItems'=>100,'items'=>$subscriptionLine],
                    'start_date'=>['type'=>'string','format'=>'date'],
                    'suscription_plan_id','parent_customer_id'=>['type'=>'integer','minimum'=>1],
                    'customer_id'=>['type'=>'integer','nullable'=>true,'minimum'=>1],
                    default=>['type'=>'string'],
                };
            }
        } elseif (str_ends_with($uri,'/status')) {
            $body['properties']['status'] = str_contains($uri,'/plans/')
                ? ['type'=>'boolean'] : ['type'=>'string','enum'=>['authorized','paused','canceled','finished']];
            $body['required'] = ['status'];
        } elseif (str_ends_with($uri,'/notify')) {
            $body['properties']['medium'] = ['type'=>'string','enum'=>['email']];
            $body['required'] = array_keys($body['properties']);
            $operation['description'] = 'Ante DELIVERY_UNCERTAIN, conciliar sent, uncertain y pending antes de reintentar.';
        }
        unset($body);
    }
    if ($area === 'order-notes' && in_array($verb,['post','put'],true) && !str_ends_with($uri,'/void')) {
        $editing = $verb === 'put';
        $field = $editing ? 'additional_prepayments' : 'prepayments';
        $operation['description'] = $editing
            ? 'Conserva los anticipos anteriores. Indique previous_prepayment_count si hay anticipos registrados o nuevos. Una versión obsoleta produce 409.'
            : 'Los anticipos se aplican por el medio autorizado de la sucursal hasta el total del pedido.';
        $properties = [
            'date_of_issue'=>['type'=>'string','format'=>'date'],
            'customer_id'=>['type'=>'integer','minimum'=>1],
            'currency_type_id'=>['type'=>'string','enum'=>['VES','USD']],
            'exchange_rate_sale'=>['type'=>'string'],
            'items'=>['type'=>'array','minItems'=>1,'maxItems'=>500,'items'=>['type'=>'object']],
            $field=>['type'=>'array','maxItems'=>100,'items'=>['type'=>'object',
                'required'=>['date_of_payment','payment_method_type_id','original_amount','payment'],
                'properties'=>[
                    'date_of_payment'=>['type'=>'string','format'=>'date'],
                    'payment_method_type_id'=>['type'=>'string'],
                    'original_amount'=>['type'=>'string'],'payment'=>['type'=>'string'],
                ],
            ]],
        ];
        if ($editing) $properties['previous_prepayment_count'] = ['type'=>'integer','minimum'=>0];
        $operation['requestBody']['content']['application/json']['schema'] = [
            'type'=>'object','properties'=>$properties,'required'=>['date_of_issue','customer_id','currency_type_id','exchange_rate_sale','items'],
        ];
    }
    if ($route->getAction('operation') === 'new-document') {
        $operation['description'] = 'Factura nativa SAB. Requiere habilitación fiscal. SAB asigna el vendedor y el correlativo. Enviar la serie autorizada de la sucursal, incluso cuando sea vacía.';
        $schema = ['type'=>'object', 'required'=>[...array_keys(\App\Services\Sellnow\ApiSaleCreation::INVOICE_RULES),'items']];
        foreach ($schema['required'] as $name) {
            $schema['properties'][$name] = match ($name) {
                'serie_documento'=>['type'=>'string','nullable'=>true],
                'numero_documento'=>['type'=>'string','enum'=>['#']],
                'codigo_tipo_documento'=>['type'=>'string','enum'=>['01']],
                'codigo_tipo_moneda'=>['type'=>'string','enum'=>['VES','USD']],
                'fecha_de_emision','fecha_de_vencimiento'=>['type'=>'string','format'=>'date'],
                'datos_del_cliente_o_receptor','totales'=>['type'=>'object'],
                'items'=>['type'=>'array','minItems'=>1,'maxItems'=>500,'items'=>[
                    'type'=>'object','required'=>['descripcion','unidad_de_medida'],
                    'properties'=>[
                        'descripcion'=>['type'=>'string'],'unidad_de_medida'=>['type'=>'string'],
                        'actualizar_descripcion'=>['type'=>'boolean','default'=>false,'description'=>'Requiere items:write y permiso de productos.'],
                    ],
                ]],
                default=>['type'=>'string'],
            };
        }
        $schema['properties']['pagos'] = ['type'=>'array','maxItems'=>100,'items'=>[
            'type'=>'object','required'=>['codigo_metodo_pago','codigo_destino_pago','monto'],
            'properties'=>[
                'codigo_metodo_pago'=>['type'=>'string','minLength'=>2,'maxLength'=>2],
                'codigo_destino_pago'=>['type'=>'string','nullable'=>true,'description'=>'cash o identificador de cuenta activa en la sucursal.'],
                'monto'=>['type'=>'string','example'=>'232.00'],
            ],
        ]];
        $operation['requestBody']['content']['application/json']['schema'] = $schema;
    }
    if ($route->getAction('operation') === 'transfer') {
        $operation['description'] = 'El traslado a otra sede y su reversión requieren también warehouse-{id}:write para el almacén de esa sede.';
    }
    if ($area === 'categories' && $verb === 'post') {
        $operation['requestBody']['content']['application/json']['example'] = ['name'=>'Repuestos de mostrador'];
    }
    if (str_starts_with($uri,'/v1/reports/') && !str_ends_with($uri,'/export')) {
        $operation['parameters'] = array_values(array_filter($operation['parameters'], fn ($p)=>!in_array($p['name'] ?? '', ['date_start','date_end'],true)));
        foreach (['date_start','date_end'] as $date) {
            $operation['parameters'][]=['name'=>$date,'in'=>'query','required'=>true,'schema'=>['type'=>'string','format'=>'date']];
        }
    }
    if ($uri === '/v1/catalogs/related-document-types') {
        $operation['description']='Devuelve una página vacía cuando la empresa carece del catálogo local opcional.';
    }
    $paths[$uri][$verb] = $operation;
}
$spec['paths']=$paths+array_filter($old,fn($path) => !str_starts_with($path, '/v1/'),ARRAY_FILTER_USE_KEY);
$seen = [];
foreach ($spec['paths'] as $uri=>$methods) {
    foreach ($methods as $verb=>$operation) {
        $operationId = $operation['operationId'] ?? str_replace(['/','-','{','}'],['_','_','',''],$verb.$uri);
        if (isset($seen[$operationId])) throw new LogicException('Identificador repetido '.$operationId);
        $seen[$operationId] = true;
        $spec['paths'][$uri][$verb]['operationId'] = $operationId;
        if (str_starts_with($uri,'/v1/')) {
            $spec['paths'][$uri][$verb]['responses']['413'] = ['description'=>'PAYLOAD_TOO_LARGE'];
            $spec['paths'][$uri][$verb]['responses']['415'] = ['description'=>'UNSUPPORTED_MEDIA_TYPE'];
        }
    }
}
file_put_contents($path, json_encode($spec, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL);
echo count($router->getRoutes())." operaciones v1 verificadas\n";

// Optional local reference. Only the Laravel declarations are registered. No controller is invoked.
if (isset($argv[1])) {
    $reference = realpath($argv[1]);
    if (!$reference || basename($reference) !== 'api-crud.php') throw new InvalidArgumentException('Indique routes/api-crud.php.');
    $upstream = new Router(new Dispatcher($app),$app);
    \Illuminate\Support\Facades\Route::swap($upstream);
    $upstream->group([],$reference);
    $csv = fopen(base_path('docs/sab-v1-coverage.csv'),'wb');
    fputcsv($csv,['Método','Origen Pro9.5','Decisión','Acción SAB','Permisos adicionales','Regla','Comprobación'],',','"','');
    $counts = [];
    foreach ($upstream->getRoutes() as $origin) {
        foreach (array_diff($origin->methods(),['HEAD']) as $method) {
            $source = $origin->uri();
            $target = '/v1/'.$source;
            $verb = strtolower($method);
            $status = 'Directa';
            $rule = 'Empresa, permisos y reglas nativas';
            if ($verb === 'patch') {
                $verb = 'put';
                $rule = 'Actualización por PUT con validación completa';
            }
            if (preg_match('~^(expense|purchase|sale-note)-payments/~',$source,$match)) {
                $target = '/v1/'.$match[1].'s/{id}/payments/{payment}/reverse';
                $verb = 'post';
                $rule = 'Reversión con comprobante padre, motivo y evidencia';
            }
            if ($source === 'inventory/transfers/{id}' && $method === 'DELETE') {
                $target .= '/reverse';
                $verb = 'post';
                $rule = 'Movimiento compensatorio vinculado al traslado original';
            }
            if ($source === 'purchases/{id}' && $method === 'DELETE') {
                $target .= '/void';
                $verb = 'post';
                $rule = 'Anulación con trazabilidad';
            }
            if (preg_match('~^subscriptions/plans/\{id\}/(de)?activate$~',$source)) {
                $target = '/v1/subscriptions/plans/{id}/status';
                $verb = 'patch';
                $rule = 'Estado booleano del plan comercial';
            }
            if (preg_match('~^subscriptions(?:/\{id\})?(?:/status)?$~',$source)) {
                $target = str_replace('subscriptions','subscriptions/subscribers',$target);
                if ($verb === 'delete') $target .= '/status';
                if (str_ends_with($target,'/status')) $verb = 'patch';
                $rule = 'Relación comercial por usuario. Baja lógica con historial';
            }
            $normalize = fn ($uri)=>preg_replace('/\{[^}]+\}/','{}',$uri);
            foreach (array_keys($paths) as $pathName) {
                if ($normalize($target) === $normalize($pathName)) {
                    $target = $pathName;
                    break;
                }
            }
            if ($target !== '/v1/'.$source || $verb !== strtolower($method)) $status='Adaptada';
            if ($source === 'items/{id}/stock') $target = '/v1/items/{item}/stock';
            if ($source === 'incomes/{id}' && $verb === 'put') {
                $status = 'Restringida';
                $target .= '/void';
                $verb = 'post';
                $rule = 'El alta de ingreso siempre inserta. Solo anulación y alta independiente';
            }
            if (str_starts_with($source,'subscriptions/')) $rule='Suscripción comercial del actor con módulo y correo verificado. '.$rule;
            if (str_starts_with($source,'documents/')) $rule='Política venezolana, permiso fiscal y estado del documento';
            if (str_starts_with($source,'reports/')) $rule='Cola privada por empresa, sucursal, operador y clave';
            if ($source === 'incomes/{id}' && $method !== 'GET') $rule='El ingreso existente se anula por separado. El alta crea un recurso nuevo';
            if ($source === 'establishments/{id}' && $method === 'DELETE') $rule='La sucursal activa conserva su usuario y series';
            $operation = $paths[$target][$verb] ?? null;
            if (!$operation) {
                $status = 'Restringida';
                $rule = match (true) {
                    str_contains($source,'logo')=>'Identidad y presentación administradas por SAB',
                    str_starts_with($source,'establishments')=>'Conservar sucursal, operaciones y series relacionadas',
                    str_starts_with($source,'payment-method-types')=>'El catálogo local carece de orden manual configurable',
                    str_starts_with($source,'cash-settings')=>'El ajuste de arqueo sigue el contrato local de caja',
                    str_contains($source,'card-brands')=>'Sin catálogo activo equivalente en SAB',
                    default=>'Fiscalidad específica de Perú fuera de los contratos de Venezuela',
                };
                if (str_starts_with($rule,'Fiscalidad')) $status = 'Incompatible fiscal';
            }
            $counts[$status] = ($counts[$status] ?? 0)+1;
            fputcsv($csv,[$method,$source,$status,$operation ? strtoupper($verb).' '.$target : '',
                implode(' + ',$operation['x-sab-access'] ?? []),$rule,
                $operation ? 'TenantIntegrationRoutesTest · '.$operation['operationId'] : 'Revisión de aplicabilidad'],',','"','');
        }
    }
    fclose($csv);
    echo json_encode($counts,JSON_UNESCAPED_UNICODE).PHP_EOL;
}
