<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * Read from the TRUSTED_PROXIES environment variable (constructor below)
     * so every environment opts in explicitly:
     *
     * - unset or empty -> trust NO proxy (identical to main's stock Laravel
     *   behaviour; X-Forwarded-* headers are ignored and the client IP is
     *   the real connection IP — QA review of PR #362, merge blocker #1)
     * - '*'            -> trust every proxy (Cloudflare container only; the
     *   Worker overwrites X-Forwarded-For with CF-Connecting-IP)
     * - comma list     -> trust those IPs/CIDRs (Laravel splits the string)
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    public function __construct()
    {
        $proxies = trim((string) env('TRUSTED_PROXIES'));

        $this->proxies = $proxies === '' ? null : $proxies;
    }

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;
}
