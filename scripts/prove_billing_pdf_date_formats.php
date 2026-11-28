<?php
declare(strict_types=1);

use App\Models\Tenant\{Document, DocumentFee, DocumentPayment, Invoice, SaleNotePayment};
use Carbon\CarbonInterface;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
require $root.'/scripts/exact_guard_proof.php';

function need(bool $condition, string $detail): void
{
    if (!$condition) throw new LogicException($detail);
}
function prop(Node $node, string $variable, string $field): bool
{
    return $node instanceof Node\Expr\PropertyFetch && $node->var instanceof Node\Expr\Variable
        && $node->var->name === $variable && $node->name instanceof Node\Identifier && $node->name->toString() === $field;
}

/** Local assignments to the binding, plus any object/array or destructured target that contains it. */
function assignments(array $nodes, string $name): array
{
    $finder = new NodeFinder();
    $out = [];
    foreach ($finder->find($nodes, static fn($node) => $node instanceof Node\Expr\Assign
         || $node instanceof Node\Expr\AssignOp || $node instanceof Node\Expr\AssignRef
         || $node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc
         || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostDec
         || $node instanceof Node\Stmt\Unset_) as $write) {
        $targets = $write instanceof Node\Stmt\Unset_ ? $write->vars : [$write->var];
        if ($finder->findFirst($targets,fn($node)=>$node instanceof Node\Expr\Variable && $node->name===$name)) $out[] = $write;
    }
    return $out;
}
function loopSource(Node $node, string $name, array $nodes): ?Node
{
    for ($candidate=$node->getAttribute('parent'); $candidate instanceof Node; $candidate=$candidate->getAttribute('parent')) {
        if (!$candidate instanceof Node\Stmt\Foreach_ || !$candidate->valueVar instanceof Node\Expr\Variable
            || $candidate->valueVar->name !== $name) continue;
        if ($candidate->byRef || assignments($candidate->stmts,$name)) return null;
        $expr = $candidate->expr;
        if (!$expr instanceof Node\Expr\Variable || $expr->name !== '__currentLoopData') return $expr;
        $statements = $candidate->getAttribute('parent')?->stmts ?? $nodes;
        $offset = array_search($candidate,$statements,true);
        if ($offset === false || $offset < 2) return null;
        $before = $statements[$offset-2];
        $notification = $statements[$offset-1];
        if (!$before instanceof Node\Stmt\Expression || !$before->expr instanceof Node\Expr\Assign
            || !$before->expr->var instanceof Node\Expr\Variable || $before->expr->var->name!=='__currentLoopData'
            || !$notification instanceof Node\Stmt\Expression || !$notification->expr instanceof Node\Expr\MethodCall
            || (string)$notification->expr->name!=='addLoop') return null;
        return $before->expr->expr;
    }
    return null;
}
function safeTemplateBindings(array $nodes, bool $ticketColumnsProven): bool
{
    $finder = new NodeFinder();
    foreach ($finder->find($nodes, static fn($node) => $node instanceof Node\Expr\Variable
        || $node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\Eval_ || $node instanceof Node\Expr\Include_) as $node) {
        if ($node instanceof Node\Expr\Eval_ || $node instanceof Node\Expr\Include_
            || ($node instanceof Node\Expr\Variable && !is_string($node->name))) return false;
        if (!$node instanceof Node\Expr\FuncCall || !$node->name instanceof Node\Name) continue;
        $function = strtolower($node->name->toString());
        if (in_array($function,['parse_str','call_user_func_array'],true)) return false;
        if ($function !== 'extract') continue;
        $argument = $node->args[0]->value ?? null;
        if (!$ticketColumnsProven || count($node->args)!==1 || !$node->args[0] instanceof Node\Arg
            || $node->args[0]->unpack || $node->args[0]->name !== null || !$argument instanceof Node\Expr\StaticCall
            || !$argument->class instanceof Node\Name\FullyQualified
            || $argument->class->toString()!=='App\CoreFacturalo\Helpers\Template\TemplateHelper'
            || !$argument->name instanceof Node\Identifier || $argument->name->name!=='getPersonalizableTicketShowColumns') return false;
    }
    return true;
}
function templateColumnsExposeOnlyPrefixedNames(array $nodes): bool
{
    $finder = new NodeFinder();
    $method = $finder->findFirst($nodes, static fn($node) => $node instanceof Node\Stmt\ClassMethod
        && $node->name->toString() === 'getPersonalizableTicketShowColumns');
    if (!$method) return false;

    $writes = $finder->find($method->stmts ?? [], static fn($node) => $node instanceof Node\Expr\Assign
        || $node instanceof Node\Expr\AssignOp || $node instanceof Node\Expr\AssignRef
        || $node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc
        || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostDec
        || $node instanceof Node\Stmt\Unset_);
    $initial = 0; $prefixed = 0;
    foreach ($writes as $write) {
        $targets = $write instanceof Node\Stmt\Unset_ ? $write->vars : [$write->var];
        if (!$finder->findFirst($targets,static fn($node) => $node instanceof Node\Expr\Variable && $node->name === 'data')) continue;
        if (!$write instanceof Node\Expr\Assign) return false;
        if ($write->var instanceof Node\Expr\Variable && $write->var->name === 'data') {
            if (!$write->expr instanceof Node\Expr\Array_ || $initial++ !== 0) return false;
            $keys = [];
            foreach ($write->expr->items as $item) {
                if (!$item || !$item->key instanceof Node\Scalar\String_) return false;
                $keys[] = $item->key->value;
            }
            sort($keys);
            if ($keys !== ['colspan_label','colspan_total','showColumns']) return false;
            continue;
        }
        if (!$write->var instanceof Node\Expr\ArrayDimFetch || !$write->var->var instanceof Node\Expr\Variable
            || $write->var->var->name !== 'data') return false;
        $key = $write->var->dim;
        if (!$key instanceof Node\Expr\BinaryOp\Concat
            || !$key->left instanceof Node\Scalar\String_ || $key->left->value !== 'show_'
            || !$key->right instanceof Node\Expr\Variable || $key->right->name !== 'column'
            || !$write->expr instanceof Node\Expr\Variable || $write->expr->name !== 'value') return false;
        $loop = $write->getAttribute('parent');
        while ($loop instanceof Node && !$loop instanceof Node\Stmt\Foreach_) $loop = $loop->getAttribute('parent');
        if (!$loop instanceof Node\Stmt\Foreach_ || $loop->keyVar?->name !== 'column'
            || !$loop->valueVar instanceof Node\Expr\Variable || $loop->valueVar->name !== 'value'
            || !$loop->expr instanceof Node\Expr\Variable || $loop->expr->name !== 'showColumns') return false;
        $prefixed++;
    }
    $variables = $finder->find($method->stmts ?? [], static fn($node) => $node instanceof Node\Expr\Variable && $node->name === 'data');
    foreach ($variables as $variable) {
        $parent = $variable->getAttribute('parent');
        if ($parent instanceof Node\Expr\Assign && $parent->var === $variable) continue;
        if ($parent instanceof Node\Expr\ArrayDimFetch && $parent->var === $variable) {
            $assign = $parent->getAttribute('parent');
            if ($assign instanceof Node\Expr\Assign && $assign->var === $parent) continue;
        }
        if ($parent instanceof Node\Stmt\Return_ && $parent->expr === $variable) continue;
        return false;
    }
    $returns = $finder->find($method->stmts ?? [], static function($node) use ($method): bool {
        if (!$node instanceof Node\Stmt\Return_) return false;
        for ($parent=$node->getAttribute('parent'); $parent instanceof Node; $parent=$parent->getAttribute('parent')) {
            if ($parent instanceof Node\Stmt\ClassMethod) return $parent === $method;
            if ($parent instanceof Node\FunctionLike) return false;
        }
        return false;
    });
    return $initial === 1 && $prefixed === 1 && count($returns) === 1
        && $returns[0]->expr instanceof Node\Expr\Variable && $returns[0]->expr->name === 'data';
}
function allowedDates(Node $node, array $nodes, string $template): ?array
{
    if (!$node instanceof Node\Expr\MethodCall || !$node->name instanceof Node\Identifier
        || $node->name->toString() !== 'format' || count($node->args) !== 1
        || !$node->args[0] instanceof Node\Arg || !$node->args[0]->value instanceof Node\Scalar\String_
        || $node->args[0]->unpack || $node->args[0]->name !== null
        || !in_array($node->args[0]->value->value,['Y-m-d','d/m/Y','d-m-Y'],true) || assignments($nodes,'document')) return null;
    $owner = $node->var;
    $pattern = $node->args[0]->value->value;
    $localDocument = preg_match('/^(?:invoice|note)_(?:a4|a5|ticket|ticket_58)\.blade\.php$/D',$template);
    if ($localDocument && prop($owner,'document','date_of_issue')) return ['kind'=>'date of issue','format'=>$pattern];
    if ($localDocument && prop($owner,'invoice','date_of_due')) {
        $writes = assignments($nodes,'invoice');
        if (count($writes)!==1 || !$writes[0] instanceof Node\Expr\Assign || !prop($writes[0]->expr,'document','invoice')
            || $writes[0]->getStartFilePos()>$node->getStartFilePos()) return null;
        return ['kind'=>'due date','format'=>$pattern];
    }
    if ($localDocument && prop($owner,'quote','date')) {
        $loop = loopSource($node,'quote',$nodes);
        if ($loop && prop($loop,'document','fee')) return ['kind'=>'installment date','format'=>$pattern];
    }
    if (preg_match('/^unpaid_(?:a4|ticket|ticket_58)\.blade\.php$/D',$template) && prop($owner,'row','date_of_payment')) {
        $loop = loopSource($node,'row',$nodes);
        $writes = assignments($nodes,'payments');
        if (!$loop instanceof Node\Expr\Variable || $loop->name !== 'payments' || count($writes)!==1
            || !$writes[0] instanceof Node\Expr\Assign || $writes[0]->getStartFilePos()>$node->getStartFilePos()) return null;
        $rhs = $writes[0]->expr;
        if (!$rhs instanceof Node\Expr\Ternary || !prop($rhs->else,'document','payments')
            || !$rhs->if instanceof Node\Expr\MethodCall || !prop($rhs->if->var,'document','payments')
            || (string)$rhs->if->name!=='filter') return null;
        return ['kind'=>'receipt date','format'=>$pattern];
    }
    if ($template==='document_fiscal_totals.blade.php' && $owner instanceof Node\Expr\FuncCall
        && $owner->name instanceof Node\Name && $owner->name->toString()==='optional'
        && count($owner->args)===1 && $owner->args[0] instanceof Node\Arg
        && !$owner->args[0]->unpack && $owner->args[0]->name === null
        && prop($owner->args[0]->value,'document','exchange_rate_date')) return ['kind'=>'exchange rate date','format'=>$pattern];
    return null;
}
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$printer = new Standard();
$blade = new BladeCompiler(new Filesystem(),sys_get_temp_dir());
$columnHelper = 'app/CoreFacturalo/Helpers/Template/TemplateHelper.php';
$helperSource = file_get_contents($root.'/'.$columnHelper);
$helperNodes = exactAuditResolveNames($parser->parse($helperSource) ?? []);
$ticketColumnsProven = templateColumnsExposeOnlyPrefixedNames($helperNodes);
need($ticketColumnsProven, 'Las columnas configurables sólo pueden exponer sus claves prefijadas.');
foreach ([
    '$data["date_of_issue"] = $value;',
    'unset($data["show_total"]);',
    'extract($data);',
    '$alias =& $data;',
    'mutate($data);',
] as $mutation) {
    $mutated=$helperSource;
    $mutated=str_replace('return $data;',$mutation.' return $data;',$mutated);
    need(!templateColumnsExposeOnlyPrefixedNames(exactAuditResolveNames($parser->parse($mutated) ?? [])),
        'El control negativo de alias de columnas no fue rechazado: '.$mutation);
}
need(!safeTemplateBindings($parser->parse('<?php extract($payload);') ?? [],true),'extracción dinámica no verificada');
need(!safeTemplateBindings($parser->parse('<?php $$field = $value;') ?? [],true),'asignación dinámica no verificada');

$controls = [
    ["\$document->date_of_issue->format('Y-m-d');",1],
    ["\$invoice=\$document->invoice;\$invoice->date_of_due->format('d/m/Y');",1],
    ["foreach(\$document->fee as \$quote){\$quote->date->format('d-m-Y');}",1],
    ["\$document=\$report;\$document->date_of_issue->format('Y-m-d');",0],
    ["\$document->date_of_due->format('Y-m-d');",0],
    ["\$document->date_of_issue->addDays(1)->format('Y-m-d');",0],
    ["\$invoice=\$report;\$invoice->date_of_due->format('Y-m-d');",0],
    ["\$invoice=\$document->invoice;\$invoice=\$report;\$invoice->date_of_due->format('Y-m-d');",0],
    ["foreach(\$document->fee as \$quote){\$quote=\$money;\$quote->date->format('d-m-Y');}",0],
    ["foreach(\$money as \$quote){\$quote->date->format('d-m-Y');}",0],
    ["\$document->date_of_issue->format(\$dynamic);",0],
    ["\$document->balance->format('Y-m-d');",0],
    ["\\App\\Support\\Exact\\Decimal::format(\$amount,2);",0],
];
foreach ($controls as [$code,$size]) {
    $nodes = exactAuditResolveNames($parser->parse('<?php '.$code) ?? []);
    need(count($finder->find($nodes,fn($node)=>allowedDates($node,$nodes,'invoice_ticket.blade.php')!==null))===$size,$code);
}

$document = (new Document())->setDateFormat('Y-m-d H:i:s')->setRawAttributes(['date_of_issue'=>'2026-02-12','exchange_rate_date'=>'2026-02-11']);
$invoice = (new Invoice())->setDateFormat('Y-m-d H:i:s')->setRawAttributes(['date_of_due'=>'2026-03-13']);
$quote = (new DocumentFee())->setDateFormat('Y-m-d H:i:s')->setRawAttributes(['date'=>'2026-04-14']);
$docPayment = (new DocumentPayment())->setDateFormat('Y-m-d H:i:s')->setRawAttributes(['date_of_payment'=>'2026-05-15']);
$notePayment = (new SaleNotePayment())->setDateFormat('Y-m-d H:i:s')->setRawAttributes(['date_of_payment'=>'2026-05-15']);
$runtime = [
    'date of issue'=>[$document->date_of_issue,'2026-02-12'],
    'due date'=>[$invoice->date_of_due,'2026-03-13'],
    'installment date'=>[$quote->date,'2026-04-14'],
    'receipt date'=>[$docPayment->date_of_payment,'2026-05-15'],
    'exchange rate date'=>[$document->exchange_rate_date,'2026-02-11'],
];
need($notePayment->date_of_payment instanceof CarbonInterface
    && $notePayment->date_of_payment->format('Y-m-d')==='2026-05-15','cast de cobro de nota');
need(optional(null)->format('d/m/Y')===null,'fecha de tasa opcional');
foreach ($runtime as $what=>[$date,$expected]) need($date instanceof CarbonInterface && $date->format('Y-m-d')===$expected,$what);

$target = $argv[1] ?? '';
$audit = json_decode(file_get_contents($target),true,512,JSON_THROW_ON_ERROR);
$files = [];
foreach ($audit['php_review'] as $row) {
    if ($row['operation']==='format' && str_ends_with($row['file'],'.blade.php') && in_array($row['file'],$audit['scope']['scanned_files'],true)) {
        $files[$row['file']][]=$row;
    }
}
$cases=[];
foreach ($files as $file=>$rows) {
    if (!preg_match('~^app/CoreFacturalo/Templates/pdf/[a-zA-Z0-9_-]+/(?:invoice|note|unpaid)_(?:a4|a5|ticket|ticket_58)\.blade\.php$~D',$file)
        && $file!=='resources/views/pdf/partials/document_fiscal_totals.blade.php') continue;
    $source=file_get_contents($root.'/'.$file);
    $hash=hash('sha256',$source);
    need($hash===$audit['source_hashes'][$file],$file);
    $original=preg_replace_callback('/\{\{--[\s\S]*?--\}\}/',fn($m)=>preg_replace('/[^\n]/',' ',$m[0]),$source);
    $compiled=$blade->compileString($source);
    $nodes=exactAuditResolveNames($parser->parse($compiled) ?? []);
    if (!safeTemplateBindings($nodes,$ticketColumnsProven)) continue;
    $found=[];$positions=[];
    foreach ($finder->findInstanceOf($nodes,Node\Expr\MethodCall::class) as $node) {
        $info=allowedDates($node,$nodes,basename($file));
        if (!$info) continue;
        $fragment=substr($compiled,$node->getStartFilePos(),$node->getEndFilePos()-$node->getStartFilePos()+1);
        $regex='~'.implode('\s*',array_map(fn($piece)=>preg_quote($piece,'~'),preg_split('/\s+/',trim($fragment)))).'~';
        if (!preg_match($regex,$original,$hit,PREG_OFFSET_CAPTURE,$positions[$fragment] ?? 0)) continue;
        $positions[$fragment]=$hit[0][1]+strlen($hit[0][0]);
        $line=substr_count(substr($original,0,$hit[0][1]),"\n")+1;
        $printed=preg_replace('/\s+/',' ',trim($printer->prettyPrintExpr($node)));
        $found[$line.'|'.$printed][]=$info;
    }
    foreach ($rows as $row) {
        $key=$row['line'].'|'.$row['expression'];
        if (!isset($found[$key])) continue;
        $matches=array_filter($rows,fn($r)=>$r['line'].'|'.$r['expression']===$key);
        need(count($matches)===count($found[$key]),$file.' '.$key);
        $proof=$found[$key][0];
        $output=$runtime[$proof['kind']][0]->format($proof['format']);
        $cases[$row['id']]=[
            ...array_intersect_key($row,array_flip(['file','line','symbol','operation','expression'])),
            ...$proof,'example'=>$output,'sha256'=>$hash,
        ];
    }
}
need($cases!==[],'No se acreditaron formatos de fecha.');
$dependencies = [
    'app/CoreFacturalo/Template.php','app/CoreFacturalo/Facturalo.php',
    'app/Models/Tenant/ModelTenant.php','app/Models/Tenant/Document.php','app/Models/Tenant/Invoice.php',
    'app/Models/Tenant/DocumentFee.php','app/Models/Tenant/DocumentPayment.php','app/Models/Tenant/SaleNote.php',
    'app/Models/Tenant/SaleNotePayment.php','modules/Finance/Http/Controllers/UnpaidController.php','composer.lock',
    $columnHelper,
];
echo json_encode(['cases'=>$cases,'controls'=>count($controls)+2,'model_paths'=>$dependencies,
    'dependencies'=>array_combine($dependencies,array_map(fn($file)=>hash_file('sha256',$root.'/'.$file),$dependencies))],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
