<?php

declare(strict_types=1);

namespace Xentibill\Http;

use Xentibill\Core\Auth;
use Xentibill\Core\Db;
use Xentibill\Core\Response;
use Xentibill\Core\Session;
use Xentibill\Core\View;

abstract class Controller
{
    protected function db(): Db
    {
        return Db::get();
    }

    protected function tenantId(): int
    {
        return Auth::tenantId();
    }

    /** @param array<string,mixed> $data */
    protected function view(string $template, array $data = [], ?string $layout = 'layout', int $status = 200): Response
    {
        return Response::html(View::render($template, $data, $layout), $status);
    }

    protected function back(string $to, string $message = '', string $type = 'success'): Response
    {
        if ($message !== '') {
            Session::flash($type, $message);
        }
        return Response::redirect($to);
    }

    protected function notFound(): Response
    {
        return $this->view('errors/404', [], Auth::check() ? 'layout' : 'blank', 404);
    }

    /**
     * Fetch a tenant-owned row or null.
     * @return array<string,mixed>|null
     */
    protected function owned(string $table, int $id): ?array
    {
        return $this->db()->one("SELECT * FROM $table WHERE id = :id AND tenant_id = :t", ['id' => $id, 't' => $this->tenantId()]);
    }
}
