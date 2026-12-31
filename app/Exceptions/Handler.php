<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Http\Client\Exception\HttpException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Illuminate\Http\Response;
use Throwable;


class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];


    /**
     * Report or log an exception.
     *
     * @param  Throwable $exception
     * @return void
     * @throws Throwable
     */
    public function report(Throwable $exception)
    {
        if ($this->container->bound('accounting.errors') && request()->is('api/accounting/v1', 'api/accounting/v1/*')) {
            $this->container->make('accounting.errors')->report($exception);
            return;
        }
        parent::report($exception);
    }


    /**
    * Render an exception into an HTTP response.
    *
    * @param \Illuminate\Http\Request $request
    * @param Throwable $exception
    * @return \Symfony\Component\HttpFoundation\Response
    *
    * @throws Throwable
    */
    public function render($request, Throwable $exception)
    {
        if ($request->is('api/v1', 'api/v1/*')) {
            if ($exception instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                return $exception->getResponse()->header('Cache-Control', 'private, no-store');
            }
            if ($exception instanceof \App\Services\Payments\CalculationChanged) {
                return $exception->response()->header('Cache-Control', 'private, no-store');
            }
            $status = match (true) {
                $exception instanceof AuthenticationException => 401,
                $exception instanceof AuthorizationException => 403,
                $exception instanceof ValidationException => 422,
                $exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException,
                $exception instanceof \Illuminate\Database\RecordNotFoundException => 404,
                $exception instanceof \Illuminate\Database\QueryException && in_array($exception->getCode(), ['23503','23505','40001','40P01'], true) => 409,
                $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };
            $code = [401=>'UNAUTHENTICATED',403=>'FORBIDDEN',404=>'NOT_FOUND',405=>'METHOD_NOT_ALLOWED',
                409=>'CONFLICT',410=>'EXPIRED',413=>'PAYLOAD_TOO_LARGE',415=>'UNSUPPORTED_MEDIA_TYPE',422=>'VALIDATION_ERROR',
                429=>'TOO_MANY_REQUESTS',503=>'UNAVAILABLE'][$status] ?? 'INTEGRATION_ERROR';
            $payload = ['success'=>false,'code'=>$code,'message'=>\Symfony\Component\HttpFoundation\Response::$statusTexts[$status] ?? 'Error'];
            if ($exception instanceof ValidationException) {
                $payload['errors'] = $exception->errors();
            }
            $headers = $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                ? $exception->getHeaders() : [];
            return response()->json($payload, $status, ['Cache-Control'=>'private, no-store'] + $headers);
        }

        if ($request->is('api/*') && $exception instanceof \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException) {
            return response()->json([
                'success' => false,
                'message' => 'Demasiadas solicitudes. Inténtalo de nuevo en unos segundos.',
            ], 429, $exception->getHeaders());
        }

        if ($request->is('sab-ui/*') || \App\Http\Middleware\SabPwaWeb::requested($request)) {
            if (\App\Http\Middleware\SabPwaWeb::requested($request)) {
                if ($exception instanceof ValidationException) {
                    return response()->json(['message' => $exception->getMessage(), 'errors' => $exception->errors()],
                        422, ['Cache-Control' => 'private, no-store']);
                }
                if ($exception instanceof \App\Services\Payments\CalculationChanged) {
                    return $exception->response()->header('Cache-Control', 'private, no-store');
                }
            }
            $status = match (true) {
                $exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException => 404,
                $exception instanceof AuthenticationException => 401,
                $exception instanceof AuthorizationException => 403,
                $exception instanceof \Illuminate\Session\TokenMismatchException => 419,
                $exception instanceof ValidationException => 422,
                $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };
            $payload = ['error' => $status];
            if ($exception instanceof ValidationException && $request->is('sab-ui/payment-method-types', 'sab-ui/payment-method-types/*', 'sab-ui/caja/*')) {
                $payload['errors'] = $exception->errors();
            }
            if ($status === 409 && $request->is('sab-ui/caja/*')) {
                $payload['message'] = $exception->getMessage();
            }
            return response()->json($payload, $status, ['Cache-Control' => 'private, no-store']);
        }

        if ($exception instanceof \App\Services\Payments\CalculationChanged) return $exception->response();
        if ($this->container->bound('accounting.errors') && $request->is('api/accounting/v1', 'api/accounting/v1/*')) {
            return $this->container->make('accounting.errors')->render($request, $exception);
        }
        // ######## INICIO API BCV ########
        if ($request->is('services/exchange/*', 'services/exchange_rate', 'services/exchange_rate/*',
            'services/search_exchange_rate', 'service/exchange/*', 'exchange_rate/ecommence/*')) {
            if ($exception instanceof ValidationException) {
                return response()->json(['success' => false, 'message' => 'No se puede obtener la tasa solicitada.',
                    'errors' => $exception->errors()], 422);
            }
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json(['success' => false, 'message' => $exception->getMessage()], $exception->getStatusCode());
            }
            if ($exception instanceof \Illuminate\Database\QueryException) {
                return response()->json(['success' => false, 'message' => 'No se pudo acceder a las tasas del tenant.'], 503);
            }
        }
        // ######## FIN API BCV ########
        if ($exception instanceof AuthenticationException)
        {
            if ($request->expectsJson())
            {
                return $this->errorResponse('No se encuentra autenticado', 401, $exception);
            }

            return redirect()->guest('login');
        }


        if($exception instanceof AuthorizationException)
        {
            if ($request->isMethod('GET') && !$request->is('api/*') && !$request->ajax()
                && !$request->expectsJson() && $request->prefers(['application/json', 'text/html']) === 'text/html') {
                return response()->view('errors.403', [], 403);
            }

            return $this->errorResponse('No posee permisos para ejecutar esta acción', 403, $exception);
        }


        if ($exception instanceof ValidationException)
        {
            return $this->convertValidationExceptionToResponse($exception, $request);
        }


        if ($exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException && $request->expectsJson()) {
            return response()->json(['success' => false, 'message' => 'Registro no encontrado.'], 404);
        }

        if($exception instanceof NotFoundHttpException)
        {
            if ($request->expectsJson())
            {
                return $this->errorResponse('No se encontró la URL especificada', 404, $exception);
            }

            return parent::render($request, $exception);
        }


        if($exception instanceof MethodNotAllowedHttpException)
        {
            if ($request->expectsJson())
            {
                return $this->errorResponse('El método especificado en la petición no es válido', 405, $exception);
            }

            return parent::render($request, $exception);
        }


        if (preg_match('/InventoryTrait.php/', $exception->getFile()))
        {
            return $this->errorResponse($exception->getMessage(), 405, $exception);
        }


        if (preg_match('/UploadFileHelper\.php/', $exception->getFile()))
        {
            return $this->errorResponse($exception->getMessage(), 422, $exception);
        }


        if($exception instanceof HttpException)
        {
            return $this->errorResponse('', '', $exception);
        }


        if(!$this->isFrontend($request))
        {
            return $this->errorResponse('', 500, $exception);
        }

        return parent::render($request, $exception);
    }


    /**
     *
     * @param  ValidationException $e
     * @param  $request
     * @return Response
     */
    protected function convertValidationExceptionToResponse(ValidationException $e, $request)
    {
        $errors = $e->validator->errors()->getMessages();

        if ($this->isFrontend($request))
        {
            return $request->ajax()? response()->json($errors, $e->status):redirect()
                ->back()
                ->withInput($request->input())
                ->withErrors($errors);
        }

        return $this->errorResponse($errors, $e->status, $e);
    }

    private function isFrontend(Request $request)
    {
        return $request->acceptsHtml() && $request->route() && collect($request->route()->middleware())->contains('web');
    }


    private function errorResponse($message, $code, $exception)
    {
        $message = ($message === '')?$exception->getMessage():$message;
        $code = ($code === '')?$exception->getCode():$code;

        $payload = [
            'success' => false,
            'message' => $message,
        ];

        if (config('app.debug'))
        {
            $payload['file'] = $exception->getFile();
            $payload['line'] = $exception->getLine();
        }

        return response()->json($payload, $code);
    }
}
