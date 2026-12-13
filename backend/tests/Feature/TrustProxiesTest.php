<?php

namespace Tests\Feature;

use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->setProxiesEnv(null);

        parent::tearDown();
    }

    /**
     * Set or clear TRUSTED_PROXIES across every adapter that env() reads
     * ($_ENV, $_SERVER, putenv). Null clears the variable completely.
     */
    private function setProxiesEnv(?string $value): void
    {
        if ($value === null) {
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
            putenv('TRUSTED_PROXIES');

            return;
        }

        $_ENV['TRUSTED_PROXIES'] = $value;
        $_SERVER['TRUSTED_PROXIES'] = $value;
        putenv('TRUSTED_PROXIES='.$value);
    }

    /**
     * QA finding (2026-12-09, staging Location http://): prepending our
     * TrustProxies ADDED a copy while Laravel's stock TrustProxies stayed in
     * the global stack and ran after it, clearing the trusted proxies again —
     * X-Forwarded-Proto from the Cloudflare Worker was ignored and every
     * generated URL came out as http://. bootstrap/app.php must REPLACE the
     * stock middleware instead, so the app's config is the final word.
     *
     * This is the Cloudflare container behaviour: it opts in via
     * TRUSTED_PROXIES='*' (set below explicitly, like the container does).
     */
    public function test_forwarded_proto_https_marks_the_request_secure(): void
    {
        $this->setProxiesEnv('*');

        $response = $this->get('/', ['X-Forwarded-Proto' => 'https']);

        $response->assertStatus(200);

        $request = app('request');

        $this->assertTrue(
            $request->isSecure(),
            'X-Forwarded-Proto: https must be honoured: our TrustProxies must be the only proxy middleware running',
        );
        $this->assertStringStartsWith('https://', url('/'));
    }

    public function test_without_forwarded_proto_the_request_stays_http(): void
    {
        $this->setProxiesEnv('*');

        $response = $this->get('/');

        $response->assertStatus(200);

        $request = app('request');

        $this->assertFalse(
            $request->isSecure(),
            'without the proxy header the request must keep its original http scheme',
        );
        $this->assertStringStartsWith('http://', url('/'));
    }

    /**
     * QA review of PR #362 (2026-12-13, merge blocker #1): trusting every
     * proxy by default let an attacker spoof X-Forwarded-For on Railway and
     * dodge the auth rate limiter (AppServiceProvider limiter 'auth').
     * With TRUSTED_PROXIES unset the app must behave like main: trust no
     * proxy, so the client IP is whatever actually connected (127.0.0.1 in
     * tests), NOT the value from the header.
     */
    public function test_without_trusted_proxies_env_the_client_ip_is_not_taken_from_forwarded_for(): void
    {
        $this->setProxiesEnv(null);

        $response = $this->get('/', ['X-Forwarded-For' => '1.2.3.4, 203.0.113.9']);

        $response->assertStatus(200);

        $this->assertSame(
            '127.0.0.1',
            app('request')->ip(),
            'TRUSTED_PROXIES unset must trust no proxy: the client IP must come from the connection, not X-Forwarded-For',
        );
    }

    /**
     * The Cloudflare container opts in explicitly with TRUSTED_PROXIES='*'
     * (the Worker overwrites X-Forwarded-For with CF-Connecting-IP). When the
     * env var is set to '*', the client IP must come from the header.
     */
    public function test_trusted_proxies_star_uses_the_ip_from_forwarded_for(): void
    {
        $this->setProxiesEnv('*');

        $response = $this->get('/', ['X-Forwarded-For' => '1.2.3.4, 203.0.113.9']);

        $response->assertStatus(200);

        $this->assertSame(
            '1.2.3.4',
            app('request')->ip(),
            "TRUSTED_PROXIES='*' must trust every proxy: the client IP must come from X-Forwarded-For",
        );
    }
}
