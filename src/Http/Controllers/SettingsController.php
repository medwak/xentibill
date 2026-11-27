<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use RuntimeException;
use Xentibill\Core\Auth;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;
use Xentibill\Services\Payments\Daraja;
use Xentibill\Services\TenantSettings;

final class SettingsController extends Controller
{
    public function index(Request $r): Response
    {
        $tenant = $this->tenantId();
        $s = TenantSettings::get($tenant);
        $token = TenantSettings::callbackToken($tenant);
        $users = $this->db()->all('SELECT id, name, email, role, last_login_at FROM users WHERE tenant_id = :t ORDER BY id', ['t' => $tenant]);
        return $this->view('settings/index', [
            's' => $s,
            'users' => $users,
            'urls' => [
                'stk' => url("/callbacks/mpesa/stk/$tenant/$token"),
                'confirmation' => url("/callbacks/mpesa/c2b/confirmation/$tenant/$token"),
                'validation' => url("/callbacks/mpesa/c2b/validation/$tenant/$token"),
                'selfservice' => url('/pay/' . Auth::user()['tenant_slug']),
            ],
        ]);
    }

    public function save(Request $r): Response
    {
        $fields = ['mpesa_type', 'mpesa_shortcode', 'mpesa_till', 'mpesa_passkey', 'mpesa_consumer_key', 'mpesa_consumer_secret',
            'c2b_validate_accounts', 'sms_driver', 'sms_username', 'sms_api_key', 'sms_sender_id'];
        $values = [];
        foreach ($fields as $f) {
            $values[$f] = $r->str($f);
        }
        if (!in_array($values['mpesa_type'], ['paybill', 'till'], true)) {
            $values['mpesa_type'] = 'paybill';
        }
        if (!in_array($values['sms_driver'], ['log', 'africastalking'], true)) {
            $values['sms_driver'] = 'log';
        }
        TenantSettings::save($this->tenantId(), $values);
        Auth::audit('settings.update');
        return $this->back('/settings', 'Settings saved.');
    }

    public function registerC2b(Request $r): Response
    {
        $tenant = $this->tenantId();
        $token = TenantSettings::callbackToken($tenant);
        try {
            $res = (new Daraja(TenantSettings::get($tenant)))->registerC2bUrls(
                url("/callbacks/mpesa/c2b/confirmation/$tenant/$token"),
                url("/callbacks/mpesa/c2b/validation/$tenant/$token")
            );
        } catch (RuntimeException $e) {
            return $this->back('/settings', $e->getMessage(), 'error');
        }
        return $this->back('/settings', 'C2B URLs registered: ' . ($res['ResponseDescription'] ?? 'OK'));
    }

    public function addUser(Request $r): Response
    {
        $email = strtolower($r->str('email'));
        $role = $r->str('role');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ['admin', 'cashier', 'technician', 'support'], true) || strlen($r->str('password')) < 8) {
            return $this->back('/settings', 'Enter a valid email, role and a password of 8+ characters.', 'error');
        }
        if ($this->db()->value('SELECT 1 FROM users WHERE lower(email) = :e', ['e' => $email])) {
            return $this->back('/settings', 'That email is already in use.', 'error');
        }
        $id = $this->db()->insert('users', [
            'tenant_id' => $this->tenantId(),
            'name' => $r->str('name') ?: $email,
            'email' => $email,
            'password_hash' => password_hash($r->str('password'), PASSWORD_DEFAULT),
            'role' => $role,
        ]);
        Auth::audit('user.create', 'user', $id, ['role' => $role]);
        return $this->back('/settings', 'Staff account created.');
    }
}
