<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CertificateQzTrayController extends Controller
{
    private const CERTIFICATE = 'certificates/qztray/digital-certificate.txt';
    private const KEY = 'certificates/qztray/private-key.pem';

    public function record(Request $request)
    {
        $this->authorizeAdmin($request);
        $disk = Storage::disk('tenant');

        return ['record' => [[
            'digital_certificate_qztray' => $disk->exists(self::CERTIFICATE) ? basename(self::CERTIFICATE) : null,
            'private_certificate_qztray' => $disk->exists(self::KEY) ? basename(self::KEY) : null,
        ]]];
    }

    public function uploadFileQzTray(Request $request)
    {
        $this->authorizeAdmin($request);
        $request->validate([
            'digital_qztray' => 'required_without:private_qztray|prohibits:private_qztray|file|max:64',
            'private_qztray' => 'required_without:digital_qztray|file|max:64',
        ]);

        $isCertificate = $request->hasFile('digital_qztray');
        $field = $isCertificate ? 'digital_qztray' : 'private_qztray';
        $path = $isCertificate ? self::CERTIFICATE : self::KEY;
        $contents = $request->file($field)->get();
        $valid = $isCertificate ? $this->validCertificate($contents) : $this->privateKey($contents);
        abort_unless($valid, 422, 'Cargue un certificado X.509 vigente o una clave RSA PEM sin contraseña, según el campo.');
        abort_unless(Storage::disk('tenant')->put($path, $contents, 'private'), 500, 'No se pudo guardar el archivo de QZ Tray.');

        return ['success' => true, 'type' => $field, 'name' => basename($path), 'message' => 'Archivo guardado.'];
    }

    public function destroy(Request $request)
    {
        $this->authorizeAdmin($request);
        abort_unless(Storage::disk('tenant')->delete([self::CERTIFICATE, self::KEY]), 500, 'No se pudieron eliminar los archivos de QZ Tray.');

        return ['success' => true, 'message' => 'Archivos de QZ Tray eliminados.'];
    }

    public function digital()
    {
        $disk = Storage::disk('tenant');
        abort_unless($disk->exists(self::CERTIFICATE), 404, 'Cargue el certificado de QZ Tray en la configuración de la empresa.');

        return response($disk->get(self::CERTIFICATE), 200, [
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function sign(Request $request)
    {
        abort_unless($request->user() instanceof User, 403);
        $validated = $request->validate(['message' => 'required|string|max:8388608']);
        $message = $validated['message'];
        $job = json_decode($message, true, 16);
        $decoded = json_decode($message, false, 16);
        $canonical = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        abort_unless(is_array($job) && ($decoded->params ?? null) instanceof \stdClass && $message === $canonical && $this->isAllowedMessage($job), 422, 'La firma solo admite listar impresoras o imprimir un ticket PDF.');

        $disk = Storage::disk('tenant');
        abort_unless($disk->exists(self::CERTIFICATE) && $disk->exists(self::KEY), 422, 'Cargue el certificado y la clave privada de QZ Tray.');
        $certificate = $disk->get(self::CERTIFICATE);
        $key = $this->privateKey($disk->get(self::KEY));
        abort_unless($key && $this->validCertificate($certificate) && openssl_x509_check_private_key($certificate, $key), 422, 'El certificado y la clave de QZ Tray deben corresponder y estar vigentes.');
        abort_unless(openssl_sign(hash('sha256', $message), $signature, $key, OPENSSL_ALGO_SHA512), 500, 'No se pudo firmar el ticket.');

        return response()->json(['signature' => base64_encode($signature)])->header('Cache-Control', 'no-store');
    }

    private function isAllowedMessage(array $job): bool
    {
        $timestamp = $job['timestamp'] ?? null;
        if (array_diff(array_keys($job), ['call', 'params', 'timestamp'])
            || !is_int($timestamp) || abs($timestamp - (int) (microtime(true) * 1000)) > 60000) {
            return false;
        }

        $params = $job['params'] ?? null;
        if (($job['call'] ?? null) === 'printers.find') {
            return $params === [];
        }
        if (($job['call'] ?? null) !== 'print' || !is_array($params)
            || array_diff(array_keys($params), ['printer', 'options', 'data'])) {
            return false;
        }

        $printer = $params['printer'] ?? null;
        $options = $params['options'] ?? null;
        $data = $params['data'] ?? null;
        if (!is_array($printer) || array_keys($printer) !== ['name'] || !is_string($printer['name'])
            || !preg_match('/^[^\x00-\x1F\x7F]{1,128}$/u', $printer['name'])
            || !is_array($options)
            || !is_array($data) || !is_array($data[0] ?? null)) {
            return false;
        }

        // Only this fixed raster profile may append the 9 mm paper feed.
        $roccia = $printer['name'] === 'Roccia58' && array_keys($data) === [0, 1]
            && $data[1] === ['type' => 'raw', 'format' => 'command', 'flavor' => 'base64', 'data' => 'G0pI'];
        if (!$roccia && array_keys($data) !== [0]) {
            return false;
        }

        $item = $data[0];
        if (($item['format'] ?? null) !== 'pdf' || ($item['flavor'] ?? null) !== 'base64'
            || !is_string($item['data'] ?? null)) {
            return false;
        }

        $type = $item['type'] ?? null;
        if ($roccia) {
            $raster = ['language' => 'ESCPOS', 'imageEncoding' => 'gs_v_0', 'pageWidth' => 384];
            if ($type !== 'raw' || array_diff(array_keys($item), ['type', 'format', 'flavor', 'data', 'options'])
                || !$this->validPrintOptions($options, 203)
                || !in_array($item['options'] ?? null, [
                    $raster,
                    $raster + ['quantization' => 'luma', 'threshold' => 160],
                ], true)) {
                return false;
            }
        } elseif ($type === 'pixel') {
            if (array_diff(array_keys($item), ['type', 'format', 'flavor', 'data'])
                || !$this->validPrintOptions($options, 0, $printer['name'])) {
                return false;
            }
        } elseif ($type === 'raw') {
            if (array_diff(array_keys($item), ['type', 'format', 'flavor', 'data', 'options'])
                || !$this->validPrintOptions($options, 203)
                || !in_array($item['options'] ?? null, [
                    ['language' => 'ESCPOS'],
                    ['language' => 'ESCPOS', 'pageWidth' => 320],
                ], true)) {
                return false;
            }
        } else {
            return false;
        }

        $pdf = base64_decode($item['data'], true);

        return $pdf !== false && str_starts_with($pdf, '%PDF-');
    }

    private function validPrintOptions(array $options, int $density, ?string $printer = null): bool
    {
        $allowed = [
            'bounds' => null, 'colorType' => 'color', 'copies' => 1, 'density' => $density,
            'duplex' => false, 'fallbackDensity' => null, 'interpolation' => 'bicubic',
            'jobName' => 'Ticket SAB', 'legacy' => false, 'margins' => 0,
            'orientation' => null, 'paperThickness' => null, 'printerTray' => null,
            'rasterize' => false, 'rotation' => 0, 'scaleContent' => true,
            'size' => null, 'units' => 'in', 'forceRaw' => false, 'encoding' => null, 'spool' => null,
        ];

        if ($printer === 'Roccia58-PDF' && ($options['units'] ?? null) === 'mm') {
            $allowed['units'] = 'mm';
            $allowed['margins'] = ['left' => 5, 'right' => 5, 'top' => 0, 'bottom' => 0];
            if (($options['margins'] ?? null) !== $allowed['margins']) {
                return false;
            }
        }

        foreach ($options as $name => $value) {
            if (!array_key_exists($name, $allowed) || $allowed[$name] !== $value) {
                return false;
            }
        }

        return ($options['copies'] ?? null) === 1 && ($options['density'] ?? null) === $density;
    }

    private function validCertificate(string $pem): bool
    {
        if (!preg_match('/^\s*(?:-----BEGIN CERTIFICATE-----[\r\nA-Za-z0-9+\/=]+-----END CERTIFICATE-----\s*)+$/D', $pem)) {
            return false;
        }

        $certificate = openssl_x509_parse($pem);

        return $certificate && $certificate['validFrom_time_t'] <= time() && $certificate['validTo_time_t'] > time();
    }

    private function privateKey(string $pem): \OpenSSLAsymmetricKey|false
    {
        if (!preg_match('/^\s*-----BEGIN (RSA )?PRIVATE KEY-----/', $pem)) {
            return false;
        }

        $key = openssl_pkey_get_private($pem, '');
        $details = $key ? openssl_pkey_get_details($key) : false;

        return $details && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048 ? $key : false;
    }

    private function authorizeAdmin(Request $request): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->type === 'admin', 403);
    }
}
