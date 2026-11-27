<?php

declare(strict_types=1);

namespace Xentibill\Core;

final class Router
{
    /** @var list<array{method:string,regex:string,keys:list<string>,handler:array{0:class-string,1:string},auth:bool,csrf:bool,roles:list<string>}> */
    private array $routes = [];

    /**
     * @param array{0:class-string,1:string} $handler
     * @param array{auth?:bool,csrf?:bool,roles?:list<string>} $opts
     */
    public function add(string $method, string $pattern, array $handler, array $opts = []): void
    {
        $keys = [];
        $regex = preg_replace_callback('/\{(\w+)\}/', static function ($m) use (&$keys) {
            $keys[] = $m[1];
            return '([^/]+)';
        }, $pattern);
        $this->routes[] = [
            'method' => $method,
            'regex' => '#^' . $regex . '$#',
            'keys' => $keys,
            'handler' => $handler,
            'auth' => $opts['auth'] ?? true,
            'csrf' => $opts['csrf'] ?? true,
            'roles' => $opts['roles'] ?? [],
        ];
    }

    public function get(string $p, array $h, array $o = []): void
    {
        $this->add('GET', $p, $h, $o);
    }

    public function post(string $p, array $h, array $o = []): void
    {
        $this->add('POST', $p, $h, $o);
    }

    public function dispatch(Request $request): Response
    {
        $methodMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $m)) {
                continue;
            }
            if ($route['method'] !== $request->method) {
                $methodMatched = true;
                continue;
            }
            $request->params = array_combine($route['keys'], array_map('rawurldecode', array_slice($m, 1))) ?: [];

            if ($route['auth']) {
                if (!Auth::check()) {
                    return Response::redirect('/login');
                }
                if ($route['roles'] && !in_array(Auth::user()['role'], $route['roles'], true)) {
                    return Response::html(View::render('errors/403', [], 'layout'), 403);
                }
            }
            if ($request->method === 'POST' && $route['csrf'] && !Csrf::valid($request->str('_token'))) {
                return Response::html('Session expired. Go back, refresh the page and try again.', 419);
            }

            [$class, $method] = $route['handler'];
            return (new $class())->$method($request);
        }
        return $methodMatched
            ? Response::html('Method not allowed', 405)
            : Response::html(View::render('errors/404', [], Auth::check() ? 'layout' : 'blank'), 404);
    }
}
