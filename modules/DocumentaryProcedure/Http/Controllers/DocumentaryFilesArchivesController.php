<?php

    namespace Modules\DocumentaryProcedure\Http\Controllers;

    use Illuminate\Routing\Controller;
    use Illuminate\Support\Facades\Storage;
use Modules\DocumentaryProcedure\Models\DocumentaryFile;
    use Modules\DocumentaryProcedure\Models\DocumentaryFilesArchives;
use Modules\DocumentaryProcedure\Models\DocumentaryGuidesNumber;
use Modules\DocumentaryProcedure\Services\DocumentaryFileAccess;

    class DocumentaryFilesArchivesController extends Controller {

        /**
         * @param \Modules\DocumentaryProcedure\Models\DocumentaryFilesArchives $id
         *
         * @return \Symfony\Component\HttpFoundation\StreamedResponse
         */
        public function download(DocumentaryFilesArchives $id) {
            $this->authorizeAttachment($id);
            $e = Storage::exists($id->getAttachedFile());
            if ($e) {
                return Storage::download($id->getAttachedFile(), $id->getPublicName());

            }
            abort(404);

        }

        /**
         * @param \Modules\DocumentaryProcedure\Models\DocumentaryFilesArchives $id
         *
         * @return \Illuminate\Http\JsonResponse
         * @throws \Exception
         */
        public function destroy(DocumentaryFilesArchives $id) {
            $this->authorizeAttachment($id);
            $file = $id->getAttachedFile();
            $data = [
                'success' => false,
                'file' => $file,
            ];
            $e = Storage::exists($file);
            if ($e) {
                Storage::delete($file);
                $id->delete();
                $data['success'] = true;
                $data['message'] = 'El registro se ha borrado';
            } else {
                if($id != null) {
                    $id->delete();
                }
                $data['success'] = true;
                $data['message'] = "El archivo no existe";
            }

            return json_encode($data);
        }

        private function authorizeAttachment(DocumentaryFilesArchives $attachment): void
        {
            $guideId = (int) $attachment->documentary_guides_number_id;
            if ($guideId > 0) {
                $stage = DocumentaryGuidesNumber::query()->findOrFail($guideId);
                $documentaryFile = DocumentaryFile::query()->findOrFail((int) $stage->doc_file_id);
                if ((int) $attachment->documentary_file_id > 0) {
                    abort_unless((int) $attachment->documentary_file_id === (int) $documentaryFile->id, 404);
                }
                if ((int) $attachment->documentary_office_id > 0) {
                    abort_unless((int) $attachment->documentary_office_id === (int) $stage->doc_office_id, 404);
                }
                DocumentaryFileAccess::authorize(request(), $documentaryFile, (int) $stage->doc_office_id);
                return;
            }

            $documentaryFile = DocumentaryFile::query()->findOrFail((int) $attachment->documentary_file_id);
            $officeId = (int) $attachment->documentary_office_id ?: (int) $documentaryFile->documentary_office_id;
            DocumentaryFileAccess::authorize(request(), $documentaryFile, $officeId);
        }

    }
