<?php

namespace App\Services\Integration;

use App\Models\Tenant\Document;
use App\Support\Exact\Decimal;
use Illuminate\Support\Facades\DB;
use Modules\Report\Services\DocumentCurrencyTotals;

final class ReportSource
{
    // Export projections intentionally omit serialized people, payloads and private links.
    public const REPORTS = [
        'documents'=>'documents.list_document',
        'sale-notes'=>'documents.sale_notes',
        'purchases'=>'purchases.purchases_list',
        'general-items'=>'items.items',
        'sales-consolidated'=>'documents.list_document',
        'massive-documents'=>'documents.list_document',
        'kardex'=>'inventory.inventory_report_kardex',
        'inventory'=>'inventory',
        'finance-movements'=>'finance.finances_movements',
        'global-payments'=>'finance.finances_payments',
    ];

    public static function allowed(\App\Models\Tenant\User $user, string $report): bool
    {
        if (!isset(self::REPORTS[$report]) || !$user->modules()->where('value','reports')->exists()) {
            return false;
        }
        if ($report === 'general-items' && !self::allowed($user,'documents')) return false;
        [$module,$level] = array_pad(explode('.',self::REPORTS[$report],2),2,null);
        $id = $user->modules()->where('value',$module)->value('modules.id');
        return $id && (!$level || $user->levels()->where('module_id',$id)->where('value',$level)->exists());
    }

    public static function query(object $job)
    {
        $db = DB::connection('tenant');
        $branch = $job->establishment_id;
        $locations = $db->table('warehouses')->where('establishment_id', $branch)->select('id');
        $scoped = fn (string $table) => $db->table($table)->where('establishment_id', $branch)
            ->whereBetween('date_of_issue', [$job->date_start, $job->date_end]);
        $common = ['id','date_of_issue','currency_type_id','series','number','state_type_id','total'];
        switch ($job->report) {
            case 'sale-notes':
                return $scoped('sale_notes')->select([...$common,'customer_id']);
            case 'purchases':
                return $scoped('purchases')->select([...$common,'supplier_id']);
            case 'general-items':
                return $db->table('document_items')->whereIn('document_id', $scoped('documents')->select('id'))
                    ->select('id','document_id','item_id','quantity','unit_price','total');
            case 'inventory':
                return $db->table('item_warehouse')->whereIn('warehouse_id', $locations)
                    ->select('id','warehouse_id','item_id','stock');
            case 'kardex':
                return $db->table('inventory_kardex')->whereIn('warehouse_id', $locations)
                    ->whereBetween('date_of_issue', [$job->date_start,$job->date_end])
                    ->select('id','date_of_issue','item_id','warehouse_id','quantity');
            case 'finance-movements':
                return $db->table('cash_transactions')->whereIn('cash_id', $db->table('cash')->select('id')->where('user_id',$job->user_id))
                    ->whereBetween('date', [$job->date_start,$job->date_end])
                    ->select('id','cash_id','date','currency_type_id','payment_method_type_id','payment');
            case 'global-payments':
                return $db->table('document_payments')->whereIn('document_id', $scoped('documents')->select('id'))
                    ->whereNull('reversed_at')->select('id','document_id','date_of_payment','currency_type_id','payment_method_type_id','payment','original_amount','exchange_rate');
            case 'massive-documents':
                return $scoped('documents')->select('id','filename');
            case 'documents':
                return $scoped('documents')->select([...$common,'document_type_id','control_number','customer_id']);
            case 'sales-consolidated':
                return Document::withoutEagerLoads()->where('establishment_id', $branch)
                    ->whereBetween('date_of_issue', [$job->date_start,$job->date_end]);
            default:
                throw new \InvalidArgumentException('Reporte desconocido.');
        }
    }

    public static function write(object $job, $stream): int
    {
        $query = self::query($job);
        if ($job->report === 'massive-documents') return self::archive($query,$stream);
        if ($job->report === 'sales-consolidated') {
            $totals = DocumentCurrencyTotals::empty();
            $documents = 0;
            foreach ($query->lazyById(250) as $document) {
                if (++$documents > 100000) throw new \LengthException('Reduzca el intervalo del reporte.');
                $totals = DocumentCurrencyTotals::add($totals, $document);
            }
            self::row($stream, ['currency_type_id', ...array_keys(reset($totals))]);
            foreach ($totals as $currency=>$fields) {
                self::row($stream, [$currency, ...array_map(fn ($value)=>Decimal::represent($value), array_values($fields))]);
            }
            return count($totals);
        }

        self::row($stream, $query->columns);
        $rows = 0;
        foreach ($query->lazyById(500) as $row) {
            if (++$rows > 100000) {
                throw new \LengthException('Reduzca el intervalo del reporte.');
            }
            self::row($stream, array_values((array)$row));
        }
        return $rows;
    }

    /** Copy only existing tenant PDFs. Never re-emit or render an issued document. */
    private static function archive($query, $stream): int
    {
        $files = new class {
            use \App\CoreFacturalo\Helpers\Storage\StorageDocument;
        };
        $path = stream_get_meta_data($stream)['uri'];
        $zip = new \ZipArchive();
        if ($zip->open($path,\ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('No se pudo abrir el archivo temporal.');
        }
        $count = $bytes = 0;
        $missing = [];
        try {
            foreach ($query->orderBy('id')->limit(101)->get() as $record) {
                if (++$count > 100) throw new \LengthException('Máximo 100 comprobantes por lote.');
                $name = $record->filename;
                if (!$name || strpbrk($name,"/\\\0") !== false || str_contains($name,'..')) {
                    $missing[] = $record->id;
                    continue;
                }
                $pdf = $files->getStorage($name,'pdf');
                if (!is_string($pdf) || !str_starts_with($pdf,'%PDF-')) {
                    $missing[] = $record->id;
                    continue;
                }
                $bytes += strlen($pdf);
                if ($bytes > 33554432) throw new \LengthException('Máximo 32 MiB por lote.');
                if (!$zip->addFromString('documento-'.$record->id.'.pdf',$pdf)) {
                    throw new \RuntimeException('Error al archivar el comprobante.');
                }
            }
            $zip->addFromString('indice.csv',"documentos,pdf_disponibles\r\n".$count.','.($count-count($missing))."\r\n");
            if ($missing) $zip->addFromString('pendientes.csv',"id\r\n".implode("\r\n",$missing)."\r\n");
        } finally {
            if (!$zip->close()) throw new \RuntimeException('Error al cerrar el archivo.');
        }
        // ZipArchive replaces the inode. The caller still owns the original tmpfile descriptor.
        $size = filesize($path);
        if (stream_copy_to_stream(fopen($path,'rb'),$stream) !== $size) {
            throw new \RuntimeException('Archivo incompleto.');
        }
        return $count;
    }

    private static function row($stream, array $row): void
    {
        foreach ($row as &$cell) {
            if (is_string($cell) && preg_match('/^[\s\x00-\x1f]*[=+@-]/', $cell) && !preg_match('/^-?\d+(?:\.\d+)?$/D',$cell)) {
                $cell = "'".$cell;
            }
        }
        if (fputcsv($stream, $row, ',', '"', '', "\r\n") === false) {
            throw new \RuntimeException('No se pudo escribir el reporte.');
        }
    }
}
