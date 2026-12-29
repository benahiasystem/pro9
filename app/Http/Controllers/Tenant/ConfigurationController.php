<?php

namespace App\Http\Controllers\Tenant;

use App\Helpers\CacheHelper;
use App\Http\Requests\Tenant\ConfigurationRequest;
use App\Http\Resources\Tenant\ConfigurationResource;
use App\Models\Tenant\Configuration;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Models\Tenant\Catalogs\{
    AffectationIgvType,
    ChargeDiscountType
};
use Mpdf\HTMLParserMode;
use App\Support\Pdf\Mpdf;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use App\CoreFacturalo\Template;
use App\Models\Tenant\Company;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\FormatTemplate;
use App\Models\Tenant\Skin;
use Modules\Finance\Helpers\UploadFileHelper;
use App\Models\Tenant\ConfigurationEcommerce;
use App\Models\Tenant\TemplateColumnsConfig;
use Modules\Restaurant\Models\Printer;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;


class ConfigurationController extends Controller
{
    public function create()
    {
        return redirect()->route('tenant.advanced.index');
    }

    public function generateDispatch(Request $request)
    {
        if (\App\Http\Middleware\SabPwaWeb::requested($request)) {
            return $request->input('base_pdf_template');
        }
        return $this->renderDispatchTemplate($request->base_pdf_template);
    }

    private function renderDispatchTemplate($baseTemplate, bool $preview = false)
    {
        $template = new Template();
        $pdf = new Mpdf();
        $pdf_margin_top = 15;
        $pdf_margin_bottom = 15;
        // $pdf_margin_top = 15;
        $pdf_margin_right = 15;
        // $pdf_margin_bottom = 15;
        $pdf_margin_left = 15;

        $pdf_font_regular = config('tenant.pdf_name_regular');
        $pdf_font_bold = config('tenant.pdf_name_bold');

        if ($pdf_font_regular != false) {
            $defaultConfig = (new ConfigVariables())->getDefaults();
            $fontDirs = $defaultConfig['fontDir'];

            $defaultFontConfig = (new FontVariables())->getDefaults();
            $fontData = $defaultFontConfig['fontdata'];

            $pdf = new Mpdf([
                'fontDir' => array_merge($fontDirs, [
                    app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' .
                                             DIRECTORY_SEPARATOR . 'pdf' .
                                             DIRECTORY_SEPARATOR . $base_pdf_template .
                                             DIRECTORY_SEPARATOR . 'font')
                ]),
                'fontdata' => $fontData + [
                    'custom_bold' => [
                        'R' => $pdf_font_bold . '.ttf',
                    ],
                    'custom_regular' => [
                        'R' => $pdf_font_regular . '.ttf',
                    ],
                ],
                'margin_top'    => $pdf_margin_top,
                'margin_right'  => $pdf_margin_right,
                'margin_bottom' => $pdf_margin_bottom,
                'margin_left'   => $pdf_margin_left,
            ]);
        } else {
            $pdf = new Mpdf([
                'margin_top'    => $pdf_margin_top,
                'margin_right'  => $pdf_margin_right,
                'margin_bottom' => $pdf_margin_bottom,
                'margin_left'   => $pdf_margin_left
            ]);
        }
        $path_css = app_path('CoreFacturalo' . DIRECTORY_SEPARATOR . 'Templates' .
                                             DIRECTORY_SEPARATOR . 'preprinted_pdf' .
                                             DIRECTORY_SEPARATOR . $baseTemplate .
                                             DIRECTORY_SEPARATOR . 'style.css');

        $stylesheet = file_get_contents($path_css);

        // $actions = array_key_exists('actions', $request->inputs)?$request->inputs['actions']:[];
        $actions = [];
        $html = $template->preprintedpdf($baseTemplate, 'dispatch', Company::active(), 'a4');
        $pdf->WriteHTML($stylesheet, HTMLParserMode::HEADER_CSS);
        $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        if ($preview) {
            return response($pdf->output('', 'S'), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="Orden-de-entrega-ejemplo.pdf"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        Storage::put('preprintedpdf' . DIRECTORY_SEPARATOR . $baseTemplate . '.pdf', $pdf->output('', 'S'));

        return $baseTemplate;
    }

    public function show($template)
    {
        if (\App\Http\Middleware\SabPwaWeb::requested(request())) {
            return $this->renderDispatchTemplate($template, true);
        }
        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="file.pdf"'
        ];

        return response()->file(storage_path('app' . DIRECTORY_SEPARATOR . 'preprintedpdf' . DIRECTORY_SEPARATOR . $template . '.pdf'), $headers);
    }

    // public function dispatch(Request $request) {
    //     dd($request);
    //     return 'prueba';

    //     $fact = DB::connection('tenant')->transaction(function () use($request) {
    //         $facturalo = new Facturalo();
    //         $facturalo->save($request->all());
    //         $facturalo->createXmlUnsigned();
    //         $facturalo->signXmlUnsigned();
    //         $facturalo->createPdf();
    //         $facturalo->senderXmlSignedBill();

    //         return $facturalo;
    //     });

    //     $document = $fact->getDocument();
    //     $response = $fact->getResponse();

    //     return [
    //         'success' => true,
    //         'message' => "Se creo la orden de entrega {$document->series}-{$document->number}",
    //         'data' => [
    //             'id' => $document->id,
    //         ],
    //     ];
    // }

    public function addSeeder()
    {
        // Ambos formularios consultan los formatos al abrir. Los catálogos locales
        // se instalan durante la preparación, sin permisos DDL en la sesión web.
        if (config('tenancy.db.preallocated') || \App\Http\Middleware\SabPwaWeb::requested(request())) {
            return [
                'success' => true,
                'message' => 'Formatos configurados disponibles: '.FormatTemplate::count(),
            ];
        }

        $reiniciar = DB::connection('tenant')
                        ->table('format_templates')
                        ->truncate();
        $archivos = Storage::disk('core')->allDirectories('Templates/pdf');
        $collection = [];
        $valor = [];
        foreach ($archivos as $valor) {
            $line = explode('/', $valor);
            if (count($line) <= 3) {
                array_push($collection, $line);
            }
        }

        foreach ($collection as $insertar) {
            $urls = [
                'guide' => \File::exists(public_path('templates/pdf/'.$insertar[2].'/image_guide.png')) ? 'templates/pdf/'.$insertar[2].'/image_guide.png' : '',
                'invoice' => \File::exists(public_path('templates/pdf/'.$insertar[2].'/image.png')) ? 'templates/pdf/'.$insertar[2].'/image.png' : 'templates/pdf/default/image.png',
                'ticket' => \File::exists(public_path('templates/pdf/'.$insertar[2].'/ticket.png')) ? 'templates/pdf/'.$insertar[2].'/ticket.png' : '',
            ];

            $insertar = DB::connection('tenant')
            ->table('format_templates')
            ->insert([
                [
                    'formats' => $insertar[2],
                    'urls' => json_encode($urls),
                    'is_custom_ticket' => \File::exists(public_path('templates/pdf/'.$insertar[2].'/ticket.png')) ? 1 : 0 ]
            ]);
        }

        // revisión custom //obsoleto
        // $exists = Storage::disk('core')->exists('Templates/pdf/custom/style.css');
        // if (!$exists) {
        //     Storage::disk('core')->copy('Templates/pdf/default/style.css', 'Templates/pdf/custom/style.css');
        //     Storage::disk('core')->copy('Templates/pdf/default/invoice_a4.blade.php', 'Templates/pdf/custom/invoice_a4.blade.php');
        //     Storage::disk('core')->copy('Templates/pdf/default/partials/footer.blade.php', 'Templates/pdf/custom/partials/footer.blade.php');
        // }

        return [
            'success' => true,
            'message' => 'Configuración actualizada'
        ];
    }

    public function refreshTickets()
    {
        $lists = FormatTemplate::where('is_custom_ticket', true)->get();

        return [
            'success' => true,
            'message' => 'Configuración actualizada'
        ];
    }

    /** Discover the same installed previews without rebuilding the tenant's catalog on GET. */
    private function installedPreviews(bool $ticket): array
    {
        $formats = [];
        foreach (\File::directories(app_path('CoreFacturalo/Templates/pdf')) as $directory) {
            $name = basename($directory);
            if (!Establishment::availablePdfTemplate($name)
                || (!$ticket && in_array($name, $this->getTicketOnlyPdfTemplates(), true))) {
                continue;
            }
            $urls = [];
            foreach (['invoice' => 'image', 'ticket' => 'ticket', 'guide' => 'image_guide'] as $key => $file) {
                $path = "templates/pdf/{$name}/{$file}.png";
                $urls[$key] = is_file(public_path($path)) ? $path : '';
            }
            if (!$urls[$ticket ? 'ticket' : 'invoice']) {
                continue;
            }
            $preview = new FormatTemplate();
            $preview->id = count($formats) + 1;
            $preview->formats = $name;
            $preview->urls = json_encode($urls, JSON_THROW_ON_ERROR);
            $formats[] = $preview->getCollectionData();
        }
        return compact('formats');
    }

    public function getTicketFormats()
    {
        if (\App\Http\Middleware\SabPwaWeb::requested(request())) {
            return $this->installedPreviews(true);
        }
        $query = FormatTemplate::where('is_custom_ticket', true);

        $formats = $query->get()->transform(function($row) {
                return $row->getCollectionData();
        });

        return compact('formats');
    }

    public function addPreprintedSeeder()
    {
        $reiniciar = DB::connection('tenant')
                        ->table('preprinted_format_templates')
                        ->truncate();
        $archivos = Storage::disk('core')->allDirectories('Templates/preprinted_pdf');
        $colection = [];
        $valor = [];
        foreach ($archivos as $valor) {
            $lina = explode('/', $valor);
            if (count($lina) <= 3) {
                array_push($colection, $lina);
            }
        }

        foreach ($colection as $insertar) {
            $insertar = DB::connection('tenant')
            ->table('preprinted_format_templates')
            ->insert(['formats' => $insertar[2]]);
        }

        // revisión custom
        $exists = Storage::disk('core')->exists('Templates/preprinted_pdf/custom/style.css');
        if (!$exists) {
            Storage::disk('core')->copy('Templates/preprinted_pdf/default/style.css', 'Templates/preprinted_pdf/custom/style.css');
            Storage::disk('core')->copy('Templates/preprinted_pdf/default/invoice_a4.blade.php', 'Templates/preprinted_pdf/custom/invoice_a4.blade.php');
            Storage::disk('core')->copy('Templates/preprinted_pdf/default/partials/footer.blade.php', 'Templates/preprinted_pdf/custom/partials/footer.blade.php');
        }

        return [
            'success' => true,
            'message' => 'Configuración actualizada'
        ];
    }

    public function changeFormat(Request $request)
    {
        if (!Establishment::availablePdfTemplate($request->formats)) {
            return ['success' => false, 'message' => 'La plantilla seleccionada no está disponible.'];
        }

        if (in_array($request->formats, $this->getTicketOnlyPdfTemplates(), true)) {
            return [
                'success' => false,
                'message' => "La plantilla {$request->formats} solo está disponible para ticket"
            ];
        }

        $establishment = Establishment::find($request->establishment);
        $establishment->template_pdf = $request->formats;
        $establishment->save();

        // $config_format = config(['tenant.pdf_template' => $format->formats]);
        // $fp = fopen(base_path() .'/config/tenant.php' , 'w');
        // fwrite($fp, '<?php return ' . var_export(config('tenant'), true) . ';');
        // fclose($fp);
        return [
            'success' => true,
            'message' => 'Configuración actualizada'
        ];
    }

    public function changeTicketFormat(Request $request)
    {
        if (!Establishment::availablePdfTemplate($request->formats)) {
            return ['success' => false, 'message' => 'La plantilla seleccionada no está disponible.'];
        }

        $establishment = Establishment::find($request->establishment);
        $establishment->template_ticket_pdf = $request->formats;
        $establishment->save();

        return [
            'success' => true,
            'message' => 'Configuración actualizada'
        ];
    }

    /**
     * Guardar configuración de columnas para plantilla personalizable
     */
    public function saveColumnsConfig(Request $request)
    {
        $request->validate([
            'establishment' => 'required|integer',
            'columns' => 'required|array',
        ]);

        // Verificar que el establecimiento existe en la base de datos del tenant
        $establishment = Establishment::find($request->establishment);

        if (!$establishment) {
            return response()->json([
                'success' => false,
                'message' => 'Establecimiento no encontrado'
            ], 404);
        }

        $formatType = $request->get('format_type', 'pdf');
        $templateName = $formatType === 'ticket' ? 'Plantilla_personalizable_ticket' : 'Plantilla_personalizable';

        $config = TemplateColumnsConfig::updateOrCreate(
            [
                'establishment_id' => $request->establishment,
                'template_name' => $templateName,
            ],
            [
                'columns_config' => $request->columns,
            ]
        );

        if ($formatType !== 'ticket') {
            TemplateColumnsConfig::firstOrCreate(
                [
                    'establishment_id' => $request->establishment,
                    'template_name' => 'Plantilla_personalizable_ticket',
                ],
                [
                    'columns_config' => $request->columns,
                ]
            );
        }

        return [
            'success' => true,
            'message' => 'Configuración de columnas guardada exitosamente',
            'data' => $config
        ];
    }

    /**
     * Obtener configuración de columnas para plantilla personalizable
     */
    public function getColumnsConfig(Request $request)
    {
        $establishmentId = $request->get('establishment_id');

        if (!$establishmentId) {
            return [
                'success' => false,
                'message' => 'ID de establecimiento requerido'
            ];
        }

        $formatType = $request->get('format_type', 'pdf');
        $templateName = $formatType === 'ticket' ? 'Plantilla_personalizable_ticket' : 'Plantilla_personalizable';

        $config = TemplateColumnsConfig::getOrCreateConfig($establishmentId, $templateName);

        return [
            'success' => true,
            'data' => $config->columns_config
        ];
    }

    public function getFormats()
    {
        if (\App\Http\Middleware\SabPwaWeb::requested(request())) {
            return $this->installedPreviews(false);
        }
        $formats = FormatTemplate::whereNotIn('formats', $this->getTicketOnlyPdfTemplates())
                        ->get()
                        ->transform(function($row) {
                            return $row->getCollectionData();
                        });

        return compact('formats');
    }

    private function getTicketOnlyPdfTemplates()
    {
        return (array) config('tenant.ticket_only_pdf_templates', []);
    }

    public function getPreprintedFormats()
    {
        if (\App\Http\Middleware\SabPwaWeb::requested(request())) {
            return collect(\File::directories(app_path('CoreFacturalo/Templates/preprinted_pdf')))
                ->map(fn ($directory) => basename($directory))
                ->filter(fn ($name) => preg_match('/^[a-zA-Z0-9_-]+$/D', $name)
                    && is_file(app_path("CoreFacturalo/Templates/preprinted_pdf/{$name}/dispatch_a4.blade.php"))
                    && is_file(app_path("CoreFacturalo/Templates/preprinted_pdf/{$name}/style.css"))
                    && is_file(public_path("templates/preprinted_pdf/{$name}/image.png")))
                ->map(fn ($name) => ['formats' => $name])->values();
        }
        $formats = DB::connection('tenant')->table('preprinted_format_templates')->get();

        return $formats;
    }

    public function pdfTemplates()
    {
        $establishments = Establishment::select(['id','description','template_pdf'])
            ->when(\App\Http\Middleware\SabPwaWeb::requested(request()), fn ($query) =>
                $query->whereKey(auth()->user()->establishment_id))->get();
        $establishment_id = auth()->user()->establishment_id;
        return view('tenant.advanced.pdf_templates')
            ->with('establishments', $establishments)
            ->with('establishment_id', $establishment_id);
    }

    public function pdfTicketTemplates()
    {
        $establishments = Establishment::select(['id','description','template_ticket_pdf'])
            ->when(\App\Http\Middleware\SabPwaWeb::requested(request()), fn ($query) =>
                $query->whereKey(auth()->user()->establishment_id))->get();
        $establishment_id = auth()->user()->establishment_id;
        return view('tenant.advanced.pdf_ticket_templates')
            ->with('establishments', $establishments)
            ->with('establishment_id', $establishment_id);
    }

    public function pdfGuideTemplates()
    {
        return view('tenant.advanced.pdf_guide_templates');
    }

    public function pdfPreprintedTemplates()
    {
        return view('tenant.advanced.pdf_preprinted_templates');
    }

    public function record()
    {
        $configuration = Configuration::first();
        Configuration::setConfigSmtpMail();
        $is_restaurant_active = DB::connection('tenant')->table('business_turns')
            ->where('id', 3)
            ->where('active', 1)
            ->exists();

        $data = $configuration->toArray();
        $data['is_restaurant_active'] = $is_restaurant_active;
        return [
            'data' => array_merge(
                $configuration->getCollectionData(),
                [
                    'default_image' => $configuration->product_default_image,
                    'restaurant_tip_factor' => $configuration->restaurant_tip_factor,
                    'is_restaurant_active' => $is_restaurant_active,
                    'sidebar_mode' => $configuration->sidebar_mode ?? 'light',
                ]
            )
        ];
        $record = new ConfigurationResource($configuration);

        return  $record;
    }

    public function testEmail(Request $request)
    {
        $request->validate([
            'smtp_host' => 'required|string',
            'smtp_port' => 'required|numeric',
            'smtp_user' => 'required|string',
            'smtp_password' => 'required|string',
            'smtp_encryption' => 'nullable|string',
        ]);

        $this->applyTenantMailConfiguration($request->all());

        $recipient = Auth::user()->email ?? $request->user()->email;
        if (empty($recipient)) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró una dirección de correo válida para el usuario actual.',
            ], 422);
        }

        try {
            Mail::raw('Este es un correo de prueba para verificar la configuración SMTP del cliente.', function ($message) use ($recipient) {
                $message->to($recipient)->subject('Prueba de configuración SMTP');
            });

            return [
                'success' => true,
                'message' => 'Correo de prueba enviado a ' . $recipient,
            ];
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al enviar el correo de prueba: ' . $e->getMessage(),
            ], 500);
        }
    }

    protected function applyTenantMailConfiguration(array $data)
    {
        if (!empty($data['smtp_host']) && !empty($data['smtp_port']) && !empty($data['smtp_user']) && !empty($data['smtp_password'])) {
            Config::set('mail.host', $data['smtp_host']);
            Config::set('mail.port', $data['smtp_port']);
            Config::set('mail.username', $data['smtp_user']);
            Config::set('mail.password', $data['smtp_password']);
            Config::set('mail.encryption', $data['smtp_encryption'] ?? null);
        } else {
            Configuration::setConfigSmtpMail();
        }
    }

    public function storePriceDisplayDecimals(Request $request)
    {
        abort_if(auth()->user()->type === 'integrator', 403);
        $validated = $request->validate(['price_display_decimals' => ['required', 'integer', 'between:2,10']]);

        $configuration = Configuration::firstOrFail();
        $visual = (array) $configuration->visual;
        $visual['price_display_decimals'] = (int) $validated['price_display_decimals'];
        $configuration->visual = $visual;
        $configuration->save();

        return ['price_display_decimals' => $configuration->priceDisplayDecimals()];
    }

    public function store(ConfigurationRequest $request)
    {
        $cp = Company::query()
            ->select('id', 'number')
            ->first();

        $id = $request->input('id');
        $configuration = Configuration::findOrFail($id);
        $inputs = $request->all();
        unset($inputs['visual']['price_display_decimals']);
        // ######## INICIO ENVÍO AUTOMÁTICO HKA ########
        if (array_key_exists('auto_send_hka', $inputs)) {
            if ((bool) $inputs['auto_send_hka'] !== $configuration->auto_send_hka) {
                abort_unless(auth()->user() instanceof \App\Models\Tenant\User && auth()->user()->type === 'admin', 403);
                if (!$configuration->getConnection()->getSchemaBuilder()->hasColumn('configurations', 'auto_send_hka')) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'auto_send_hka' => 'Actualice esta empresa con hka:upgrade-auto-send-setting antes de cambiar el envío automático.',
                    ]);
                }
            } else {
                // Older clients and tenants can continue saving unrelated preferences.
                unset($inputs['auto_send_hka']);
            }
        }
        // ######## FIN ENVÍO AUTOMÁTICO HKA ########
        $configuration->fill($inputs);
        $listItemsByWarehouseChanged = $configuration->isDirty('list_items_by_warehouse');
        $configuration->save();

        if ($listItemsByWarehouseChanged) {
            CacheHelper::flush(['items_list']);
        }

        Cache::forget("{$cp->number}_token_sunat");

        $is_restaurant_active = DB::connection('tenant')->table('business_turns')
            ->where('id', 3)
            ->where('active', 1)
            ->exists();

        return [
            'success' => true,
            'configuration' => array_merge(
                $configuration->getCollectionData(),
                [
                    'default_image' => $configuration->product_default_image,
                    'restaurant_tip_factor' => $configuration->restaurant_tip_factor,
                    'is_restaurant_active' => $is_restaurant_active,
                ]
            ),
            'message' => 'Configuración actualizada',
        ];
    }

    /**
     * Solo guarda lo sdatos de token para el cliente
     *
     * @param Request $request
     *
     * @return array
     */
    public function storeApiRuc( Request  $request)
    {
        $configuration = Configuration::first();
        if(empty($configuration)){
            $configuration = new Configuration();
        }
        $configuration->token_apiruc = $request->token_apiruc;
        $configuration->url_apiruc = $request->url_apiruc;

        $configuration->save();

        return [
            'success' => true,
            'configuration' => $configuration->getCollectionData(),
            'message' => 'Configuración actualizada',
        ];
    }

    public function getPublicSearchBackground()
    {
        $configuration = Configuration::first();

        return response()->json([
            'success' => true,
            'background_color' => $configuration->public_search_bg_color ?? null,
            'background_image_url' => !empty($configuration->public_search_bg_image_path)
                ? asset('storage/' . ltrim($configuration->public_search_bg_image_path, '/'))
                : null,
        ]);
    }

    public function storePublicSearchBackground(Request $request)
    {
        $validated = $request->validate([
            'background_color' => ['nullable', 'regex:/^#([A-Fa-f0-9]{6})$/'],
            'background_image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_background_image' => ['nullable', 'boolean'],
        ]);

        $configuration = Configuration::first();
        $configuration->public_search_bg_color = !empty($validated['background_color'])
            ? strtolower($validated['background_color'])
            : null;

        if ($request->boolean('remove_background_image') && !empty($configuration->public_search_bg_image_path)) {
            Storage::disk('public')->delete($configuration->public_search_bg_image_path);
            $configuration->public_search_bg_image_path = null;
        }

        if ($request->hasFile('background_image')) {
            if (!empty($configuration->public_search_bg_image_path)) {
                Storage::disk('public')->delete($configuration->public_search_bg_image_path);
            }

            $configuration->public_search_bg_image_path = $request->file('background_image')
                ->store('uploads/public-search-backgrounds', 'public');
        }

        $configuration->save();

        return response()->json([
            'success' => true,
            'background_color' => $configuration->public_search_bg_color,
            'background_image_url' => !empty($configuration->public_search_bg_image_path)
                ? asset('storage/' . ltrim($configuration->public_search_bg_image_path, '/'))
                : null,
        ]);
    }

    public function tables()
    {
        $affectation_igv_types = AffectationIgvType::whereActive()->get();
        // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
        $global_discount_types = ChargeDiscountType::getGlobalDiscounts();
        // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES

        // Impresoras activas registradas por BenahiaPrinter, para el selector de impresora en auto_print
        $printers = Printer::where('active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'name', 'is_default'])
            ->toArray();

        return compact('affectation_igv_types', 'global_discount_types', 'printers');
    }

    public function visualDefaults()
    {
        $defaults = [
            'bg'       => 'light',
            'header'   => 'light',
            'sidebars' => 'light',
            'sidebar_margin' => true,
            'show_welcome_panel' => false,
        ];
        $configuration = Configuration::first();
        $configuration->visual = $defaults;
        $configuration->save();

        return [
            'success' => true,
            'message' => 'Configuración actualizada'
        ];
    }

    public function visualSettings(Request $request)
    {
        $configuration = Configuration::find(1);

        if (\App\Http\Middleware\SabPwaWeb::requested($request)) {
            if ($request->has('preference')) {
                abort_unless(array_keys($request->all()) === ['preference'], 422);
                $validated = $request->validate([
                    'preference' => 'required|array:bg,compact_sidebar,colums_grid_item,skin_id|size:1',
                    'preference.bg' => 'sometimes|required|string|in:white,dark',
                    'preference.compact_sidebar' => 'sometimes|required|boolean',
                    'preference.colums_grid_item' => 'sometimes|required|integer|between:2,5',
                    'preference.skin_id' => 'sometimes|required|integer|min:1',
                ])['preference'];
                if (isset($validated['skin_id'])) {
                    abort_unless(Skin::whereKey($validated['skin_id'])->exists(), 422);
                }
                if (isset($validated['bg'])) {
                    $configuration->visual = array_replace((array) $configuration->visual, [
                        'bg' => $validated['bg'],
                        'sidebar_theme' => $validated['bg'] === 'dark' ? 'dark' : 'white',
                    ]);
                } else {
                    $configuration->fill($validated);
                }
                $configuration->save();
                return ['success' => true, 'message' => 'Configuración actualizada'];
            }
            $token = 'nullable|string|max:40|regex:/^[a-zA-Z0-9_-]+$/D';
            $request->validate([
                'bg' => 'required|string|in:white,dark,light', 'header' => $token, 'sidebars' => $token,
                'sidebar_theme' => $token, 'black_theme' => $token, 'navbar' => $token,
                'sidebar_mode' => 'sometimes|string|in:light,dark', 'sidebar_margin' => 'boolean',
                'show_welcome_panel' => 'boolean', 'branch_selector_in_sidebar' => 'boolean',
                'outdoor_mode' => 'boolean', 'outdoor_level' => 'string|in:soft,medium,strong',
            ]);
        }

        $currentVisual = $configuration->visual;
        $currentSidebarMargin = (is_object($currentVisual) && property_exists($currentVisual, 'sidebar_margin'))
            ? (bool)$currentVisual->sidebar_margin
            : true;

        $currentShowWelcome = false;
        if (is_object($currentVisual) && property_exists($currentVisual, 'show_welcome_panel')) {
            $currentShowWelcome = (bool)$currentVisual->show_welcome_panel;
        } elseif (is_array($currentVisual) && array_key_exists('show_welcome_panel', $currentVisual)) {
            $currentShowWelcome = (bool)$currentVisual['show_welcome_panel'];
        }

        $currentBranchSelector = false;
        if (is_object($currentVisual) && property_exists($currentVisual, 'branch_selector_in_sidebar')) {
            $currentBranchSelector = (bool)$currentVisual->branch_selector_in_sidebar;
        } elseif (is_array($currentVisual) && array_key_exists('branch_selector_in_sidebar', $currentVisual)) {
            $currentBranchSelector = (bool)$currentVisual['branch_selector_in_sidebar'];
        }

        $sidebarMargin = $currentSidebarMargin;
        if ($request->has('sidebar_margin')) {
            $parsed = filter_var($request->sidebar_margin, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $sidebarMargin = is_null($parsed) ? $currentSidebarMargin : $parsed;
        }

        $currentOutdoorMode = false;
        $currentOutdoorLevel = 'medium';
        if (is_object($currentVisual)) {
            $currentOutdoorMode = property_exists($currentVisual, 'outdoor_mode')
                ? (bool)$currentVisual->outdoor_mode
                : false;
            $currentOutdoorLevel = property_exists($currentVisual, 'outdoor_level') && $currentVisual->outdoor_level
                ? $currentVisual->outdoor_level
                : 'medium';
        } elseif (is_array($currentVisual)) {
            $currentOutdoorMode = (bool)($currentVisual['outdoor_mode'] ?? false);
            $currentOutdoorLevel = $currentVisual['outdoor_level'] ?? 'medium';
        }

        $outdoorMode = $currentOutdoorMode;
        if ($request->has('outdoor_mode')) {
            $parsedOutdoor = filter_var($request->outdoor_mode, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $outdoorMode = is_null($parsedOutdoor) ? $currentOutdoorMode : $parsedOutdoor;
        }

        $outdoorLevel = $request->has('outdoor_level') ? $request->outdoor_level : $currentOutdoorLevel;
        if (!in_array($outdoorLevel, ['soft', 'medium', 'strong'], true)) {
            $outdoorLevel = 'medium';
        }


        $visuals = [
            'bg' => $request->bg,
            'header' => $request->header,
            'sidebars' => $request->sidebars,
            'navbar' => $request->navbar,
            'sidebar_theme' => $request->sidebar_theme,
            'black_theme' => $request->black_theme,
            'sidebar_margin' => $sidebarMargin,
            'show_welcome_panel' => $request->has('show_welcome_panel')
                ? (filter_var($request->show_welcome_panel, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $currentShowWelcome)
                : $currentShowWelcome,
            'branch_selector_in_sidebar' => $request->has('branch_selector_in_sidebar')
                ? (filter_var($request->branch_selector_in_sidebar, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $currentBranchSelector)
                : $currentBranchSelector,
            'outdoor_mode' => $outdoorMode,
            'outdoor_level' => $outdoorLevel,
        ];
        $configuration->visual = $visuals;
        if ($request->has('sidebar_mode')) {
            $configuration->sidebar_mode = $request->sidebar_mode;
        }
        $configuration->save();

        return [
            'success' => true,
            'message' => 'Configuración actualizada'
        ];
    }

    public function getSystemPhone()
    {
        // $configuration = Configuration::first();
        // $ws = $configuration->enable_whatsapp;

        // $current = url('/phone');
        // $parse_current = parse_url($current);
        // $explode_current = explode('.', $parse_current['host']);
        // $app_url = config('app.url');
        // if(!array_key_exists('port', $parse_current)){
        //     $path = $app_url.$parse_current['path'];
        // }else{
        //     $path = $app_url.':'.$parse_current['port'].$parse_current['path'];
        // }

        // $http = new Client(['verify' => false]);
        // $response = $http->request('GET', $path);
        // if($response->getStatusCode() == '200'){
        //     $body = $response->getBody();

        //     $configuration->phone_whatsapp = $body;
        //     $configuration->save();
        // }
        // return 'error';
    }

    public function uploadFile(Request $request)
    {
        if ($request->hasFile('file')) {
            $configuration = Configuration::first();

            $file = $request->file('file');
            $ext = $file->getClientOriginalExtension();
            $name = date('Ymd') . '_' . $configuration->id . '.' . $ext;

            request()->validate(['file' => 'required|image|mimes:jpeg,png,jpg,gif,svg,webp|max:2048']);

            UploadFileHelper::checkIfValidFile($name, $file->getPathName(), true);

            $file->storeAs('public/uploads/header_images', $name);

            $configuration->header_image = $name;

            $configuration->save();

            return [
                'success' => true,
                'message' => __('app.actions.upload.success'),
                'name'    => $name,
            ];
        }

        return [
            'success' => false,
            'message' => __('app.actions.upload.error'),
        ];
    }

    public function changeMode()
    {
        $configuration = Configuration::first();
        $visual = $configuration->visual;
        $visual->sidebar_theme = $visual->bg === 'dark' ? 'white' : 'dark';
        $visual->bg = $visual->bg === 'dark' ? 'white' : 'dark';
        $configuration->visual = $visual;
        $configuration->save();

        return redirect()->back();
    }


    public function apiruc()
    {
        $configuration = Configuration::first();
        return [
            'url_apiruc' => $configuration->url_apiruc,
            'token_apiruc' => $configuration->token_apiruc,
            'token_false' => !$configuration->UseCustomApiPeruToken(),
        ];
    }

    private function getMenu($modules) {
        $configuration = Configuration::first();
        return $menus = [
            'top_menu_a' => $modules->firstWhere('id', $configuration->top_menu_a_id) ?? '',
            'top_menu_b' => $modules->firstWhere('id', $configuration->top_menu_b_id) ?? '',
            'top_menu_c' => $modules->firstWhere('id', $configuration->top_menu_c_id) ?? '',
            'top_menu_d' => $modules->firstWhere('id', $configuration->top_menu_d_id) ?? '',
            'top_menu_extra_one' => $configuration->top_menu_extra_one ?? json_encode(['link' => '', 'initials' => '']),
            'top_menu_extra_two' => $configuration->top_menu_extra_two ?? json_encode(['link' => '', 'initials' => '']),
        ];
    }

    public function visualGetMenu()
    {
        $user = auth()->user();
        $modules = $user->levels()
            ->whereIn('module_id', $user->modules()->pluck('modules.id'))
            ->whereNotNull('route_name')->whereNotNull('label_menu')->get();

        return [
            'modules' => $modules,
            'can_edit' => $user->isAdmin() && $user->searchModule('configuration') && $user->searchLevel('configuration_visual'),
            'menu' => $this->getMenu($modules)
        ];
    }

    public function visualSetMenu(Request $request)
    {
        $options = $this->visualGetMenu();
        throw_unless($options['can_edit'], \Illuminate\Auth\Access\AuthorizationException::class);
        $request->validate(array_fill_keys(['menu_a', 'menu_b', 'menu_c', 'menu_d'], [
            'nullable', \Illuminate\Validation\Rule::in($options['modules']->pluck('id')->all()),
        ]));
        $configuration = Configuration::first();
        $configuration->top_menu_a_id = $request->menu_a;
        $configuration->top_menu_b_id = $request->menu_b;
        $configuration->top_menu_c_id = $request->menu_c;
        $configuration->top_menu_d_id = $request->menu_d;

        // Convertir a JSON si viene como array, si no, mantener el valor
        $configuration->top_menu_extra_one = is_array($request->menu_extra_1)
            ? json_encode($request->menu_extra_1)
            : $request->menu_extra_1;

        $configuration->top_menu_extra_two = is_array($request->menu_extra_2)
            ? json_encode($request->menu_extra_2)
            : $request->menu_extra_2;

        $configuration->save();

        return [
            'success' => true,
            'menu' => $this->getMenu($options['modules']),
            'message' => 'Configuración actualizada',
        ];
    }

    public function visualUploadSkin(Request $request)
    {
        if (strtolower($request->file->getClientOriginalExtension()) !== 'css') {
            return [
                'success' => false,
                'message' =>  'Tipo de archivo no permitido',
            ];
        }
        if (Storage::disk('public')->exists('skins'.DIRECTORY_SEPARATOR.$request->file->getClientOriginalName())) {
            return [
                'success' => false,
                'message' =>  'Archivo ya existe',
            ];
        }

        if ($request->hasFile('file')) {
            $file = $request->file('file');

            $file_content = file_get_contents($file->getRealPath());
            $filename = $file->getClientOriginalName();
            $name = pathinfo($file->getClientOriginalName());


            Storage::disk('public')->put('skins'.DIRECTORY_SEPARATOR.$filename, $file_content);

            $skin = new Skin;
            $skin->filename = $filename;
            $skin->name = $name['filename'];
            $skin->save();

            return [
                'success' => true,
                'message' => 'Archivo cargado exitosamente',
                'skins'   => Skin::all()->map(fn($s) => $s->getCollectionData()),
            ];
        }
        return [
            'success' => false,
            'message' =>  __('app.actions.upload.error'),
        ];
    }

    public function visualDeleteSkin(Request $request)
    {
        $skin = Skin::find($request->id);

        if (!$skin) {
            return ['success' => false, 'message' => 'Tema no encontrado'];
        }

        if ($skin->is_system) {
            return ['success' => false, 'message' => 'No se pueden eliminar los temas del sistema'];
        }

        try {
            $config = Configuration::first();
            if ($config && $config->skin_id == $request->id) {
                return ['success' => false, 'message' => 'No se puede eliminar el tema actualmente en uso'];
            }
        } catch (\Exception $e) {
            // Si falla la consulta de configuración, continuamos con el delete
        }

        Storage::disk('public')->delete('skins'.DIRECTORY_SEPARATOR.$skin->filename);
        $skin->delete();

        return [
            'success' => true,
            'message' => 'Tema eliminado correctamente',
            'skins'   => Skin::all()->map(function($s) { return $s->getCollectionData(); }),
        ];
    }


    /**
     *
     * Consulta de imagenes footer
     *
     * @return array
     */
    public function getPdfFooterImages()
    {
        return Configuration::first()->getDataPdfFooterImages();
    }


    /**
     *
     * Cargar imagenes para pdf footer
     *
     * @param  Request $request
     * @return array
     */
    public function pdfFooterImages(Request $request)
    {
        $images = $request->images;
        $data = [];
        $configuration = Configuration::first();
        $folder = 'pdf_footer_images';

        foreach ($images as $index => $image)
        {
            $temp_path = $image['temp_path'] ?? null;

            if($temp_path)
            {
                $old_filename = $image['filename'];
                UploadFileHelper::checkIfValidFile($old_filename, $temp_path, true);
                $first_old_filename = explode('.', $old_filename)[0];
                $filename = UploadFileHelper:: uploadImageFromTempFile($folder, $old_filename, $temp_path, "{$first_old_filename}_{$index}_", true);
            }
            else
            {
                $filename = $image['name'];
            }

            $data [] = [
                'filename' => $filename,
            ];

        }

        $configuration->pdf_footer_images = $data;
        $configuration->update();

        return $this->generalResponse(true, 'Proceso realizado correctamente.');
    }


}
