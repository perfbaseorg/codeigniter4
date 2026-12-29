<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Buffer;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\StreamFilterTrait;
use CodeIgniter\Test\TestLogger;
use Config\Database as DatabaseConfig;
use Config\Services;
use Perfbase\CodeIgniter4\Buffer\TraceBuffer;
use Perfbase\CodeIgniter4\Config\Perfbase as PerfbaseConfig;
use Perfbase\CodeIgniter4\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\CodeIgniter4\Runtime\PerfbaseClientProvider;
use Perfbase\CodeIgniter4\Support\ErrorHandler;
use Perfbase\CodeIgniter4\Tests\Fixtures\BufferWorld;
use Perfbase\CodeIgniter4\Tests\Fixtures\CollectingExtension;
use Perfbase\CodeIgniter4\Tests\Support\CodeIgniterTestCase;
use ReflectionProperty;

/**
 * Runs the buffer against SQLite, the file folder and, when
 * PERFBASE_TEST_MYSQL_HOST or PERFBASE_TEST_PGSQL_HOST is set, those servers.
 */
abstract class BufferTestCase extends CodeIgniterTestCase
{
    use StreamFilterTrait;

    protected string $directory;
    protected PerfbaseConfig $config;
    protected CollectingExtension $extension;
    protected string $backend = 'sqlite';

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/perfbase-buffer-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
        $this->extension = new CollectingExtension();
        $this->resetStatics();
    }

    protected function tearDown(): void
    {
        BufferWorld::disconnect();
        $this->remove($this->directory);
        $this->resetStatics();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function backends(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql'], 'file' => ['file']];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function databases(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function useBackend(string $backend, array $settings = []): void
    {
        $this->backend = $backend;

        $database = null;
        if ($backend !== 'file') {
            $database = BufferWorld::database($backend, $this->directory);
            if ($database === null) {
                $this->markTestSkipped("No $backend server is configured.");
            }
        }

        $this->config = BufferWorld::config($settings + [
            'sendingMode' => $backend === 'file' ? 'file' : 'database',
            'bufferPath' => $this->directory . '/traces',
        ]);
        BufferWorld::install($this->config, $database);

        if ($database !== null) {
            BufferWorld::migrate();
        }
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = TraceBuffer::make($this->config);
        $this->assertNotNull($buffer);

        return $buffer;
    }

    protected function connection(): BaseConnection
    {
        /** @var BaseConnection $connection */
        $connection = DatabaseConfig::connect('buffer');

        return $connection;
    }

    /**
     * One profiled command, as the package's events run it.
     */
    protected function profile(string $command = 'app:work', ?PerfbaseClientProvider $provider = null): void
    {
        $handler = new ErrorHandler($this->config->debug, $this->config->logErrors);
        $lifecycle = new ConsoleCommandLifecycle(
            $command,
            $provider ?? new PerfbaseClientProvider($this->config, $handler, null, $this->extension),
            $handler,
            $this->config
        );
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();
    }

    protected function seed(int $count, int $bytes = 100): void
    {
        $buffer = $this->buffer();
        for ($i = 0; $i < $count; $i++) {
            $buffer->store(random_bytes($bytes), '1.0.0', 1);
        }
    }

    /**
     * Everything logged so far.
     *
     * @return array<int, string>
     */
    protected function logs(): array
    {
        $property = new ReflectionProperty(TestLogger::class, 'op_logs');

        return array_values(array_map(
            static fn (array $entry): string => (string) $entry['message'],
            (array) $property->getValue()
        ));
    }

    protected function perfbaseLogs(): string
    {
        return implode("\n", array_filter($this->logs(), static fn (string $line): bool => str_contains($line, 'Perfbase')));
    }

    private function resetStatics(): void
    {
        foreach (['problemReported' => false, 'fullLoggedAt' => 0] as $name => $value) {
            $property = new ReflectionProperty(TraceBuffer::class, $name);
            $property->setValue(null, $value);
        }

        $property = new ReflectionProperty(TestLogger::class, 'op_logs');
        $property->setValue(null, []);

        Services::reset(true);
        $this->mockCache();
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0700);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            @rmdir($path);
        } elseif (file_exists($path)) {
            @unlink($path);
        }
    }
}
