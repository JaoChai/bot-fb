<?php

namespace Tests\Support;

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Connectors\ConnectorInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Test-only ConnectionFactory that validates every non-SQLite database
 * configuration immediately before a real PDO connection is opened (covering
 * default, non-default such as mhha_acc, read/write split, and reconfigured /
 * purged connections).
 *
 * Unused unsafe connections left in config are ignored until a test actually
 * opens a PDO connection through them.
 *
 * Note: This guard only applies to tests extending Tests\TestCase; tests
 * extending PHPUnit\Framework\TestCase directly do not boot this factory.
 */
class SafeTestConnectionFactory extends ConnectionFactory
{
    /**
     * Validate the resolved connection config before creating a PDO connector.
     *
     * @param  array<string, mixed>  $config
     */
    public function createConnector(array $config): ConnectorInterface
    {
        $connectionName = isset($config['name']) && is_string($config['name']) && $config['name'] !== ''
            ? $config['name']
            : 'connection';

        try {
            TestCase::assertSafeDatabaseConfig($connectionName, $config);
        } catch (RuntimeException $exception) {
            throw new UnsafeTestDatabaseError($exception->getMessage());
        }

        return parent::createConnector($config);
    }
}
