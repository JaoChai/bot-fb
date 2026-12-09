<?php

namespace Tests\Feature;

use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    /**
     * QA finding (2026-12-09, staging Location http://): prepending our
     * TrustProxies ADDED a copy while Laravel's stock TrustProxies stayed in
     * the global stack and ran after it, clearing the trusted proxies again —
     * X-Forwarded-Proto from the Cloudflare Worker was ignored and every
     * generated URL came out as http://. bootstrap/app.php must REPLACE the
     * stock middleware instead, so the app's config is the final word.
     */
    public function test_forwarded_proto_https_marks_the_request_secure(): void
    {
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
        $response = $this->get('/');

        $response->assertStatus(200);

        $request = app('request');

        $this->assertFalse(
            $request->isSecure(),
            'without the proxy header the request must keep its original http scheme',
        );
        $this->assertStringStartsWith('http://', url('/'));
    }
}
