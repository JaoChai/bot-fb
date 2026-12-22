<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Telescope must be OFF unless a machine explicitly turns it on.
 *
 * 2026-12-20 incident context: a dev machine whose .env enabled Telescope ran
 * `php artisan migrate` and the run failed. What is REPRODUCIBLE (22 Dec 2026):
 * Telescope records entries for console commands (migrate is not in its
 * ignore list) and INSERTs them at terminate — on a database without a
 * telescope_entries table this yields SQLSTATE[42P01] errors in laravel.log
 * while migrate itself still exits 0. The 25P02 production failure of
 * 20 December is NOT reproduced; treating Telescope as its cause is an
 * unverified hypothesis.
 *
 * The package's own default is env('TELESCOPE_ENABLED', true). This repo ships
 * config/telescope.php so the DEFAULT flips to off. phpunit.xml pins
 * TELESCOPE_ENABLED=false for the test env, so here we pin both the wiring and
 * the shipped default (a var-unset machine must resolve to off).
 */
class TelescopeDefaultsOffTest extends TestCase
{
    public function test_telescope_is_off_in_the_test_env(): void
    {
        // phpunit.xml pins TELESCOPE_ENABLED — in PHPUnit 12 the value arrives
        // as an empty string, which is still falsy. The app must resolve it to
        // OFF either way, never to an enabled Telescope.
        $this->assertFalse(
            (bool) config('telescope.enabled'),
            'Telescope must be off in the test env (phpunit.xml pins TELESCOPE_ENABLED=false).',
        );
    }

    public function test_shipped_config_defaults_to_off_when_the_env_var_is_unset(): void
    {
        $shipped = file_get_contents(dirname(__DIR__, 2).'/config/telescope.php');

        $this->assertNotFalse($shipped, 'config/telescope.php must exist in the repo (the vendor default is ON).');
        $this->assertStringContainsString(
            "env('TELESCOPE_ENABLED', false)",
            $shipped,
            'config/telescope.php must default TELESCOPE_ENABLED to false — the vendor default (true) is what broke migrate on 2026-12-20.',
        );
    }
}
