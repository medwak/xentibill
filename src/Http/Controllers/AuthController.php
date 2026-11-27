<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use InvalidArgumentException;
use Xentibill\Core\Auth;
use Xentibill\Core\Db;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Core\Session;
use Xentibill\Http\Controller;
use Xentibill\Services\TenantRegistration;

final class AuthController extends Controller
{
    public function home(Request $r): Response
    {
        return Response::redirect(Auth::check() ? '/dashboard' : '/login');
    }

    public function loginForm(Request $r): Response
    {
        return $this->view('auth/login', ['error' => null, 'email' => ''], 'blank');
    }

    public function login(Request $r): Response
    {
        $email = $r->str('email');
        // Basic brute-force brake: 10 failures per email per 15 minutes.
        $key = 'login_fail_' . md5(strtolower($email));
        $fails = array_filter((array) Session::get($key, []), static fn ($t) => $t > time() - 900);
        if (count($fails) >= 10) {
            return $this->view('auth/login', ['error' => 'Too many attempts. Try again in 15 minutes.', 'email' => $email], 'blank', 429);
        }
        if (!Auth::attempt($email, $r->str('password'))) {
            $fails[] = time();
            Session::put($key, $fails);
            return $this->view('auth/login', ['error' => 'Wrong email or password.', 'email' => $email], 'blank', 422);
        }
        Session::forget($key);
        return Response::redirect('/dashboard');
    }

    public function logout(Request $r): Response
    {
        Auth::logout();
        return Response::redirect('/login');
    }

    public function registerForm(Request $r): Response
    {
        return $this->view('auth/register', ['error' => null, 'old' => []], 'blank');
    }

    public function register(Request $r): Response
    {
        try {
            $tenantId = (new TenantRegistration())->register(
                $r->str('isp_name'),
                $r->str('name'),
                $r->str('email'),
                $r->str('password'),
                $r->str('phone')
            );
        } catch (InvalidArgumentException $e) {
            return $this->view('auth/register', ['error' => $e->getMessage(), 'old' => $r->post], 'blank', 422);
        }
        $userId = (int) Db::get()->value("SELECT id FROM users WHERE tenant_id = :t AND role = 'owner'", ['t' => $tenantId]);
        Auth::login($userId);
        return $this->back('/dashboard', 'Welcome! Next: add your M-Pesa details in Settings, then add your first router.');
    }
}
