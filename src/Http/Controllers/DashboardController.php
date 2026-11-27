<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;

final class DashboardController extends Controller
{
    public function index(Request $r): Response
    {
        $t = ['t' => $this->tenantId()];
        $db = $this->db();
        $stats = $db->one(
            "SELECT
               (SELECT count(*) FROM service_accounts WHERE tenant_id = :t AND status = 'active' AND expires_at > now()) AS active_accounts,
               (SELECT count(*) FROM service_accounts WHERE tenant_id = :t AND status = 'expired') AS expired_accounts,
               (SELECT count(*) FROM service_accounts WHERE tenant_id = :t AND status = 'active'
                   AND expires_at BETWEEN now() AND now() + interval '3 days') AS expiring_soon,
               (SELECT count(*) FROM subscribers WHERE tenant_id = :t) AS subscribers,
               (SELECT COALESCE(sum(amount_kes), 0) FROM payments WHERE tenant_id = :t AND status = 'applied'
                   AND confirmed_at >= date_trunc('day', now())) AS revenue_today,
               (SELECT COALESCE(sum(amount_kes), 0) FROM payments WHERE tenant_id = :t AND status = 'applied'
                   AND confirmed_at >= date_trunc('month', now())) AS revenue_month,
               (SELECT count(*) FROM payments WHERE tenant_id = :t AND status = 'unmatched') AS unmatched,
               (SELECT count(*) FROM radacct a JOIN routers ro ON ro.vpn_ip = a.nasipaddress
                   WHERE ro.tenant_id = :t AND a.acctstoptime IS NULL) AS online,
               (SELECT count(*) FROM routers WHERE tenant_id = :t) AS routers,
               (SELECT count(*) FROM routers WHERE tenant_id = :t AND status = 'online') AS routers_online",
            $t
        );
        $daily = $db->all(
            "SELECT to_char(d, 'DD Mon') AS day, COALESCE(sum(p.amount_kes), 0)::int AS total
               FROM generate_series(date_trunc('day', now()) - interval '13 days', date_trunc('day', now()), interval '1 day') d
               LEFT JOIN payments p ON p.tenant_id = :t AND p.status = 'applied' AND date_trunc('day', p.confirmed_at) = d
              GROUP BY d ORDER BY d",
            $t
        );
        $recent = $db->all(
            "SELECT p.*, s.name AS subscriber_name FROM payments p LEFT JOIN subscribers s ON s.id = p.subscriber_id
              WHERE p.tenant_id = :t AND p.status IN ('applied','unmatched') ORDER BY p.id DESC LIMIT 8",
            $t
        );
        return $this->view('dashboard', compact('stats', 'daily', 'recent'));
    }
}
