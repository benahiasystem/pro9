<?php

    namespace Modules\DocumentaryProcedure\Http\Controllers;

    use App\Models\Tenant\Company;
    use App\Models\Tenant\Person;
    use App\Models\Tenant\User;
    use Barryvdh\DomPDF\Facade\Pdf as PDF;
    use Carbon\Carbon;
    use Illuminate\Contracts\View\Factory;
    use Illuminate\Database\Eloquent\Collection;
    use Illuminate\Database\Query\Builder;
    use Illuminate\Foundation\Application;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Illuminate\Http\UploadedFile;
    use Illuminate\Routing\Controller;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Str;
    use Illuminate\Validation\ValidationException;
    use Illuminate\View\View;
    use InvalidArgumentException;
    use Modules\DocumentaryProcedure\Exports\TramiteExport;
    use Modules\DocumentaryProcedure\Http\Requests\DocumentarySimplifyRequest;
    use Modules\DocumentaryProcedure\Http\Resources\DocumentaryFileCollection;
    use Modules\DocumentaryProcedure\Models\DocumentaryAction;
    use Modules\DocumentaryProcedure\Models\DocumentaryDocument;
    use Modules\DocumentaryProcedure\Models\DocumentaryFile as Expediente;
    use Modules\DocumentaryProcedure\Models\DocumentaryFileOffice as FileRelStage;
    use Modules\DocumentaryProcedure\Models\DocumentaryFilesArchives as FilesFolder;
    use Modules\DocumentaryProcedure\Models\DocumentaryGuidesNumber;
    use Modules\DocumentaryProcedure\Models\DocumentaryGuidesNumberStatus;
    use Modules\DocumentaryProcedure\Models\DocumentaryObservation as Observation;
    use Modules\DocumentaryProcedure\Models\DocumentaryOffice as Stage;
    use Modules\DocumentaryProcedure\Models\DocumentaryProcess as Tramite;
    use Modules\DocumentaryProcedure\Models\RelUserToDocumentaryOffices as UserRelStages;
    use Throwable;
    use Modules\Finance\Helpers\UploadFileHelper;
    use Modules\DocumentaryProcedure\Services\DocumentaryFileAccess;

    /**
     * Class DocumentaryFileController
     *
     * @package Modules\DocumentaryProcedure\Http\Controllers
     */
    class DocumentaryFileController extends Controller
    {

        protected $holidays;

        /**
         * DocumentaryFileController constructor.
         *
         * @param $holidays
         */
        public function __construct()
        {
            $year = Carbon::now()->format('Y');

            // Dias feriados
            $this->holidays = [
                '01-01-' . $year,
                '01-04-' . $year,
                '02-04-' . $year,
                '01-05-' . $year,
                '02-06-' . $year,
                '28-07-' . $year,
                '29-07-' . $year,
                '30-08-' . $year,
                '08-10-' . $year,
                '01-11-' . $year,
                '08-12-' . $year,
                '25-12-' . $year,
            ];
        }

        public function getData(Request $request)
        {

            $holiday = $this->holidays;
            $records = $this
                ->getRecords($request)
                ;
            return new DocumentaryFileCollection($records->paginate(config('tenant.items_per_page')));
            return json_decode($record);
        }

        /**
         * @param Request $request
         * @param int     $id
         *
         * @return \Illuminate\Database\Eloquent\Builder|Builder|\Modules\DocumentaryProcedure\Models\Expediente
         */
        public function getRecords(Request $request, $id = 0)
        {
            $files = Expediente::with('offices')
                ->orderBy('documentary_files.id', 'DESC')
            ;
            if($request->has('archived') && $request->archived === true){
                $files->WithArchive();
            }else{
                $files->WithOutArchive();
            }



            $guides = DocumentaryGuidesNumber::query();
            $dateStart = ($request->has('date_start')) ? $request->date_start : Carbon::now()->format('Y-m-d');
            $dateEnd = ($request->has('date_end')) ? $request->date_end : Carbon::now()->format('Y-m-d');

            $files->whereBetween('date_register', [$dateStart, $dateEnd]);
            $documentary_office_id = 0;
            if ($request->has('documentary_office_id') && !empty($request->documentary_office_id)) {
                $documentary_office_id = (int)$request->documentary_office_id;
            }
            $window = $request->attributes->has('sabReportBranch');
            if ($window) {
                $files->forPwaWindow($request->user('web'));
                if ($request->filled('documentary_guides_number_status_id')) {
                    $files->where('documentary_guides_number_status_id', $request->input('documentary_guides_number_status_id'));
                }
            } elseif (auth()->user()->type !== 'admin') {
                $etapas = UserRelStages::where([
                    'user_id' => auth()->user()->id,
                ])->get()->pluck('documentary_office_id');

                $files->wherein('documentary_office_id', $etapas);
            }

            if ($request->has('subject')) {
                $files->where('subject', 'like', "%" . $request->subject . "%");
            }

            if ($request->filled('person_id')) {
                $files->where('person_id',  $request->person_id);
            }
            if ($request->has('invoice')) {
                $files->where('invoice', 'like', "%" . $request->invoice . "%");
            }
            if ($request->has('guide')) {
                $guide = $request->guide;
                $guides->where('guide','like',"%$guide%");
                $files->wherein('id',$guides->distinct()->get()->pluck('doc_file_id'));
            }


            if ($documentary_office_id != 0) {
                $files->where($window ? 'documentary_office_id' : 'documentary_guides_number_status_id', $documentary_office_id);
            }


            if($request->has('expired') && $request->expired === true){

                 $files->Expired();
            }

            if ($id != 0) {
                $files->where('id', $id);
            }
            return $files;
        }

        /**
         * @param Request $request
         *
         * @return Factory|Application|JsonResponse|View
         */
        public function index(Request $request)
        {
            $holiday = $this->holidays;
            $files = $this
                ->getRecords($request)
                ->get()
                ->transform(function (Expediente $row) use ($holiday) {
                    return $row->getCollectionData($holiday);
                });
            if (request()->ajax()) {
                return response()->json(['data' => $files], 200);
            }
            $holidays = $this->holidays;
            $processes = Tramite::orderBy('name')
                // ->whereActive(true)
                ->get()
                ->transform(function (Tramite $row) use ($holidays) {
                    return $row->getCollectionData($holidays);
                });
            $actions = DocumentaryAction::orderBy('name')
                // ->whereActive(true)
                ->get()
                ->transform(function ($row) {
                    /** @var DocumentaryAction $row */
                    return $row->getCollectionData();
                });
            $customers = Person::with('addresses')
                ->whereIsEnabled()
                ->orderBy('name')
                ->take(20)
                ->get()
                ->transform(function (Person $row) {
                    return $row->getCollectionData();
                });

            $offices = Stage::orderBy('id')
                // ->whereActive(true)
                ->get()
                ->transform(function (Stage $row) {
                    return $row->getCollectionData();
                });


            $documentTypes = DocumentaryDocument::orderBy('name')
                ->whereActive(true)
                ->get()
                ->transform(function (DocumentaryDocument $row) {
                    return $row->getCollectionData();
                });
            return view('documentaryprocedure::files',
                compact(
                    'files',
                    'processes',
                    'documentTypes',
                    'actions',
                    'customers',
                    'offices'));
        }

        /**
         * @param Request $request
         *
         * @return Factory|Application|JsonResponse|View
         */
        public function index_simplify(Request $request)
        {
            $holiday = $this->holidays;
            // Se obliga que sean simplificados
            $request->merge(['simplify'=>1]);
            $files = $this
                ->getRecords($request)
                ->get()
                ->transform(function (Expediente $row) use ($holiday) {
                    return $row->getCollectionData($holiday);
                });
            if (request()->ajax()) {
                return response()->json(['data' => $files], 200);
            }
            $holidays = $this->holidays;
            $processes = Tramite::orderBy('name')
                // ->whereActive(true)
                ->get()
                ->transform(function (Tramite $row) use ($holidays) {
                    return $row->getCollectionData($holidays);
                });
            $actions = DocumentaryAction::orderBy('name')
               // ->whereActive(true)
                ->get()
                ->transform(function (DocumentaryAction $row) {
                    return $row->getCollectionData();
                });
            $customers = Person::with('addresses')
                ->whereIsEnabled()
                ->orderBy('name')
                ->take(20)
                ->get()
                ->transform(function (Person $row) {
                    return $row->getCollectionData();
                });

            $offices = Stage::orderBy('id')
            //    ->whereActive(true)
                ->get()
                ->transform(function (Stage $row) {
                    return $row->getCollectionData();
                });


            $documentTypes = DocumentaryDocument::orderBy('name')
               ->whereActive(true)
                ->get()
                ->transform(function (DocumentaryDocument $row) {
                    return $row->getCollectionData();
                });
            $statusDocumentary = DocumentaryGuidesNumberStatus::all();
            return view('documentaryprocedure::files_simplify',
                compact(
                    'files',
                    'processes',
                    'documentTypes',
                    'statusDocumentary',
                    'actions',
                    'customers',
                    'offices'));
        }
        public function index_simplify_new(Request $request, $id = 0)
        {
            $holiday = $this->holidays;
            // Se obliga que sean simplificados
            $request->merge(['simplify'=>1]);
            $files = $this
                ->getRecords($request)
                ->get()
                ->transform(function (Expediente $row) use ($holiday) {
                    return $row->getCollectionData($holiday);
                });
            if (request()->ajax()) {
                return response()->json(['data' => $files], 200);
            }
            $holidays = $this->holidays;
            $processes = Tramite::orderBy('name')
               // ->whereActive(true)
                ->get()
                ->transform(function (Tramite $row) use ($holidays) {
                    return $row->getCollectionData($holidays);
                });
            $actions = DocumentaryAction::orderBy('name')
            //    ->whereActive(true)
                ->get()
                ->transform(function (DocumentaryAction $row) {
                    return $row->getCollectionData();
                });
            $customers = Person::with('addresses')
                ->whereIsEnabled()
                ->orderBy('name')
                ->take(20)
                ->get()
                ->transform(function (Person $row) {
                    return $row->getCollectionData();
                });

            $offices = Stage::orderBy('id')
            //    ->whereActive(true)
                ->get()
                ->transform(function (Stage $row) {
                    return $row->getCollectionData();
                });


            $documentTypes = DocumentaryDocument::orderBy('name')
                ->whereActive(true)
                ->get()
                ->transform(function (DocumentaryDocument $row) {
                    return $row->getCollectionData();
                });
            $statusDocumentary = DocumentaryGuidesNumberStatus::all();
            $recordid = (int)$id;
            return view('documentaryprocedure::files_simplify_form',
                compact(
                    'files',
                    'processes',
                    'documentTypes',
                    'statusDocumentary',
                    'recordid',
                    'actions',
                    'customers',
                    'offices'));
        }
        public function getDocumentary($id = 0){
            $file =   Expediente::find($id);
            $data = [];
            if(!empty($file)) {
                DocumentaryFileAccess::authorize(request(), $file);
                $data = $file->getCollectionData();
            }
            return $data;

        }

        /**
         * Save Expediente
         *
         * @param Request $request
         *
         * @return JsonResponse
         */
        public function store(Request $request)
        {

            try {
                $file = new Expediente();
                $file = $this->saveExpediente($request, $file);
                return response()->json([
                    'data' => $file,
                    'message' => 'Expediente guardada de forma correcta.',
                    'succes' => true,
                ], 200);
            } catch (Throwable $th) {

                return response()->json([
                    'message' => 'Ocurrió un error al procesar su petición. Detalles: ' . $th->getMessage(),
                    'succes' => false,
                ], 500);
            }
        }
        /**
         * Save Expediente
         *
         * @param DocumentarySimplifyRequest $request
         *
         * @return JsonResponse
         */
        public function store_simplify(DocumentarySimplifyRequest $request)
        {
            if ($request->attributes->get('sabDocumentaryWindow')) {
                return $this->createInWindow($request);
            }

            $id = $request->filled('id') ? (int) $request->id : null;
            $guides = $request->input('guides', []);
            $date_register = Carbon::createFromFormat('Y-m-d H:i:s',$request->date_register." ".$request->time_register);

            $file = $id ? Expediente::query()->findOrFail($id) : new Expediente();
            $process = null;
            if ($id) {
                DocumentaryFileAccess::authorize($request, $file, (int) $file->documentary_office_id);
            } else {
                $process = Tramite::query()->findOrFail((int) $request->documentary_process_id);
                $initialStageId = $process->getDocumentaryOfficesOrder()[0] ?? $process->getDocumentaryOffices()[0] ?? null;
                abort_unless($initialStageId, 422, 'El trámite debe tener al menos una etapa activa.');
                $file->setDocumentaryOfficeId((int) $initialStageId);
                DocumentaryFileAccess::authorize($request, $file, (int) $initialStageId);
            }

            // Check every submitted guide against the persisted guide and the target
            // office before mutating the expediente. Existing guide ownership cannot
            // be used to move a record across offices the actor cannot access.
            $stageIds = $id
                ? $this->orderedStageIds($file)
                : array_values(array_unique(array_map('intval', $process->getDocumentaryOfficesOrder()
                    ?: $process->getDocumentaryOffices())));
            $existingGuides = [];
            foreach ($guides as $guide) {
                $guide = is_array($guide) ? $guide : [];
                $guideId = (int) ($guide['id'] ?? 0);
                $requestedOfficeId = isset($guide['doc_office_id']) ? (int) $guide['doc_office_id'] : null;
                if ($guideId > 0) {
                    abort_unless($id, 422, 'No se puede actualizar una guía sin un expediente existente.');
                    $existingGuide = DocumentaryGuidesNumber::query()
                        ->where('doc_file_id', $file->id)
                        ->findOrFail($guideId);
                    $officeId = (int) $existingGuide->doc_office_id;
                    abort_if($requestedOfficeId !== null && $requestedOfficeId !== $officeId, 422,
                        'La oficina de origen de la guía no se puede cambiar al editarla.');
                    $existingGuides[$guideId] = $existingGuide;
                } else {
                    $officeId = $requestedOfficeId ?? (int) $file->documentary_office_id;
                }
                abort_unless($officeId > 0 && in_array($officeId, $stageIds, true), 422,
                    'La guía debe pertenecer a una etapa del expediente.');
                DocumentaryFileAccess::authorize($request, $file, $officeId);

                if ($guideId === 0) {
                    $responsibleId = (int) ($guide['user_id'] ?? 0);
                    $actor = $request->user('web') ?: $request->user();
                    abort_unless($responsibleId > 0 && $actor
                        && $this->windowSellers($actor)->whereKey($responsibleId)->exists(), 403,
                        'El responsable seleccionado no está habilitado para esta oficina.');
                }

                if ($guideId > 0) {
                    DocumentaryFileAccess::authorize($request, $file, (int) $existingGuide->doc_office_id);
                }
            }


            /*    'user_id',
            'documentary_document_id',
            'documentary_process_id',
            'number',
            'year',
            'invoice',
            'date_register',
            'time_register',
            'person_id',
            'sender',
            'subject',
            'attached_file',
            'observation',
            'status',
            'documentary_office_id',
            'requirements',
            */
            $request->merge([
                'year'=>$date_register->format('Y')
            ]);
            return DB::connection('tenant')->transaction(function () use ($request, $file, $guides, $existingGuides) {
                $process = Tramite::query()->lockForUpdate()->findOrFail((int) $request->documentary_process_id);
                if ($file->exists) {
                    $file = Expediente::query()->lockForUpdate()->findOrFail($file->id);
                    DocumentaryFileAccess::authorize($request, $file, (int) $file->documentary_office_id);
                    if ((int) $request->documentary_process_id !== (int) $file->documentary_process_id
                        && ($file->offices()->exists() || $file->documentary_guide_number()->exists())) {
                        throw ValidationException::withMessages([
                            'documentary_process_id' => 'No se puede cambiar el trámite de un expediente que ya tiene etapas o seguimientos.',
                        ]);
                    }
                } else {
                    $initialStageId = $process->getDocumentaryOfficesOrder()[0]
                        ?? $process->getDocumentaryOffices()[0]
                        ?? null;
                    abort_unless($initialStageId, 422, 'El trámite debe tener al menos una etapa activa.');
                    $file->setDocumentaryOfficeId((int) $initialStageId);
                    DocumentaryFileAccess::authorize($request, $file, (int) $initialStageId);
                }
                $stageIds = $file->exists && (int) $file->documentary_process_id === (int) $process->id
                    ? $this->orderedStageIds($file)
                    : array_values(array_unique(array_map('intval', $process->getDocumentaryOfficesOrder()
                        ?: $process->getDocumentaryOffices())));
                foreach ($guides as $guide) {
                    $guide = is_array($guide) ? $guide : [];
                    $guideId = (int) ($guide['id'] ?? 0);
                    $officeId = $guideId > 0
                        ? (int) DocumentaryGuidesNumber::query()->where('doc_file_id', $file->id)
                            ->lockForUpdate()->findOrFail($guideId)->doc_office_id
                        : (int) ($guide['doc_office_id'] ?? $file->documentary_office_id);
                    abort_unless($officeId > 0 && in_array($officeId, $stageIds, true), 422,
                        'La guía debe pertenecer a una etapa del expediente.');
                    DocumentaryFileAccess::authorize($request, $file, $officeId);
                    if ($guideId === 0) {
                        $responsibleId = (int) ($guide['user_id'] ?? 0);
                        $actor = $request->user('web') ?: $request->user();
                        $responsible = $responsibleId > 0
                            ? User::query()->lockForUpdate()->find($responsibleId)
                            : null;
                        abort_unless($responsible && $actor
                            && $this->windowSellers($actor)->whereKey($responsible->id)->exists(), 403,
                            'El responsable seleccionado no está habilitado para esta oficina.');
                    }
                }
                $file = $this->saveExpediente($request, $file);
                if(empty($file->sender) && !empty($request->sender)){
                    $file->sender = $request->sender;
                    $file->saveOrFail();
                }
                foreach($guides as $guide){
                    $guide = is_array($guide) ? $guide : [];
                    $guideId = (int) ($guide['id'] ?? 0);
                    if ($guideId > 0) {
                        $g = DocumentaryGuidesNumber::query()
                            ->where('doc_file_id', $file->id)
                            ->lockForUpdate()
                            ->findOrFail($guideId);
                        $officeId = (int) $existingGuides[$guideId]->doc_office_id;
                        abort_unless((int) $g->doc_office_id === $officeId, 409,
                            'La guía cambió de oficina durante la edición; vuelva a cargar el expediente.');
                        DocumentaryFileAccess::authorize($request, $file, $officeId);
                    } else {
                        $g = new DocumentaryGuidesNumber();
                        $officeId = (int) ($guide['doc_office_id'] ?? $file->documentary_office_id);
                    }

                    $responsibleId = (int) ($guide['user_id'] ?? 0);
                    unset($guide['id'], $guide['doc_file_id'], $guide['user_id']);
                    $g->fill($guide);
                    $g->doc_file_id = $file->id;
                    $g->doc_office_id = $officeId;
                    if (!$g->exists) {
                        $g->user_id = $responsibleId;
                    }
                    $g->saveOrFail();

                }

                return response()->json([
                    'data' => $file,
                    'message' => 'Expediente guardada de forma correcta.',
                    'succes' => true,
                ], 200);
            });
        }


        /**
         * @param Request    $request
         * @param Expediente $file
         *
         * @return Expediente
         */
        public function saveExpediente(Request $request, Expediente $file)
        {
            $person_id = $request->person_id;
            $is_simplify = (bool)( $request->is_simplify ?? 0);
            $sender = $request->person;
            if(is_string($sender)){
                $sender = json_decode($sender);
            }

            $request->merge(['sender' => $sender]);
            if ($request->hasFile('attachFile') && $request->file('attachFile')->isValid()) {
                $request->merge(['attached_file' => $this->storeFile($request->file('attachFile'))]);
            }
            $file
                // ->setDocumentaryOfficeId($request->documentary_process_id)
                ->setDocumentaryProcessId($request->documentary_process_id)
                ->setYear($request->year)
                ->setInvoice($request->invoice)
                ->setDateRegister($request->date_register)
                ->setTimeRegister($request->time_register)
                ->setSenderAttribute($sender)
                ->setDocumentaryDocumentId(0)
                ->setPersonId($person_id);

            //$file = new Expediente($request->all());
            // $file->load('offices');

            if ($request->has('requirements_id') && !empty($request->requirements_id) && $is_simplify !== true) {
                $requirements = [];
                $requirements_id = $request->requirements_id;
                if(is_string($requirements_id)) {
                    $requirements_id = (json_decode($request->requirements_id));
                }
                foreach ($requirements_id as $requirement) {
                    $requirement = (int)$requirement;
                    if ($requirement != 0) {
                        $requirements[] = $requirement;
                    }
                }
                $file->setRequirements($requirements);
            }

            $file->push();
            $file_id = $file->id;

            $holidays = $this->holidays;
            $tramite = Tramite::find($request->documentary_process_id);

            $col = $tramite->getCollectionData($holidays);
            $etapas = $col['full_stages'];
            /** @var Collection $relacion_etapas */
            $relacion_etapas = FileRelStage::where('documentary_file_id', $file_id)->get();

            /** @var array $stage */
            if ($relacion_etapas->count() == 0) {
                foreach ($etapas as $stage) {
                    $data = [
                        'documentary_file_id' => $file->id,
                        'documentary_office_id' => $stage['id'],
                        'documentary_action_id' => 0,
                        'observation' => 0,
                        // 'status',
                        'office_name' => $stage['name'],
                        'process_name' => $col['name'],
                        'documentary_process_id' => $request->documentary_process_id,
                        'complete' => 0,
                        'start_date' => $stage['start_date'],
                        'end_date' => $stage['end_date'],
                        'days' => $stage['days'],
                    ];
                    if ($file->documentary_office_id == 0) {
                        $file->setDocumentaryOfficeId($stage['id'])->push();
                    }
                    $eta = new FileRelStage($data);
                    $eta->push();
                }
            }

            if ($request->hasFile('attachments')) {
                $file_documentary_office_id = (int)$file->documentary_office_id;
                foreach ($request->file('attachments', []) as $attachment) {
                    /** @var UploadedFile $attachment */
                    $data = [
                        'user_id' => auth()->user()->id,
                        'documentary_file_id' => $file_id,
                        'documentary_office_id' => $file_documentary_office_id,
                        'documentary_guides_number_id' => 0,
                        'observation' => '',
                        'attached_file' => $this->storeFile($attachment),
                    ];
                    $files = new FilesFolder($data);
                    $files->push();

                }
            }
            return $file;
        }

        /**
         * @param UploadedFile $file
         *
         * @return string
         */
        private function storeFile(UploadedFile $file): string
        {
            $ext = strtolower($file->getClientOriginalExtension());
            $filenameOriginal = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $filenameOriginal = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filenameOriginal) ?: 'adjunto';
            $name = $filenameOriginal . '-' . Str::uuid() . ($ext !== '' ? '.' . $ext : '');

            $allowed_file_types_images = ['image/jpg', 'image/jpeg', 'image/png', 'image/gif', 'image/svg', 'image/svg+xml', 'image/webp'];
            $is_image = UploadFileHelper::getIsImage($file->getPathName(), $allowed_file_types_images);

            $allowed_file_types = ['image/jpg', 'image/jpeg', 'image/png', 'image/gif', 'image/svg', 'image/svg+xml', 'image/webp', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
            UploadFileHelper::checkIfValidFile($name, $file->getPathName(), $is_image, 'jpg,jpeg,png,gif,svg,webp,docx,pdf,xlsx', $allowed_file_types);

            $path = 'storage/uploads/files/';
            $fullpath = $file->storeAs($path, $name);

            return $fullpath;
        }


        /**
         * @param Request $request
         *
         * @return JsonResponse
         */
        public function nextStep(Request $request)
        {
            $guides = $this->normalizeGuideNumbers($request->input('guides', []));
            $documentary_action_id = (int)$request->documentary_action_id;
            $documentary_office_id = (int)$request->documentary_office_id;
            $next = null;
            $hadObservation = ($request->hadObservation == 'true') ? true : false;
            $observation = $request->observation;
            if (empty($observation)) $observation = null;
            $office = Expediente::query()->findOrFail($request->id);
            DocumentaryFileAccess::authorize($request, $office, (int) $office->documentary_office_id);
            $stageFiles = $this->validatedStageFiles($request);
            $currentStage = FileRelStage::where([
                'documentary_file_id' => $office->id,
                'documentary_office_id' => $office->documentary_office_id,
            ])->first();
            $current_office = (int)$office->documentary_office_id;
            $documentary_office_id = $this->resolveStageDestination(
                $office,
                $documentary_office_id,
                'next',
                $hadObservation
            );
            // Se genera la observacion si existe
            if ($hadObservation == true) {
                $ob = new Observation();
                $ob->setDocFileId($office->id)->setObservation($observation)->push();
                $ob->push();
            }
            // Si tiene numeros de referencia, se almacenan
            $this->persistGuideNumbers($office, $guides);

            if ($hadObservation == false) {
                $office
                    ->setDocumentaryOfficeId($documentary_office_id)
                    ->setObservation($observation);
                $office->push();
            }
            // Si no tiene observacion y si existe la etapa actual, se guarda
            $nextstages = null;
            if ($hadObservation == false && !empty($currentStage)) {
                $orderedIds = $this->orderedStageIds($office);
                $destinationPosition = array_search($documentary_office_id, $orderedIds, true);
                if ($destinationPosition !== false) {
                    $completedIds = array_slice($orderedIds, 0, $destinationPosition + 1);
                    $nextstages = FileRelStage::where('documentary_file_id', $office->id)
                        ->whereIn('documentary_office_id', $completedIds)
                        ->get();
                    foreach ($nextstages as $st) {
                        $st->setComplete(1)->push();
                    }
                }
            }

            // Si existen archivos, se guardan
            if ($stageFiles) {
                foreach ($stageFiles as $file) {
                    /** @var UploadedFile $file */
                    $data = [
                        'user_id' => auth()->user()->id,
                        'documentary_file_id' => $request->id,
                        'documentary_office_id' => $current_office,
                        'documentary_guides_number_id' => 0,
                        'observation' => $observation,
                        'attached_file' => $this->storeFile($file),
                    ];
                    $newFile = new FilesFolder($data);
                    $newFile->push();
                }

            }
            $files = $this->getRecords($request)
                ->get()
                ->transform(function (Expediente $row) {
                    return $row->getCollectionData();
                });
            return response()->json([
                'data' => $office,
                'nextstages' => $nextstages,
                'files' => $files,
                'current_office' => $current_office,
                'next_office' => $office->documentary_office_id,
                'message' => 'Expediente guardado de forma correcta.',
                'succes' => true,
            ], 200);
        }

        /**
         * @param Request $request
         *
         * @return JsonResponse
         */
        public function backStep(Request $request)
        {

            $guides = $this->normalizeGuideNumbers($request->input('guides', []));
            $next = null;
            $documentary_action_id = (int)$request->documentary_action_id;
            $documentary_office_id = (int)$request->documentary_office_id;
            $observation = $request->observation;
            $hadObservation = ($request->hadObservation == 'true') ? true : false;
            if (empty($observation)) $observation = null;

            $office = Expediente::query()->findOrFail($request->id);
            DocumentaryFileAccess::authorize($request, $office, (int) $office->documentary_office_id);
            $stageFiles = $this->validatedStageFiles($request);
            $currentStage = FileRelStage::where([
                'documentary_file_id' => $office->id,
                'documentary_office_id' => $office->documentary_office_id,
            ])->first();
            $current_office = $office->documentary_office_id;

            $documentary_office_id = $this->resolveStageDestination(
                $office,
                $documentary_office_id,
                'back',
                $hadObservation
            );

            if ($hadObservation == true) {
                $ob = new Observation();
                $ob->setDocFileId($office->id)->setObservation($observation)->push();
                $ob->push();
            }

            $this->persistGuideNumbers($office, $guides);

            if ($hadObservation == false) {

                $office
                    ->setDocumentaryOfficeId($documentary_office_id)
                    ->setObservation($observation);
                $office->push();
            }
            if ($hadObservation == false && !empty($currentStage)) {
                $orderedIds = $this->orderedStageIds($office);
                $destinationPosition = array_search($documentary_office_id, $orderedIds, true);
                if ($destinationPosition !== false) {
                    $incompleteIds = array_slice($orderedIds, $destinationPosition);
                    $nextstages = FileRelStage::where('documentary_file_id', $office->id)
                        ->whereIn('documentary_office_id', $incompleteIds)
                        ->get();
                    foreach ($nextstages as $st) {
                        $st->setComplete(0)->push();
                    }
                }
            }

            if ($stageFiles) {
                foreach ($stageFiles as $file) {
                    /** @var UploadedFile $file */
                    $data = [
                        'user_id' => auth()->user()->id,
                        'documentary_file_id' => $request->id,
                        'documentary_office_id' => $current_office,
                        'documentary_guides_number_id' => 0,
                        'observation' => $observation,
                        'attached_file' => $this->storeFile($file),
                    ];
                    $newFile = new FilesFolder($data);
                    $newFile->push();
                }

            }
            $files = $this->getRecords($request)
                ->get()
                ->transform(function ($row) {
                    /** @var Expediente $row */
                    return $row->getCollectionData();
                });

            return response()->json([
                'data' => $office,
                'files' => $files,
                'message' => 'Expediente guardado de forma correcta.',
                'back' => $next,
                'current_office' => $current_office,
                'succes' => true,
            ], 200);
        }

        private function normalizeGuideNumbers($guides): array
        {
            if (is_string($guides)) {
                $guides = json_decode($guides, true);
            }
            if (!is_array($guides)) {
                return [];
            }

            $normalized = [];
            foreach ($guides as $guide) {
                if (is_object($guide)) {
                    $guide = (array) $guide;
                }
                if (!is_array($guide)) {
                    continue;
                }

                $origin = $guide['origin'] ?? '';
                $number = $guide['guide'] ?? '';
                if (!is_scalar($origin) || !is_scalar($number)) {
                    continue;
                }
                $origin = trim((string) $origin);
                $number = trim((string) $number);
                if ($origin === '' && $number === '') {
                    continue;
                }

                $normalized[] = ['origin' => $origin === '' ? null : $origin, 'guide' => $number];
            }
            return $normalized;
        }

        /**
         * Resolve the requested destination only against stages attached to this expediente.
         * A same-stage selection advances to the adjacent stage; observations keep the current stage.
         */
        private function resolveStageDestination(Expediente $file, int $requestedOfficeId, string $direction, bool $hadObservation): int
        {
            $currentOfficeId = (int) $file->documentary_office_id;
            if ($hadObservation) {
                return $currentOfficeId;
            }

            $stageIds = $this->orderedStageIds($file);

            abort_unless(in_array($currentOfficeId, $stageIds, true), 422, 'La etapa actual no pertenece al expediente.');
            abort_unless(in_array($requestedOfficeId, $stageIds, true), 422, 'La etapa seleccionada no pertenece al expediente.');

            $currentPosition = array_search($currentOfficeId, $stageIds, true);
            $requestedPosition = array_search($requestedOfficeId, $stageIds, true);

            if ($direction === 'next') {
                abort_unless($requestedPosition >= $currentPosition, 422, 'No se puede avanzar a una etapa anterior.');
                if ($requestedPosition === $currentPosition) {
                    return $stageIds[$currentPosition + 1] ?? $currentOfficeId;
                }
                return $requestedOfficeId;
            }

            abort_unless($requestedPosition <= $currentPosition, 422, 'No se puede retroceder a una etapa posterior.');
            if ($requestedPosition === $currentPosition) {
                return $stageIds[$currentPosition - 1] ?? $currentOfficeId;
            }
            return $requestedOfficeId;
        }

        /** Return the stage sequence stored on the expediente. */
        private function orderedStageIds(Expediente $file): array
        {
            return FileRelStage::query()
                ->where('documentary_file_id', $file->id)
                ->orderBy('id')
                ->pluck('documentary_office_id')
                ->map(static fn ($id) => (int) $id)
                ->all();
        }

        /** Validate every attachment before changing the expediente or its stage records. */
        private function validatedStageFiles(Request $request): array
        {
            $files = $request->file('file', []);
            if ($files instanceof UploadedFile) {
                $files = [$files];
            }
            if (!is_array($files)) {
                return [];
            }

            foreach ($files as $file) {
                abort_unless($file instanceof UploadedFile && $file->isValid(), 422, 'El archivo adjunto no se pudo cargar.');
                if ($file->getSize() > 10 * 1024 * 1024) {
                    throw ValidationException::withMessages(['file' => 'El archivo no puede superar 10 MB.']);
                }
                $extension = strtolower($file->getClientOriginalExtension());
                $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME) . ($extension !== '' ? '.' . $extension : '');
                $allowedImageTypes = ['image/jpg', 'image/jpeg', 'image/png', 'image/gif', 'image/svg', 'image/webp'];
                $isImage = UploadFileHelper::getIsImage($file->getPathName(), $allowedImageTypes);
                try {
                    UploadFileHelper::checkIfValidFile(
                        $name,
                        $file->getPathName(),
                        $isImage,
                        'jpg,jpeg,png,gif,svg,webp,docx,pdf,xlsx',
                        ['image/jpg', 'image/jpeg', 'image/png', 'image/gif', 'image/svg+xml', 'image/webp', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']
                    );
                } catch (\Exception $exception) {
                    throw ValidationException::withMessages(['file' => $exception->getMessage()]);
                }
            }

            return $files;
        }

        /**
         * Persist stage guide numbers without duplicating legacy rows whose
         * empty origin was stored as either NULL or an empty string.
         */
        private function persistGuideNumbers(Expediente $office, array $guides): void
        {
            foreach ($guides as $guide) {
                $record = DocumentaryGuidesNumber::query()
                    ->where('doc_file_id', $office->id)
                    ->where('doc_office_id', $office->documentary_office_id)
                    ->where('guide', $guide['guide'])
                    ->where(function ($query) use ($guide) {
                        if ($guide['origin'] === null) {
                            $query->whereNull('origin')->orWhere('origin', '');
                            return;
                        }

                        $query->where('origin', $guide['origin']);
                    })
                    ->first();

                if (!$record) {
                    $record = new DocumentaryGuidesNumber();
                    $record->doc_file_id = $office->id;
                    $record->doc_office_id = $office->documentary_office_id;
                    $record->origin = $guide['origin'];
                    $record->guide = $guide['guide'];
                }

                $record->push();
            }
        }

        /**
         * @param Request                  $request
         * @param                          $fileId
         *
         * @return JsonResponse
         * @deprecated  No se utiliza
         */
        public function addOffice(Request $request, $fileId)
        {
            request()->validate([
                'documentary_office_id' => 'required|numeric',
                'documentary_action_id' => 'required|numeric',
                'observation' => 'max:300',
            ]);

            $file = Expediente::findOrFail($fileId);

            $files = $this->getRecords($request)
                ->get()
                ->transform(function ($row) {
                    /** @var Expediente $row */
                    return $row->getCollectionData();
                });

            return response()->json([
                // 'data'    => $office,
                'files' => $files,
                'message' => 'Expediente guardada de forma correcta.',
                'succes' => true,
            ], 200);
        }

        /**
         * @param Request                  $request
         * @param                          $id
         *
         * @return JsonResponse
         */
        public function update(Request $request, $id)
        {
            return DB::connection('tenant')->transaction(function () use ($request, $id) {
                $file = Expediente::query()->lockForUpdate()->findOrFail($id);
                DocumentaryFileAccess::authorize($request, $file, (int) $file->documentary_office_id);
                if ((int) $request->documentary_process_id !== (int) $file->documentary_process_id
                    && ($file->offices()->exists() || $file->documentary_guide_number()->exists())) {
                    throw ValidationException::withMessages([
                        'documentary_process_id' => 'No se puede cambiar el trámite de un expediente que ya tiene etapas o seguimientos.',
                    ]);
                }
                $file = $this->saveExpediente($request, $file);
                return response()->json([
                    'data' => $file,
                    'message' => 'Expediente actualizada de forma correcta.',
                    'succes' => true,
                ], 200);
            });
        }

        /**
         * @param $id
         *
         * @return JsonResponse
         */
        public function destroy($id)
        {
            $file = Expediente::findOrFail($id);
            DocumentaryFileAccess::authorize(request(), $file, (int) $file->documentary_office_id);
            try {
                $file->delete();

                return response()->json([
                    'data' => null,
                    'message' => 'Expediente eliminada de forma correcta.',
                    'succes' => true,
                ], 200);
            } catch (Throwable $th) {
                return response()->json([
                    'success' => false,
                    'data' => 'Ocurrió un error al procesar su petición. Detalles: ' . $th->getMessage(),
                ], 500);
            }
        }

        /**
         * @param Request $request
         * @param         $id
         *
         * @return JsonResponse
         */
        public function archive(Request $request, $id)
        {
            $file = Expediente::findOrFail($id);
            DocumentaryFileAccess::authorize($request, $file, (int) $file->documentary_office_id);
            try {
                $reason = $request->reason;
                if(!empty($reason)){
                    $file->setObservation($reason);
                }
                 $file->setArchive(true)->push();
                return response()->json([
                    'data' => null,
                    'message' => 'Expediente archivado de forma correcta.',
                    'succes' => true,
                ], 200);
            } catch (Throwable $th) {
                return response()->json([
                    'success' => false,
                    'data' => 'Ocurrió un error al procesar su petición. Detalles: ' . $th->getMessage(),
                ], 500);
            }
        }
        /**
         * @param $id
         *
         * @return JsonResponse
         */
        public function complete($id)
        {
            $file = Expediente::findOrFail($id);
            DocumentaryFileAccess::authorize(request(), $file, (int) $file->documentary_office_id);
            try {
                $file->setComplete(true)->push();
                return response()->json([
                    'data' => null,
                    'message' => 'Expediente finalizado de forma correcta.',
                    'succes' => true,
                ], 200);
            } catch (Throwable $th) {
                return response()->json([
                    'success' => false,
                    'data' => 'Ocurrió un error al procesar su petición. Detalles: ' . $th->getMessage(),
                ], 500);
            }
        }
        /**
         * @param $id
         *
         * @return JsonResponse
         */
        public function reactive($id)
        {
            $file = Expediente::findOrFail($id);
            DocumentaryFileAccess::authorize(request(), $file, (int) $file->documentary_office_id);
            try {
                $file->setArchive(false)->push();
                return response()->json([
                    'data' => null,
                    'message' => 'Expediente reactivado de forma correcta.',
                    'succes' => true,
                ], 200);
            } catch (Throwable $th) {
                return response()->json([
                    'success' => false,
                    'data' => 'Ocurrió un error al procesar su petición. Detalles: ' . $th->getMessage(),
                ], 500);
            }
        }

        private function windowSellers(User $actor)
        {
            return User::withoutEagerLoads()->where('establishment_id', $actor->establishment_id)
                ->where('active', true)->where('locked', false)
                ->where(fn ($q) => $q->where('type', 'seller')->orWhere('id', $actor->id));
        }

        private function createInWindow(DocumentarySimplifyRequest $request)
        {
            $actor = $request->user('web');
            abort_if($request->hasAny(['establishment_id', 'user_id', 'session_user_id', 'attached_file'])
                || $request->allFiles() || $request->filled('id'), 403);
            $input = $request->validate([
                'person_id' => 'required|integer|min:1', 'documentary_process_id' => 'required|integer|min:1',
                'invoice' => 'required|string|max:100', 'date_register' => 'required|date_format:Y-m-d',
                'time_register' => 'required|date_format:H:i:s,G:i:s', 'guides' => 'required|array|min:1|max:100',
                'guides.*.id' => 'prohibited', 'guides.*.doc_file_id' => 'prohibited',
                'guides.*.guide' => 'required|string|max:100|distinct',
                'guides.*.user_id' => 'required|integer|min:1', 'guides.*.doc_office_id' => 'required|integer|min:1',
                'guides.*.documentary_guides_number_status_id' => 'required|integer|min:1',
                'guides.*.total_day' => 'required|integer|min:0|max:3650',
                'guides.*.by_day' => 'required|boolean', 'guides.*.date_take' => 'required|date_format:Y-m-d H:i:s,Y-m-d H:i',
                'guides.*.observation' => 'nullable|string|max:2000',
                'requirements_id' => 'sometimes|array', 'requirements_id.*' => 'integer|min:1|distinct',
            ]);
            return \Illuminate\Support\Facades\DB::connection('tenant')->transaction(function () use ($input, $actor) {
                $process = Tramite::where('active', true)->lockForUpdate()->findOrFail($input['documentary_process_id']);
                $person = Person::whereIsEnabled()->findOrFail($input['person_id']);
                $requirements = $input['requirements_id'] ?? [];
                $allowed = $process->documentary_processes_rel_reqs_where_doc_process()->pluck('doc_files_requirements_id')->all();
                abort_if(array_diff($requirements, $allowed), 422);
                $file = new Expediente([
                    'invoice' => $input['invoice'], 'person_id' => $person->id, 'documentary_process_id' => $process->id,
                    'year' => substr($input['date_register'], 0, 4), 'date_register' => $input['date_register'],
                    'time_register' => $input['time_register'], 'is_simplify' => true, 'user_id' => $actor->id,
                    'establishment_id' => $actor->establishment_id,
                ]);
                $file->setRequirements($requirements);
                $file->saveOrFail();
                // Reuse the configured stages without forwarding client-supplied paths or ownership.
                $this->saveExpediente(new Request([
                    'person_id' => $person->id, 'person' => (array) $file->sender, 'documentary_process_id' => $process->id,
                    'year' => $file->year, 'invoice' => $file->invoice, 'date_register' => $input['date_register'],
                    'time_register' => $input['time_register'], 'is_simplify' => true,
                ]), $file);
                foreach ($input['guides'] as $row) {
                    $office = Stage::where('active', true)->findOrFail($row['doc_office_id']);
                    abort_unless($actor->type === 'admin' || UserRelStages::where('user_id', $actor->id)
                        ->where('documentary_office_id', $office->id)->where('active', 1)->exists(), 403);
                    abort_unless($this->windowSellers($actor)->whereKey($row['user_id'])->exists(), 403);
                    $status = DocumentaryGuidesNumberStatus::findOrFail($row['documentary_guides_number_status_id']);
                    $dates = $this->calculateEndDays(new Request($row));
                    $guide = new DocumentaryGuidesNumber(\Illuminate\Support\Arr::only($row, [
                        'guide', 'user_id', 'doc_office_id', 'documentary_guides_number_status_id', 'date_take', 'total_day', 'observation',
                    ]));
                    $guide->doc_file_id = $file->id;
                    $guide->date_end = $dates['date_end'];
                    $guide->saveOrFail();
                }
                $file->documentary_office_id = $office->id;
                $file->documentary_guides_number_status_id = $status->id;
                $file->date_end = $guide->date_end;
                $file->saveOrFail();
                return response()->json(['success' => true, 'message' => 'Expediente guardado.', 'data' => ['id' => $file->id]]);
            });
        }

        public function tables()
        {
            $documentTypes = DocumentaryDocument::orderBy('name')
                ->whereActive(true)
                ->get()
                ->transform(function ($row) {
                    return $row->getCollectionData();
                });

            $holiday = $this->holidays;
            $processes = Tramite::orderBy('name')
               // ->whereActive(true)
                ->get()
                ->transform(function ($row) use ($holiday) {
                    return $row->getCollectionData($holiday);
                });

            $actions = DocumentaryAction::orderBy('name')
                // ->whereActive(true)
                ->get()
                ->transform(function ($row) {
                    return $row->getCollectionData();
                });

            $customers = Person::with('addresses')
                ->whereIsEnabled()
                ->orderBy('name')
                ->take(20)
                ->get()
                ->transform(function ($row) {
                    return $row->getCollectionData();
                });

            $offices = Stage::orderBy('id')
                // ->whereActive(true)
                ->get()
                ->transform(function (Stage $row) {
                    return $row->getCollectionData();
                });
            $sellers = $this->windowSellers(auth('web')->user())
                ->get(['id', 'name'])
                ->map->only(['id', 'name']);

            return response()->json([
                'success' => true,
                'message' => 'Información procesada de forma correcta',
                'data' => [
                    'document_types' => $documentTypes,
                    'processes' => $processes,
                    'customers' => $customers,
                    'offices' => $offices,
                    'actions' => $actions,
                    'sellers' => $sellers,
                ],
            ], 200);
        }

        /**
         * @return JsonResponse
         */
        public function create()
        {
            $lastId = Expediente::count();

            return response()->json([
                'success' => true,
                'message' => 'Información procesada de forma correcta',
                'data' => [
                    'next_id' => $lastId + 1,
                    'current_year' => date('Y'),
                ],
            ], 200);
        }

        /**
         * @return JsonResponse
         */
        public function getDocumentNumber()
        {
            request()->validate([
                'document_id' => 'required|numeric',
            ]);

            $countForDocumentType = Expediente::where('documentary_document_id', request('document_id'))
                ->count();

            return response()->json([
                'success' => true,
                'message' => 'Información procesada de forma correcta',
                'data' => [
                    'number' => $countForDocumentType + 1,
                ],
            ], 200);
        }

        public function excel(Request $request)
        {
            $record = $this->getRecords($request)->get()
                ->transform(function (Expediente $row) {
                    return $row->getCollectionData();
                });

            $excel = new TramiteExport();
            $company = Company::first();
            $establishment = auth()->user()->establishment;
            $excel->setRecords($record)->setCompany($company)->setEstablishment($establishment);
             // return $excel->view();
            return $excel->download('Reporte_Tramites_' . Carbon::now() . '.xlsx');

        }


        public function pdf(Request $request)
        {

            $company = Company::first();
            $establishment = auth()->user()->establishment;
            $records = $this->getRecords($request)->get()
                ->transform(function ($row) {
                    /** @var Expediente $row */
                    return $row->getCollectionData();
                });

            /*
            return view('documentaryprocedure::exports.report_excel',
                compact('records', 'company', 'establishment'));
            */

            /** @var \Barryvdh\DomPDF\PDF  $pdf */
            $pdf = PDF::loadView('documentaryprocedure::exports.report_excel',
                compact('records', 'company', 'establishment'))
                ->setPaper('a4', 'landscape');;



            $filename = 'Reporte_Tramie_' . date('YmdHis');

            return $pdf->stream($filename . '.pdf');
        }


        public function pdfIndividual(Expediente $id)
        {

            DocumentaryFileAccess::authorize(request(), $id, (int) $id->documentary_office_id);

            $company = Company::first();
            $establishment = auth()->user()->establishment;
            $records = $id->getCollectionData();

            $view = 'documentaryprocedure::exports.report_detailed_excel';

             // return view($view, compact('records', 'company', 'establishment'));


            /** @var \Barryvdh\DomPDF\PDF  $pdf */
            $pdf = PDF::loadView($view,
                compact('records', 'company', 'establishment'))
                ;;



            $filename = 'Reporte_Tramie_' . date('YmdHis');

            return $pdf->stream($filename . '.pdf');
        }

        public function uploadFile(Request  $request){

            $request->validate([
                'stage_id' => ['required', 'integer', 'min:1'],
                'file' => ['required', 'file', 'max:10240'],
            ]);
            $stage = DocumentaryGuidesNumber::query()->findOrFail((int) $request->stage_id);
            $documentaryFile = Expediente::query()->findOrFail((int) $stage->doc_file_id);
            DocumentaryFileAccess::authorize($request, $documentaryFile, (int) $stage->doc_office_id);
            $resp = $request->all();
            $resp['success'] = false;
            $resp['message'] = '';
            $resp['withStage'] = 1;
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                // foreach ($request->file as $file) {
                /** @var UploadedFile $file */
                $data = [
                    'user_id' => auth()->user()->id,
                    'documentary_file_id' => $documentaryFile->id,
                    'documentary_office_id' => $stage->doc_office_id,
                    'documentary_guides_number_id' => $stage->id,
                    'attached_file' => $this->storeFile($file),
                ];
                $resp = array_merge_recursive($resp, $data);
                $newFile = new FilesFolder($data);
                $newFile->push();
                $resp['files'] = $newFile;
                $resp['message'] = 'Se ha cargado exitosamente';
                // }

            }
            return $resp;
        }

        public function stageFiles($id): JsonResponse
        {
            $stage = DocumentaryGuidesNumber::query()->findOrFail($id);
            $documentaryFile = Expediente::query()->findOrFail((int) $stage->doc_file_id);
            DocumentaryFileAccess::authorize(request(), $documentaryFile, (int) $stage->doc_office_id);

            $files = FilesFolder::query()
                ->where('documentary_guides_number_id', $stage->id)
                ->where(function ($query) use ($documentaryFile) {
                    $query->where('documentary_file_id', $documentaryFile->id)->orWhere('documentary_file_id', 0);
                })
                ->where(function ($query) use ($stage) {
                    $query->where('documentary_office_id', $stage->doc_office_id)->orWhere('documentary_office_id', 0);
                })
                ->orderBy('id')
                ->get()
                ->map(function (FilesFolder $file) {
                    $name = $file->getPublicName();
                    $url = $file->getPublicUrl();
                    return [
                        'id' => $file->id,
                        'name' => $name,
                        'url' => $url,
                        'public_name' => $name,
                        'public_url' => $url,
                    ];
                })
                ->values();

            return response()->json(['data' => $files]);
        }


        public function removeGuide($id)
        {
            $guide = DocumentaryGuidesNumber::query()->findOrFail($id);
            $file = Expediente::query()->findOrFail((int) $guide->doc_file_id);
            DocumentaryFileAccess::authorize(request(), $file, (int) $guide->doc_office_id);
            $guide->delete();
            return [
                'message'=>'Borrado existoso'
            ];
        }

        public function addStage(Request $request){
            $name = $request->name;
            if(!empty($name)){
                $name = trim($name);
                $stage = Stage::firstOrNew(['name'=>$name]);
                $stage->push();
                return [
                    'success'=>true,
                    'data'=>$stage->getCollectionData(),
                    'message'=>'Se ha creado existosamente'
                ];;
            }
            return [
                'data'=>null,
                'message'=>'No se pudo guardar'
            ];;

        }
        public function addStatus(Request $request){
            $name = $request->name;
            if(!empty($name)){
                $name = trim($name);
                $stage = DocumentaryGuidesNumberStatus::firstOrNew(['name'=>$name]);
                $stage->push();

                return [
                    'success'=>true,
                    'data'=>$stage->toArray(),
                    'message'=>'Se ha creado existosamente'
                ];;
            }
            return [
                'data'=>null,
                'message'=>'No se pudo guardar'
            ];;

        }
        public function updateStatus(Request $request,  $id){
            $request->validate(['status' => 'required|integer|min:1|exists:tenant.documentary_guides_number_status,id']);
            $guide = DocumentaryGuidesNumber::query()->findOrFail($id);
            $file = Expediente::query()->findOrFail((int) $guide->doc_file_id);
            DocumentaryFileAccess::authorize($request, $file, (int) $guide->doc_office_id);
            $guide->documentary_guides_number_status_id = (int) $request->status;
            $guide->push();
            return [
                'message'=>'Se ha actualizado correctamente',
                'data'=> $guide->toArray(),
            ];

        }

        public function calculateEndDays(Request $request){
            $request->validate([
                'total_day' => 'nullable|integer|min:0|max:3650',
                'date_take' => 'nullable|date_format:Y-m-d H:i:s,Y-m-d H:i',
            ]);

            $date = $request->date_take ?? Carbon::now()->format('Y-m-d H:i');
            $totalDays = (!$request->has('total_day'))?1:(int)$request->total_day;
            $byDay =  ($request->has('by_day'))?$request->by_day:true;

            try {
                $date = Carbon::createFromFormat('Y-m-d H:i:s',$date);
            }catch (InvalidArgumentException $e){
                $date = Carbon::createFromFormat('Y-m-d H:i',$date);
            }



            $currentDay = 0;
            $days = [];
            while ($currentDay < $totalDays) {
                $date->addDay();
                $notWork = in_array($date->format('d-m-Y'), $this->holidays);
                if ($date->isWeekend()) {
                    $days["($currentDay/$totalDays) ".$date->format('d-m-Y') . " FIN"] = "Fin de semana " . $date->format('Y-m-d');
                    if($currentDay == 0) $currentDay = -1;// si lo inicia fin de semana, se contabiliza el ingreso el lunes siguiente
                } elseif ($notWork) {
                    if ($byDay == false) {
                        // dias normales
                        ++$currentDay;
                    }
                    $days["($currentDay/$totalDays) ".$date->format('d-m-Y') . " FER"] = 'Feriado ' . $date->format('Y-m-d');
                } else {
                    ++$currentDay;
                    $days["($currentDay/$totalDays) ".$date->format('d-m-Y') . " NOR"] = 'Normal ' . $date->format('Y-m-d');
                }

                // $date = $date->addDay();
            }
            return [
                'date_end'=>$date->format('Y-m-d H:i:s'),
                'total_day'=>$totalDays,
                'current_day'=>$currentDay,
                'byDay'=>$byDay,
                'days'=>$days,
                'date_take'=>$request->date_take,
                'holidays'=>$this->holidays,
            ];
        }

        public function searchCustomerById(Person $id )
        {
            $customers = collect([$id->getCollectionData()]);
            return compact('customers');
        }
    }
