<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use InvalidArgumentException;
use Xentibill\Core\Auth;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;
use Xentibill\Services\Payments\PaymentService;

final class PaymentController extends Controller
{
    public function index(Request $r): Response
    {
        $status = $r->str('status');
        $q = $r->str('q');
        $where = ['p.tenant_id = :t'];
        $params = ['t' => $this->tenantId()];
        if (in_array($status, ['pending', 'applied', 'failed', 'unmatched'], true)) {
            $where[] = 'p.status = :st';
            $params['st'] = $status;
        }
        if ($q !== '') {
            $where[] = '(p.provider_ref ILIKE :q OR p.phone ILIKE :q OR p.account_ref ILIKE :q OR s.name ILIKE :q)';
            $params['q'] = '%' . $q . '%';
        }
        $rows = $this->db()->all(
            'SELECT p.*, s.name AS subscriber_name, s.account_no
               FROM payments p LEFT JOIN subscribers s ON s.id = p.subscriber_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY p.id DESC LIMIT 200',
            $params
        );
        $subscribers = $status === 'unmatched'
            ? $this->db()->all('SELECT id, name, account_no FROM subscribers WHERE tenant_id = :t ORDER BY name', ['t' => $this->tenantId()])
            : [];
        return $this->view('payments/index', compact('rows', 'status', 'q', 'subscribers'));
    }

    public function assign(Request $r): Response
    {
        try {
            (new PaymentService())->assign($this->tenantId(), (int) $r->param('id'), $r->int('subscriber_id'));
        } catch (InvalidArgumentException $e) {
            return $this->back('/payments?status=unmatched', $e->getMessage(), 'error');
        }
        Auth::audit('payment.assign', 'payment', (int) $r->param('id'), ['subscriber_id' => $r->int('subscriber_id')]);
        return $this->back('/payments?status=unmatched', 'Payment assigned and applied.');
    }
}
