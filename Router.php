<?php
declare(strict_types=1);

namespace App\Core;

/**
 * مسیریاب سبک: الگوهای {param} را به پارامترهای اکشن تبدیل می‌کند.
 * هر مسیر می‌تواند نقش لازم را داشته باشد تا بررسی دسترسی سمت سرور تضمین شود.
 */
final class Router
{
    /** @var array<int, array{method:string, pattern:string, regex:string, handler:array, roles:array}> */
    private array $routes = [];

    public function get(string $pattern, array $handler, array $roles = []): void
    {
        $this->add('GET', $pattern, $handler, $roles);
    }

    public function post(string $pattern, array $handler, array $roles = []): void
    {
        $this->add('POST', $pattern, $handler, $roles);
    }

    private function add(string $method, string $pattern, array $handler, array $roles): void
    {
        $regex = preg_replace('#\{([a-zA-Z_]+)\}#', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = [
            'method'  => $method,
            'pattern' => $pattern,
            'regex'   => '#^' . $regex . '$#u',
            'handler' => $handler,
            'roles'   => $roles,
        ];
    }

    public function dispatch(string $method, string $path): void
    {
        $path = '/' . trim($path, '/');
        $method = strtoupper($method);
        if ($method === 'HEAD') $method = 'GET'; // مانیتورهای آپ‌تایم و برخی خزنده‌ها با HEAD می‌آیند
        $methodMismatch = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) continue;
            if ($route['method'] !== $method) {
                $methodMismatch = true;
                continue;
            }

            if ($route['roles'] !== []) {
                Auth::requireRole($route['roles']);
            }

            // بازگشت از درگاه پرداخت (بعضی درگاه‌ها با POST برمی‌گردند) توکن CSRF ندارد؛
            // اعتبارش با تأیید سمت‌سرور از خود درگاه (verify) تضمین می‌شود.
            if ($method === 'POST' && $path !== '/payment/callback') {
                Csrf::verifyOrFail();
            }

            // ورود مدیر به‌جای کاربر: هر عملیات نوشتنی (POST) با هویت واقعی مدیر ثبت می‌شود.
            // بدنه‌ی درخواست عمداً ثبت نمی‌شود (ممکن است رمز عبور داشته باشد).
            if ($method === 'POST' && $path !== '/impersonate/stop' && Auth::isImpersonating()) {
                audit('impersonate.action', 'Route', null, 'POST ' . $path);
            }

            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            [$class, $action] = $route['handler'];
            $controller = new $class();
            $controller->{$action}(...array_values($params));
            return;
        }

        http_response_code($methodMismatch ? 405 : 404);
        if ($methodMismatch) {
            echo view('errors/405', [], 'public');
        } else {
            echo view('errors/404', [], 'public');
        }
    }
}
