<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\TenantLoginView;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = '/dashboard';

    // protected $maxAttempts = 1;
    // protected $decayMinutes = 1;

    protected $maxAttempts = 3;
    protected $decayMinutes = 5;


    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }

    /**
     * Keep the browser on its current public origin after authentication.
     *
     * The tenant is resolved with the rewritten local Host, so an intended
     * URL saved by Laravel may contain local.sab.test. A relative Location
     * lets browsers accessing the application through ngrok retain the
     * public tunnel host.
     */
    protected function authenticated(Request $request, $user)
    {
        if (app()->environment('local') && $request->headers->has('x-forwarded-host')) {
            $request->session()->forget('url.intended');

            return new RedirectResponse('/dashboard');
        }
    }

    /**
     * Show the application's login form.
     *
     * @return \Illuminate\Http\Response
     */
    public function showLoginForm()
    {
        return view('tenant.auth.login', TenantLoginView::data());
    }
}
