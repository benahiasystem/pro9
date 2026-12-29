<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SabPwaWeb;
use App\Models\Tenant\Configuration;
use App\Services\System\LoginSvgSanitizer;
use App\Services\System\WebImageProcessor;
use Illuminate\Support\Facades\Storage;
use Modules\Finance\Helpers\UploadFileHelper;


class LoginConfigurationController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $config = Configuration::first();

        if (SabPwaWeb::requested(request())) {
            $user = (object) ['type' => $user->type];
            $config = (object) ['login' => $config->login];
            return view('tenant.login_page.index', [
                'user' => json_encode($user, JSON_THROW_ON_ERROR),
                'config' => json_encode($config, JSON_THROW_ON_ERROR),
            ]);
        }

        return view('tenant.login_page.index', compact('user', 'config'));
    }

    public function uploadBgImage()
    {
        request()->validate([
            'image' => 'required|mimes:jpeg,png,jpg,gif,svg,webp|max:2048'
        ]);

        $config = Configuration::first();
        if (request()->hasFile('image') && request()->file('image')->isValid()) {
            $file = request()->file('image');
            $name = SabPwaWeb::requested(request())
                ? $file->hashName()
                : time().'.'.$file->getClientOriginalExtension();
            $path = 'public/uploads/login';

            if (SabPwaWeb::requested(request()) && $file->getMimeType() === 'image/svg+xml') {
                $clean = app(LoginSvgSanitizer::class)->sanitize($file->get());
                abort_unless(Storage::put($path.'/'.$name, $clean), 500);
            } elseif (SabPwaWeb::requested(request()) && $file->getMimeType() === 'image/webp') {
                abort_unless(Storage::put($path.'/'.$name, app(WebImageProcessor::class)->encode($file)), 500);
            } else {
                UploadFileHelper::checkIfValidFile($name, $file->getPathName(), true);
                abort_unless($file->storeAs($path, $name), 500);
            }

            $loginConfig = $config->login ?? new \stdClass();
            $loginConfig->type = 'image';
            $loginConfig->image = asset('storage/uploads/login/' . $name);
            $config->login = $loginConfig;
            $config->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Información actualizada.',
        ], 200);
    }

    public function update()
    {
        request()->validate([
            'position_form' => 'required|in:left,right',
            'show_background_image' => 'sometimes|boolean',
            'show_logo_in_form' => 'boolean',
            'position_logo' => 'required|in:on-form,top-left,top-right,bottom-left,bottom-right,none',
            'padding_in_form' => 'boolean',
            'show_socials' => 'boolean',
            'facebook' => 'max:200',
            'twitter' => 'max:200',
            'instagram' => 'max:200',
            'linkedin' => 'max:200',
            'tiktok' => 'max:200',
        ]);

        $config = Configuration::first();
        $loginConfig = $config->login ?? new \stdClass();
        foreach(request()->all() as $key => $option) {
            $loginConfig->$key = $option;
        }
        $config->login = $loginConfig;
        $config->save();

        return response()->json([
            'success' => true,
            'message' => 'Información actualizada.',
        ], 200);
    }
}
