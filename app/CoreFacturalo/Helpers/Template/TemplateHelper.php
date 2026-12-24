<?php

    namespace App\CoreFacturalo\Helpers\Template;

use App\Models\Tenant\Company;
use App\Models\Tenant\Configuration;
    use App\Models\Tenant\SaleNote;
    use App\Models\Tenant\Dispatch;
    use App\Models\Tenant\Document;
    use App\Models\Tenant\DocumentFee;
    use App\Models\Tenant\DocumentPayment;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\PaymentCondition;
use App\Models\Tenant\SaleNotePayment;
use App\Models\Tenant\Zone;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;


    class TemplateHelper
    {


        public static function invoiceIssueDateTime($document): string
        {
            $date = $document->date_of_issue->format('d-m-Y');
            $time = self::invoiceIssueTime($document->time_of_issue);

            return $time === '' ? $date : $date.' / '.$time;
        }

        public static function invoiceIssueTime($time): string
        {
            if ($time instanceof \DateTimeInterface) return $time->format('h:i A');

            $value = trim((string) $time);
            if (!preg_match('/^(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?$/', $value)) return $value;

            return (new \DateTimeImmutable('2000-01-01 '.$value, new \DateTimeZone('UTC')))->format('h:i A');
        }

        /**
         * Devuelve la condicion de pago para un Document.
         * Las condiciones son Credito o Contado.
         *
         * @param Document|SaleNote $document
         *
         * @return string|null
         * @example
         *          <?php
         *          $condition =
         *          \App\CoreFacturalo\Helpers\Template\TemplateHelper::getDocumentPaymentCondition($document);
         *          ?>
         *          {{ $condition  }}
         *
         */
        public static function getDocumentPaymentCondition( $document)
        {
            // Condicion de pago  Crédito / Contado
            if ($document) {
                if ($document->payment_condition) {
                    return $document->payment_condition->name;
                }
                if(get_class($document)==SaleNote::class){
                    // Las notas de venta no tiene condición de pago.
                    if($document->payment_method_type) {
                        return $document->payment_method_type->description;
                    }
                    $payments = $document->payments;
                    if($document->payment_method_type_id && $payments->count() == 0) {
                        return $document->payment_method_type->description;
                    }

                }
            }
            return '-';
            /** @var   PaymentCondition $paymentCondition */
            $paymentCondition = ($document->payment_condition_id === '01') ?
                PaymentCondition::where('id', '10')->first() :
                PaymentCondition::where('id', '09')->first();

            return $paymentCondition->name;
        }


        /**
         * Devuelve un array con los detalles de pago.
         *
         * @param Document|SaleNote $document
         *
         * @return array
         */
        // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
        public static function getDetailedPayment($document, $dateFormat = 'Y-m-d')
        {
            $data = [];
            foreach ($document->payments as $row) {
                if ($row->reversed_at ?? false) continue;
                $method = \App\Services\Payments\ReceiptPresentation::method($row);
                $receivedCurrency = $row->currency_type_id ?: $document->currency_type_id;
                $applied = \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::read($row, 'payment'));
                $derived = (bool) ($row->receipt_parent_id ?? false);
                $reused = !empty($row->payment_method_snapshot['receipt_origin']);
                $kind = $derived ? 'Aplicación IGTF' : ($reused ? 'Cobro previo' : 'Cobro');
                $display = ($derived || $reused ? $kind.' — ' : '').$method;
                $tender = \App\Services\Payments\ReceiptPresentation::tender($row);
                if ($derived) {
                    $display .= ' — Aplicado '.$document->currency_type_id.' '.$applied;
                } elseif ($row->original_amount !== null) {
                    $hasKnownGross = $tender['tendered_original_amount'] !== null;
                    $label = !$hasKnownGross && \App\Support\Exact\Decimal::read($row, 'change')->isPositive() ? 'Neto recibido' : 'Recibido';
                    $received = $tender['tendered_original_amount'] ?? \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::read($row, 'original_amount'));
                    $tax = \App\Services\Fiscal\SaleNoteIgtf::tax($row);
                    if ($tax->isPositive()) {
                        $received = \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::readRequired($row, 'total_tendered'));
                    }
                    $display .= ' — '.$label.' '.$receivedCurrency.' '.$received;
                    if ($tax->isPositive()) $display .= ' — IGTF '.$receivedCurrency.' '.\App\Support\Exact\Decimal::represent($tax);
                    $display .= ' — Aplicado '.$document->currency_type_id.' '.$applied;
                    if ($receivedCurrency !== $document->currency_type_id && $row->exchange_rate) $display .= ' — Tasa '.$row->exchange_rate;
                    if ($tender['received_change'] !== null && \App\Support\Exact\Decimal::of($tender['received_change'])->isPositive()) {
                        $display .= ' — Vuelto '.$receivedCurrency.' '.$tender['received_change'];
                    }
                }
                $data['PAGOS'][] = [
                    'description' => $method,
                    'display' => $display,
                    'kind' => $kind,
                    'reference' => $row->reference ? $row->reference . ' - ' : '',
                    'symbol' => $document->currency_type->symbol,
                    'amount' => $applied,
                    'currency_type_id' => $receivedCurrency,
                    'original_amount' => $row->original_amount,
                    'tendered_original_amount' => $tender['tendered_original_amount'],
                    'received_change' => $tender['received_change'],
                    'exchange_rate' => $row->exchange_rate,
                    'document_currency_type_id' => $document->currency_type_id,
                ];
            }
            if (in_array((string)$document->payment_condition_id, ['02', '03'], true)) {
                foreach ($document->fee as $key => $quote) {
                    $description='Cuota #'.($key + 1);
                    $amount=\App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::read($quote, 'amount'));
                    $currency=$quote->currency_type_id ?: $document->currency_type_id;
                    $date=$quote->date ? $quote->date->format($dateFormat) : null;
                    $display=$description.' — '.$currency.' '.$amount;
                    if ($date) $display.=' — Vence '.$date;
                    $data['CUOTA'][] = ['description'=>$description, 'display'=>$display, 'reference'=>'',
                        'amount'=>$amount, 'symbol'=>$quote->currency_type?->symbol ?? ''];
                }
            }
            return $data;
        }
        // ######## FIN CLASIFICACION DE COBROS Y CAJA ########

        /**
         * Devuelve las guias de un documento, Primero las guias que esten escritas y luego las guias relacionadas
         *
         * @param Document $document
         *
         * @return array
         * @example
         *         <?php
         * @php
         *     $guias = \App\CoreFacturalo\Helpers\Template\TemplateHelper::getGuides($document);
         * @endphp
         * @if(!empty($guias))
         *     <td class="font-sm" width="100px">
         *     <strong>Orden de entrega</strong>
         *     </td>
         *     <td class="font-sm" width="8px">:</td>
         *     <td class="font-sm" colspan="4">
         * @foreach ($guias as $guides)
         * @foreach($guides as $index => $item)
         *     {{ $item }}<br>
         * @endforeach
         * @endforeach
         *     </td>
         * @endif
         *     ?>
         */
        public static function getGuides(Document $document)
        {
            $data = [];

            if ($document->guides != null) {
                foreach ($document->guides as $guide) {
                    $type = '';
                    if (isset($guide->document_type_description)) {
                        $type = $guide->document_type_description;
                    } else {
                        if ($guide->document_type_id) {
                            $type = $guide->document_type_id;
                        }
                    }
                    if ( !isset($data[$type])) $data[$type] = [];
                    $data[$type][] = $guide->document_type_description . ": " . $guide->number;
                }
            }

            $type = 'model';
            if ($document->dispatch) {
                /** @var Dispatch $dispatch */
                $dispatch = $document->dispatch;
                if ( !isset($data[$type])) $data[$type] = [];
                $data[$type][] = $dispatch->series . "-" . $dispatch->number;


            }
            return $data;
        }

        /**
         * Devuelve un string html para salto de linea
         *
         * @return string
         */
        public static function breakLine(): string
        {

            return '<div style="page-break-after: always;"></div>';
        }

        public static function setNumber($number, $decimal = 2, $mil = ',', $dec = '.')
        {
            return number_format($number, $decimal, $mil, $dec);
        }

        /**
         * Devuelve la marca desde lo sitems del documento.
         *
         * @param $row
         *
         * @return mixed|string
         */
        public static function  getBrandFormItem($row){
            $brand = '';
            if(!empty($row->item) && !empty($row->item->brand) ){
                if(is_string($row->item->brand)){
                    $brand = $row->item->brand;
                }elseif($row->item->brand->name){
                    $brand = $row->item->brand->name;
                }

            }
            return $brand;
        }

        /**
         * @param int $zone_id
         *
         * @return string|null
         */
        public static function getZoneById($zone_id =0){
            $zone = Zone::find($zone_id);
            if(!empty($zone)){

                return  $zone->getName();
            }
            return '';
        }

        /**
         * Devuelve un string con solo etiquetas <br>
         * @param string $str
         *
         * @return array|string|string[]
         */
        public static function SetHtmlTag($str = ''){
            $str = str_replace("\n","<br>",$str);
            $str = preg_replace('~\$\$[0-9]+~', '', $str);
            $placeholders = [];
            $i = 0;
            $str = preg_replace_callback('~(<br[^>]*>)~', function ($matches) use (&$placeholders, &$i) {
                $key = '$$'.$i++;
                $placeholders[$key] = $matches[0];
                return $key;
            }, $str);
            $str = htmlentities($str);
            foreach ($placeholders as $key => $placeholder) {
                $str = str_replace($key, $placeholder, $str);
            }
            return $str;
        }

        public static function stripLeadingItemCode(?string $description, $code): string
        {
            $description = (string) $description;
            $code = trim((string) $code);

            if ($code === '' || $description === '') {
                return $description;
            }

            $pattern = '/^\s*' . preg_quote($code, '/') . '\s*(?:[-–—:|.]\s*)?/u';
            $stripped = preg_replace($pattern, '', $description, 1);

            return trim((string) $stripped) === '' ? $description : ltrim((string) $stripped);
        }

        /**
         * Normaliza el nombre personalizado del producto para tickets térmicos.
         * mPDF suele colapsar párrafos/listas HTML en una sola línea en columnas estrechas.
         */
        public static function formatNameProductPdfForTicket(?string $html): string
        {
            if ($html === null || trim($html) === '') {
                return '';
            }

            $text = $html;
            $text = preg_replace('/<\/p>\s*<p[^>]*>/i', '<br/>', $text);
            $text = preg_replace('/<\/div>\s*<div[^>]*>/i', '<br/>', $text);
            $text = preg_replace('/<li[^>]*>/i', '', $text);
            $text = preg_replace('/<\/li>/i', '<br/>', $text);
            $text = preg_replace('/<\/?(?:ul|ol|p|div)[^>]*>/i', '', $text);
            $text = str_replace(["\r\n", "\r", "\n"], '<br/>', $text);
            $text = preg_replace('/(<br\s*\/?>\s*)+/i', '<br/>', $text);

            // Ojo: trim() con lista de caracteres borraría letras sueltas (b, r) del
            // nombre del producto. Los <br/> sobrantes se quitan con una expresión.
            $text = trim($text);
            $text = preg_replace('/^(?:<br\s*\/?>)+|(?:<br\s*\/?>)+$/i', '', $text);

            return self::expandGluedProductListLines(trim($text));
        }

        /**
         * Separa ítems en una sola línea: "1 - A-1 - B" → líneas independientes.
         */
        private static function expandGluedProductListLines(string $text): string
        {
            $normalized = preg_replace('/<br\s*\/?>/i', "\n", $text);
            $plain = html_entity_decode(strip_tags($normalized), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $lines = [];

            foreach (preg_split('/\r\n|\r|\n/', $plain) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                if (preg_match_all('/\d+\s*-\s*/', $line) > 1 && preg_match('/-\d+\s*-\s*/', $line)) {
                    foreach (preg_split('/-(?=\d+\s*-\s*)/', $line) as $part) {
                        $part = trim($part);
                        if ($part !== '') {
                            $lines[] = $part;
                        }
                    }
                } else {
                    $lines[] = $line;
                }
            }

            if (empty($lines)) {
                return '';
            }

            return implode('<br/>', array_map(
                fn ($line) => htmlspecialchars($line, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                $lines
            ));
        }

        /**
         * Porcentaje de IGV para etiqueta en totales del PDF.
         */
        public static function getDocumentIgvPercentage($document): int
        {
            $percentages = collect($document->items ?? [])
                ->pluck('percentage_igv')
                ->map(function ($percentage) {
                    $p = (float) $percentage;
                    // Algunos registros guardan 0.18 en lugar de 18
                    if ($p > 0 && $p <= 1) {
                        $p *= 100;
                    }

                    return (int) round($p);
                })
                ->filter(fn ($percentage) => $percentage > 0)
                ->unique()
                ->values();

            if ($percentages->count() === 1) {
                return $percentages->first();
            }

            // ########## INICIO CAMBIO AFECTACIÓN IVA
            return (int) \App\Support\Venezuela\Localization::taxPercentage();
            // ######### FIN CAMBIO AFECTACIÓN IVA
        }

        /**
         * @return bool
         */
        public static function canShowNewLineOnObservation(){
            $config = Configuration::first();
            if(empty($config)) $config = new Configuration();
            return (bool)$config->print_new_line_to_observation;


        }

        
        /**
         * 
         * Obtener configuracion de decimales para el precio unitario en pdf
         *
         * @return Configuration
         */
        public static function getConfigurationDecimalQuantity()
        {
            return Configuration::getDataDecimalQuantity();
        }

        public static function getConfigurationInPdf()
        {
            return Configuration::getConfigurationInPdf();
        }

        public static function getConfigurationShowGuaranteeFund()
        {
            return Configuration::getConfigurationShowGuaranteeFund();
        }

        public static function getFiscalEnvironment()
        {
            return Company::getFiscalEnvironment();
        }

        public static function getInformationCompany()
        {
            // Oficina general (default) y Empresa
            $company = Company::getInformationCompany();
            $establishment = Establishment::find(1);
            return [
                'company' => $company,
                'establishment' => $establishment
            ];
        }
        
        public static function sellerPresence($document)
        {
            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            return false;
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
        }

        public static function sameAsSender($document)
        {
            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            return $document['transfer_reason_type_id'] === '04';
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
        }

        public static function sellerSupplierPresence($document)
        {
            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            return false;
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
        }
        
        /**
         * Verifica si el archivo existe dentro de storage/app/public/uploads y ademas
         * es accesible desde public/storage (el enlace que generan las plantillas pdf
         * con public_path). Si falta el enlace simbolico devuelve false, para que la
         * plantilla omita la imagen en lugar de fallar al leerla.
         *
         * La ruta se recibe relativa a uploads, con o sin el prefijo publico:
         * 'logos/logo.jpg', 'uploads/logos/logo.jpg' o 'storage/uploads/logos/logo.jpg'.
         *
         * @param string|null $path
         *
         * @return bool
         * @example
         *          @if(\App\CoreFacturalo\Helpers\Template\TemplateHelper::existsFileInUploads($logo))
         */
        public static function existsFileInUploads($path): bool
        {
            if (empty($path)) return false;

            $path = ltrim(str_replace('\\', '/', trim($path)), '/');
            $path = ltrim(preg_replace('~^(public/)?storage/~', '', $path), '/');

            if ($path === '') return false;

            if ( !Str::startsWith($path, 'uploads/')) $path = 'uploads/'.$path;

            return app(\App\Services\Storage\TenantStorage::class)->disk()->exists($path);
        }

        /** Logo de sucursal primero; omitir archivos ausentes, ilegibles o inválidos. */
        public static function ticketLogoDataUri($company, $establishment): ?string
        {
            $companyLogo = $company->logo ?? null;
            foreach ([$establishment->logo ?? null, $companyLogo ? 'storage/uploads/logos/'.$companyLogo : null] as $path) {
                if ($uri = self::printLogoDataUri($path)) return $uri;
            }
            return null;
        }

        /** Obtiene una imagen de logo opcional sin leer rutas inválidas. */
        public static function printLogoDataUri(?string $path): ?string
        {
            // Sin logo, algunas plantillas solo envían el directorio de imágenes.
            if (!$path || str_ends_with($path, '/')) return null;
            try {
                if (!self::existsFileInUploads($path)) return null;
            } catch (\League\Flysystem\PathTraversalDetected | \InvalidArgumentException $exception) {
                return null;
            }
            $absolute = tenant_public_path($path);
            if (!is_readable($absolute)) return null;
            $content = @file_get_contents($absolute);
            if ($content === false || trim($content) === '') return null;
            $image = @getimagesizefromstring($content);
            $mime = $image['mime'] ?? null;
            if ($mime) {
                // Header dimensions alone can accept truncated images that crash mPDF.
                $decoded = @imagecreatefromstring($content);
                if ($decoded === false) return null;
                imagedestroy($decoded);
            }
            if (!$mime && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg') {
                $xml = new \DOMDocument();
                $previous = libxml_use_internal_errors(true);
                try {
                    $valid = $xml->loadXML($content, LIBXML_NONET) && !$xml->doctype
                        && $xml->documentElement && $xml->documentElement->localName === 'svg'
                        && in_array($xml->documentElement->namespaceURI, [null, '', 'http://www.w3.org/2000/svg'], true);
                } finally {
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                }
                // mPDF can fetch SVG image references; keep only local fragments
                // and embedded raster data, never paths or network addresses.
                if ($valid) {
                    foreach ($xml->getElementsByTagName('*') as $element) {
                        foreach ($element->attributes as $attribute) {
                            $value = trim($attribute->value);
                            if (strtolower($attribute->localName) === 'href'
                                && !str_starts_with($value, '#')
                                && !preg_match('~^data:image/(?:png|jpeg|gif|webp);base64,[a-z0-9+/=\s]+$~i', $value)) {
                                $valid = false;
                            }
                            if (preg_match_all('~url\(\s*([\"\']?)(.*?)\1\s*\)~i', $value, $references)) {
                                foreach ($references[2] as $reference) if (!str_starts_with(trim($reference), '#')) $valid = false;
                            }
                        }
                        if (strtolower($element->localName) === 'style') {
                            $style = $element->textContent;
                            if (stripos($style, '@import') !== false) $valid = false;
                            if (preg_match_all('~url\(\s*([\"\']?)(.*?)\1\s*\)~i', $style, $references)) {
                                foreach ($references[2] as $reference) if (!str_starts_with(trim($reference), '#')) $valid = false;
                            }
                        }
                        if (!$valid) break;
                    }
                }
                if ($valid) $mime = 'image/svg+xml';
            }
            if (!$mime) return null;
            return 'data:'.$mime.';base64,'.base64_encode($content);

        }

        /**
         * Columnas reales (celdas <td>) que puede tener la tabla de items de un ticket.
         * El orden es el mismo en el que se dibujan en todas las plantillas de ticket.
         */
        const PERSONALIZABLE_TICKET_TABLE_COLUMNS = [
            'codigo',
            'cantidad',
            'unidad',
            'descripcion',
            'precio_unitario',
            'descuento',
            'total',
        ];

        /**
         * Columnas visibles del ticket Plantilla_personalizable (config por sucursal).
         * La fuente principal es Plantilla_personalizable_ticket (Configuración > Plantilla
         * Ticket PDF); si esa sucursal no la tiene definida se usa la de Plantilla_personalizable
         * (Configuración > Plantilla PDF) y, en último caso, los valores por defecto.
         *
         * El resultado está pensado para usarse con extract() dentro de la plantilla:
         * expone $showColumns, un $show_{columna} por cada llave y los colspan ya calculados.
         *
         * @param  int|string $establishmentId
         * @param  array|null $tableColumns   Columnas reales que dibuja la plantilla, en caso de
         *                                    que no las dibuje todas (p. ej. los tickets que no
         *                                    tienen columna de descuento). Sirve para calcular
         *                                    bien los colspan.
         * @param  array      $nativeDefaults Valores por defecto propios de la plantilla, para
         *                                    conservar su aspecto original cuando la sucursal
         *                                    todavía no configuró columnas.
         * @return array{showColumns: array, colspan_total: int, colspan_label: int}
         */
        public static function getPersonalizableTicketShowColumns($establishmentId, ?array $tableColumns = null, array $nativeDefaults = []): array
        {
            $defaults = array_merge([
                'codigo' => true,
                'descripcion' => true,
                'cantidad' => true,
                'unidad' => true,
                'serie' => false,
                'modelo' => false,
                'marca' => false,
                'lote' => false,
                'fecha_vencimiento' => false,
                'precio_unitario' => true,
                'descuento' => true,
                'total' => true,
                'tipo_persona' => false,
                'peso_total' => false,
                'nro_producto' => true,
            ], $nativeDefaults);

            $ticketConfig = \App\Models\Tenant\TemplateColumnsConfig::where('establishment_id', $establishmentId)
                ->where('template_name', 'Plantilla_personalizable_ticket')
                ->first();

            $pdfConfig = \App\Models\Tenant\TemplateColumnsConfig::where('establishment_id', $establishmentId)
                ->where('template_name', 'Plantilla_personalizable')
                ->first();

            $ticketColumns = $ticketConfig ? ($ticketConfig->columns_config ?? []) : [];
            $pdfColumns = $pdfConfig ? ($pdfConfig->columns_config ?? []) : [];

            if (!empty($ticketColumns)) {
                $showColumns = array_merge($defaults, $ticketColumns);
            } elseif (!empty($pdfColumns)) {
                $showColumns = array_merge($defaults, $pdfColumns);
            } else {
                $showColumns = $defaults;
            }

            $showColumns = array_map(function ($value) {
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }, $showColumns);

            $tableColumns = array_values(array_intersect(
                self::PERSONALIZABLE_TICKET_TABLE_COLUMNS,
                $tableColumns ?: self::PERSONALIZABLE_TICKET_TABLE_COLUMNS
            ));

            $visible = array_filter($tableColumns, function ($column) use ($showColumns) {
                return !empty($showColumns[$column]);
            });

            if (count($visible) === 0) {
                $showColumns['descripcion'] = true;
                $visible = ['descripcion'];
            }

            $colspan_total = count($visible);

            $data = [
                'showColumns' => $showColumns,
                'colspan_total' => $colspan_total,
                'colspan_label' => max(1, $colspan_total - 1),
            ];

            foreach ($showColumns as $column => $value) {
                $data['show_'.$column] = $value;
            }

            return $data;
        }
    }
