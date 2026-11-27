<?php

declare(strict_types=1);

namespace Xentibill\Http\Controllers;

use Xentibill\Core\Db;
use Xentibill\Core\Request;
use Xentibill\Core\Response;
use Xentibill\Core\View;
use Xentibill\Http\Controller;
use Xentibill\Services\Network\RouterProvisioner;

/** Files a router downloads with /tool fetch, authenticated by a per-router HMAC token. */
final class MikrotikController extends Controller
{
    /** @return array<string,mixed>|null */
    private function router(Request $r): ?array
    {
        $id = (int) $r->param('router');
        if (!hash_equals(RouterProvisioner::routerToken($id), $r->param('token'))) {
            return null;
        }
        return Db::get()->one(
            'SELECT ro.*, t.slug AS tenant_slug FROM routers ro JOIN tenants t ON t.id = ro.tenant_id WHERE ro.id = :id',
            ['id' => $id]
        );
    }

    public function script(Request $r): Response
    {
        $router = $this->router($r);
        if ($router === null) {
            return Response::text('# not found', 404);
        }
        return Response::text((new RouterProvisioner())->script($router, (string) $router['tenant_slug']));
    }

    public function loginHtml(Request $r): Response
    {
        $router = $this->router($r);
        if ($router === null) {
            return Response::text('not found', 404);
        }
        return Response::html(View::render('mikrotik/login', [
            'portal' => url('/hotspot/' . $router['tenant_slug'] . '/' . $router['id']),
        ], null));
    }
}
