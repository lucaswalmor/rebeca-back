<?php

namespace App\Http\Middleware;

use App\Services\SecurityAudit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class AuditSecurityFailures
{
    public function __construct(private readonly SecurityAudit $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        $loginRejected = ($status >= 400 && $status < 500)
            || ($status === 302 && ($response->exception ?? null) instanceof ValidationException);

        $event = match (true) {
            $request->isMethod('POST') && $request->is('api/login') && $loginRejected
                => SecurityAudit::LOGIN_FAILED,
            $request->isMethod('POST') && $request->is('api/webhooks/infinitepay') && $status >= 400
                => SecurityAudit::WEBHOOK_REJECTED,
            $status === 403 && ($request->is('api/admin/*') || in_array('can:admin', $request->route()?->gatherMiddleware() ?? [], true))
                => SecurityAudit::ADMIN_FORBIDDEN,
            default => null,
        };

        if ($event !== null) {
            $this->audit->record($event, context: ['status' => $status], request: $request);
        }

        return $response;
    }
}
