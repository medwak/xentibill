<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use InvalidArgumentException;
use Xentibill\Core\Auth;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Http\Controller;
use Xentibill\Services\Network\RouterProvisioner;
use Xentibill\Services\Network\WireGuard;

final class RouterController extends Controller
{
    public function index(Request $r): Response
    {
        $rows = $this->db()->all(
            "SELECT ro.*, host(ro.vpn_ip) AS ip,
                    (SELECT count(*) FROM radacct a WHERE a.nasipaddress = ro.vpn_ip AND a.acctstoptime IS NULL) AS online
               FROM routers ro WHERE ro.tenant_id = :t ORDER BY ro.name",
            ['t' => $this->tenantId()]
        );
        return $this->view('routers/index', ['rows' => $rows]);
    }

    public function create(Request $r): Response
    {
        return $this->view('routers/create', ['error' => null, 'old' => []]);
    }

    public function store(Request $r): Response
    {
        try {
            $id = (new RouterProvisioner())->create($this->tenantId(), [
                'name' => $r->str('name'),
                'services' => $r->str('services', 'pppoe,hotspot'),
                'pppoe_interface' => $r->str('pppoe_interface') ?: 'bridge',
                'hotspot_interface' => $r->str('hotspot_interface') ?: 'bridge',
                'hotspot_network' => $r->str('hotspot_network'),
                'pppoe_network' => $r->str('pppoe_network'),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->view('routers/create', ['error' => $e->getMessage(), 'old' => $r->post], 'layout', 422);
        }
        WireGuard::writeHubPeers();
        Auth::audit('router.create', 'router', $id);
        return $this->back("/routers/$id", 'Router added. Paste the command below into the router terminal.');
    }

    public function show(Request $r): Response
    {
        $router = $this->owned('routers', (int) $r->param('id'));
        if ($router === null) {
            return $this->notFound();
        }
        $router['ip'] = preg_replace('#/\d+$#', '', (string) $router['vpn_ip']);
        $prov = new RouterProvisioner();
        $sessions = $this->db()->all(
            "SELECT username, host(framedipaddress) AS ip, callingstationid, acctstarttime, acctinputoctets, acctoutputoctets
               FROM radacct WHERE nasipaddress = :ip AND acctstoptime IS NULL ORDER BY acctstarttime DESC LIMIT 100",
            ['ip' => $router['ip']]
        );
        return $this->view('routers/show', [
            'router' => $router,
            'health' => $router['health'] ? json_decode((string) $router['health'], true) : null,
            'oneLiner' => $prov->oneLiner($router),
            'script' => $prov->script($router, (string) Auth::user()['tenant_slug']),
            'portalUrl' => url('/hotspot/' . Auth::user()['tenant_slug'] . '/' . $router['id']),
            'sessions' => $sessions,
        ]);
    }

    public function download(Request $r): Response
    {
        $router = $this->owned('routers', (int) $r->param('id'));
        if ($router === null) {
            return $this->notFound();
        }
        $script = (new RouterProvisioner())->script($router, (string) Auth::user()['tenant_slug']);
        $res = Response::text($script, 200, 'text/plain');
        $res->headers['Content-Disposition'] = 'attachment; filename="xentibill-router-' . $router['id'] . '.rsc"';
        return $res;
    }
}
