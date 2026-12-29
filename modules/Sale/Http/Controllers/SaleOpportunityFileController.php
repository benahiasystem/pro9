<?php

namespace Modules\Sale\Http\Controllers;

use App\Http\Controllers\SearchItemController;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Item;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Str;
use Modules\Sale\Models\SaleOpportunityFile;
use Illuminate\Support\Facades\Storage;
use Modules\Finance\Helpers\UploadFileHelper;

class SaleOpportunityFileController extends Controller
{

    public function saveFiles($sale_opportunity, $files)
    {

        foreach ($files as $row) {

            $file = isset($row['response']['data']) ? $row['response']['data'] : null;

            if($file){

                $temp_path = $file['temp_path'];

                $file_name_old = $file['filename'];
                $extension = strtolower(pathinfo($file_name_old, PATHINFO_EXTENSION));
                $file_name = Str::slug(pathinfo($file_name_old, PATHINFO_FILENAME)).'-'.$sale_opportunity->id.'.'.$extension;

                // validaciones archivos
                $allowed_file_types_images = ['image/jpg', 'image/jpeg', 'image/png', 'image/gif', 'image/svg', 'image/webp'];
                $is_image = UploadFileHelper::getIsImage($temp_path, $allowed_file_types_images);

                $allowed_file_types = ['image/jpg', 'image/jpeg', 'image/png', 'image/gif', 'image/svg', 'image/webp', 'application/pdf'];
                UploadFileHelper::checkIfValidFile($file_name, $temp_path, $is_image, 'jpg,jpeg,png,gif,svg,webp,pdf', $allowed_file_types);
                // validaciones archivos
                
                $file_content = file_get_contents($temp_path);
                Storage::disk('tenant')->put('sale_opportunity_files'.DIRECTORY_SEPARATOR.$file_name, $file_content);

            }else{

                $file_name = $row['filename'];

            }


            $sale_opportunity->files()->create([
                'filename' => $file_name
            ]);

        }

    }

    public function uploadFile(Request $request)
    {

        $validate_upload = UploadFileHelper::validateUploadFile($request, 'file', 'jpg,jpeg,png,gif,svg,webp,pdf', false);

        if(!$validate_upload['success']){
            return $validate_upload;
        }

        if ($request->hasFile('file')) {
            $new_request = [
                'file' => $request->file('file'),
                'type' => $request->input('type'),
            ];

            return $this->upload_file($new_request);
        }
        return [
            'success' => false,
            'message' =>  'No es un archivo',
        ];
    }


    function upload_file($request)
    {
        $file = $request['file'];
        $type = $request['type'];

        $temp = tempnam(sys_get_temp_dir(), $type);
        file_put_contents($temp, file_get_contents($file));

        $mime = mime_content_type($temp);
        $data = file_get_contents($temp);

        return [
            'success' => true,
            'data' => [
                'filename' => $file->getClientOriginalName(),
                'temp_path' => $temp,
            ]
        ];

    }

    public function download($filename) {
        return Storage::disk('tenant')->download('sale_opportunity_files'.DIRECTORY_SEPARATOR.$filename);
    }

    /**
     * @param $id
     *
     * @return array
     */
    public function searchItemById($id)
    {
        $items =  SearchItemController::searchByIdToModal($id);
        return compact('items');

    }

    /**
     * @param Request $request
     *
     * @return array
     */
    public function searchItems(Request $request)
    {
        $items = \App\Http\Middleware\SabPwaWeb::requested($request)
            ? app(SaleOpportunityController::class)->table('items', $request->only(['input', 'search_by_barcode']))
            : SearchItemController::getNotServiceItemToModal($request);
        return compact('items');
    }
}
