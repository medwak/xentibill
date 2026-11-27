<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use Xentibill\Core\Auth;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;
use Xentibill\Jobs\Queue;

final class SessionController extends Controller
{
    public function index(Request $r): Response
    {
        $rows = $this->db()->all(
            "SELECT a.radacctid, a.username, host(a.framedipaddress) AS ip, a.callingstationid, a.acctstarttime,
                    a.acctinputoctets, a.acctoutputoctets, a.acctupdatetime, ro.name AS router_name,
                    sa.subscriber_id, s.name AS subscriber_name,
                    CASE WHEN sa.id IS NOT NULL THEN sa.service_type
                         WHEN v.id IS NOT NULL THEN 'voucher' ELSE 'hotspot' END AS kind
               FROM radacct a
               JOIN routers ro ON ro.vpn_ip = a.nasipaddress AND ro.tenant_id = :t
               LEFT JOIN service_accounts sa ON sa.tenant_id = ro.tenant_id AND sa.username = a.username
               LEFT JOIN subscribers s ON s.id = sa.subscriber_id
               LEFT JOIN vouchers v ON v.tenant_id = ro.tenant_id AND v.code = a.username
              WHERE a.acctstoptime IS NULL
              ORDER BY a.acctstarttime DESC LIMIT 500",
            ['t' => $this->tenantId()]
        );
        return $this->view('sessions/index', ['rows' => $rows]);
    }

    public function disconnect(Request $r): Response
    {
        $username = $r->str('username');
        if ($username !== '') {
            Queue::push('disconnect', ['tenant_id' => $this->tenantId(), 'username' => $username]);
            Auth::audit('session.disconnect', null, null, ['username' => $username]);
        }
        return $this->back('/sessions', "Disconnect sent for $username.");
    }
}
