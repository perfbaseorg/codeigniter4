<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Config as DatabaseConnections;
use Config\Database as DatabaseConfig;
use Perfbase\CodeIgniter4\Config\Perfbase as PerfbaseConfig;
use ReflectionProperty;

/**
 * The settings and database of one buffer test, shared with its second processes.
 */
final class BufferWorld
{
    /**
     * @param array<string, mixed> $settings
     */
    public static function config(array $settings): PerfbaseConfig
    {
        $config = new PerfbaseConfig();
        $settings += [
            'enabled' => true,
            'apiKey' => 'test-key',
            'sampleRate' => 1.0,
            'includeConsole' => ['*'],
            'excludeConsole' => [],
        ];
        foreach ($settings as $name => $value) {
            $config->{$name} = $value;
        }

        return $config;
    }

    /**
     * @return array<string, mixed>|null Null when no such server is configured
     */
    public static function database(string $backend, string $directory): ?array
    {
        $base = [
            'DSN' => '',
            'DBPrefix' => '',
            'pConnect' => false,
            'DBDebug' => true,
            'charset' => 'utf8mb4',
            'DBCollat' => 'utf8mb4_general_ci',
            'swapPre' => '',
            'encrypt' => false,
            'compress' => false,
            'strictOn' => true,
            'failover' => [],
        ];

        if ($backend === 'sqlite') {
            return ['DBDriver' => 'SQLite3', 'database' => $directory . '/buffer.sqlite', 'foreignKeys' => true] + $base;
        }

        $name = strtoupper($backend);
        $host = (string) getenv("PERFBASE_TEST_{$name}_HOST");
        if ($host === '') {
            return null;
        }

        return [
            'DBDriver' => $backend === 'mysql' ? 'MySQLi' : 'Postgre',
            'hostname' => $host,
            'port' => (int) getenv("PERFBASE_TEST_{$name}_PORT"),
            'username' => 'perfbase',
            'password' => 'perfbase',
            'database' => 'perfbase',
        ] + ($backend === 'mysql' ? [] : ['charset' => 'utf8']) + $base;
    }

    /**
     * @param array<string, mixed>|null $database
     */
    public static function install(PerfbaseConfig $config, ?array $database): void
    {
        self::disconnect();
        Factories::injectMock('config', 'Perfbase', $config);

        if ($database !== null) {
            $databases = new TestDatabaseConfig();
            $databases->buffer = $database;
            $databases->tests = $database;
            $databases->defaultGroup = 'buffer';
            Factories::injectMock('config', 'Database', $databases);
            $config->bufferDbGroup = 'buffer';
        }
    }

    /**
     * Run the package's migration with the framework's runner, on empty tables.
     */
    public static function migrate(): void
    {
        $forge = DatabaseConfig::forge('buffer');
        $forge->dropTable('perfbase_traces', true);
        $forge->dropTable('migrations', true);
        DatabaseConfig::connect('buffer')->resetDataCache();

        $runner = service('migrations', config('Migrations'), DatabaseConfig::connect('buffer'), false);
        $runner->setSilent(false)->setNamespace('Perfbase\CodeIgniter4')->latest('buffer');
    }

    /**
     * Close and forget every connection.
     */
    public static function disconnect(): void
    {
        $property = new ReflectionProperty(DatabaseConnections::class, 'instances');
        foreach ((array) $property->getValue() as $connection) {
            $connection->close();
        }
        $property->setValue(null, []);
    }
}
