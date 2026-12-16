<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

final class TrustConfiguredProxies extends TrustProxies
{
    protected $headers = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO
        | Request::HEADER_X_FORWARDED_PREFIX;

    public function handle(Request $request, Closure $next)
    {
        $value = trim((string) config('network.trusted_proxies', ''));
        $this->proxies = $value === '*'
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $value)), static function (string $entry): bool {
                [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, null);
                $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;

                return $packed !== false && ($mask === null || (ctype_digit($mask) && (int) $mask <= strlen($packed) * 8));
            }));

        return parent::handle($request, $next);
    }
}
