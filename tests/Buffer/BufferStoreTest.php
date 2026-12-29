<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Buffer;

use CodeIgniter\Cache\CacheInterface;
use Config\Services;
use Perfbase\CodeIgniter4\Buffer\FileBuffer;
use Perfbase\CodeIgniter4\Buffer\TraceBuffer;
use Perfbase\CodeIgniter4\Config\Perfbase as PerfbaseConfig;
use Perfbase\CodeIgniter4\Runtime\PerfbaseClientProvider;
use Perfbase\CodeIgniter4\Support\ErrorHandler;
use Perfbase\CodeIgniter4\Tests\Fixtures\BufferWorld;
use Perfbase\CodeIgniter4\Tests\Fixtures\OlderPublishedConfig;
use Perfbase\CodeIgniter4\Tests\Fixtures\RecordingPerfbaseClient;
use Perfbase\CodeIgniter4\Tests\Fixtures\TestPerfbaseClientProvider;
use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\SubmitResult;
use PHPUnit\Framework\Attributes\DataProvider;

class BufferStoreTest extends BufferTestCase
{
    #[DataProvider('backends')]
    public function testAFinishedTraceWaitsInTheBuffer(string $backend): void
    {
        $this->useBackend($backend);

        $this->profile('app:first');

        $claimed = $this->buffer()->claim('token');
        $this->assertNotNull($claimed);
        $this->assertCount(1, $claimed['traces']);
        $trace = $claimed['traces'][0];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $trace['id']);
        $this->assertSame('1.0.0', $trace['v']);
        $this->assertSame(1, $trace['w']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $trace['t']);
        $payload = json_decode($trace['payload'], true);
        $this->assertSame('0', $payload['attributes']['feature_flags']);
        $this->assertStringContainsString('app:first', $trace['payload']);
        // Nothing of it is left in the extension.
        $this->assertSame([], $this->extension->calls);
    }

    #[DataProvider('backends')]
    public function testASecondTraceInOneWorkerHoldsNothingOfTheFirst(string $backend): void
    {
        $this->useBackend($backend);

        $this->profile('app:first');
        $this->profile('app:second');

        $claimed = $this->buffer()->claim('token');
        $this->assertNotNull($claimed);
        $payloads = array_column($claimed['traces'], 'payload');
        $this->assertCount(2, $payloads);
        $second = array_values(array_filter($payloads, static fn (string $p): bool => str_contains($p, 'app:second')));
        $this->assertStringNotContainsString('app:first', $second[0]);
    }

    public function testSyncSendsAtOnceAsBefore(): void
    {
        $this->config = BufferWorld::config([]);
        $this->assertSame('sync', $this->config->sendingMode);
        $this->assertNull(TraceBuffer::make($this->config));

        $client = new RecordingPerfbaseClient();
        $client->submitResult = SubmitResult::success();
        $this->profile('app:work', new TestPerfbaseClientProvider($client));

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame('', $this->perfbaseLogs());
    }

    public function testSettingsWrittenBeforeThisVersionKeepSendingAtOnce(): void
    {
        // What `perfbase:install` published before: a subclass that knows none of the new settings.
        $published = new OlderPublishedConfig();

        $this->assertSame('sync', $published->sendingMode);
        $this->assertSame(100, $published->bufferMaxMegabytes);
        $this->assertSame(24, $published->bufferMaxHours);
        $this->assertSame('perfbase_traces', $published->bufferTable);
        $this->assertSame(WRITEPATH . 'perfbase', FileBuffer::path($published));
        $this->assertNull(TraceBuffer::make($published));
    }

    public function testTheEnvironmentSetsTheNewSettingsAndBlankKeepsTheDefault(): void
    {
        $values = ['sendingMode' => 'file', 'bufferMaxMegabytes' => '5', 'bufferMaxHours' => '', 'bufferPath' => '/var/traces'];
        foreach ($values as $name => $value) {
            putenv("perfbase.$name=$value");
        }

        try {
            $config = new PerfbaseConfig();
        } finally {
            foreach (array_keys($values) as $name) {
                putenv("perfbase.$name");
            }
        }

        $this->assertSame('file', $config->sendingMode);
        $this->assertSame(5, $config->bufferMaxMegabytes);
        $this->assertSame(24, $config->bufferMaxHours);
        $this->assertSame('/var/traces', $config->bufferPath);
    }

    public function testAnUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $this->config = BufferWorld::config(['sendingMode' => 'batched']);

        $this->assertNull(TraceBuffer::make($this->config));
        $this->assertNull(TraceBuffer::make($this->config));

        $this->assertSame(1, substr_count($this->perfbaseLogs(), 'unknown sendingMode'));
    }

    public function testAnUnknownModeFailsLoudlyInDebugMode(): void
    {
        $this->config = BufferWorld::config(['sendingMode' => 'batched', 'debug' => true]);

        $this->expectException(PerfbaseException::class);
        TraceBuffer::make($this->config);
    }

    public function testAFolderTheWebCanReachIsRefused(): void
    {
        foreach ([FCPATH . 'traces', rtrim(FCPATH, '/'), 'writable/traces', '/var/../' . FCPATH] as $path) {
            $this->assertNotNull(FileBuffer::pathProblem($path), $path);
        }
        $this->assertNull(FileBuffer::pathProblem(WRITEPATH . 'perfbase'));

        $link = $this->directory . '/link';
        symlink(rtrim(FCPATH, '/'), $link);
        $this->assertSame('is inside the web folder', FileBuffer::pathProblem($link . '/traces'));

        $this->config = BufferWorld::config(['sendingMode' => 'file', 'bufferPath' => FCPATH . 'traces']);
        $this->assertNull(TraceBuffer::make($this->config));
        $this->assertStringContainsString('bufferPath is inside the web folder, using sync.', $this->perfbaseLogs());
        $this->assertDirectoryDoesNotExist(FCPATH . 'traces');
    }

    public function testFilesAreForTheirOwnerOnly(): void
    {
        $this->useBackend('file');

        $this->profile();

        $folder = $this->directory . '/traces';
        $this->assertSame(0700, fileperms($folder) & 0777);
        $files = (array) glob($folder . '/*.trace');
        $this->assertCount(1, $files);
        $this->assertSame(0600, fileperms((string) $files[0]) & 0777);
    }

    #[DataProvider('backends')]
    public function testAFullBufferDropsNewTracesAndSaysSoOnceAnHour(string $backend): void
    {
        $this->useBackend($backend, ['bufferMaxMegabytes' => 1]);
        $buffer = $this->buffer();

        $buffer->store(random_bytes(1000000), '1.0.0', 1);
        cache()->clean();
        $buffer->store(random_bytes(100000), '1.0.0', 1);
        $buffer->store(random_bytes(100000), '1.0.0', 1);

        $this->assertSame(1, $buffer->count());
        $this->assertSame(1, substr_count($this->perfbaseLogs(), 'the trace buffer is full'));
    }

    #[DataProvider('backends')]
    public function testACacheThatIsDownDoesNotMatter(string $backend): void
    {
        $this->useBackend($backend, ['bufferMaxMegabytes' => 1]);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willThrowException(new \RuntimeException('cache down'));
        $cache->method('save')->willThrowException(new \RuntimeException('cache down'));
        Services::injectMock('cache', $cache);
        $buffer = $this->buffer();

        $buffer->store(random_bytes(1000000), '1.0.0', 1);
        $buffer->store(random_bytes(100000), '1.0.0', 1);
        $buffer->store(random_bytes(100000), '1.0.0', 1);
        $buffer->renewCachedBytes();

        $this->assertSame(1, $buffer->count());
        $this->assertSame(1, substr_count($this->perfbaseLogs(), 'the trace buffer is full'));
    }

    #[DataProvider('databases')]
    public function testAMissingTableHurtsNothingAndLogsNoContent(string $backend): void
    {
        $this->useBackend($backend);
        BufferWorld::database($backend, $this->directory);
        // The size is cached now, so that the insert is what fails.
        $this->buffer()->store('first', '1.0.0', 1);
        $this->connection()->query('DROP TABLE perfbase_traces');

        $this->buffer()->store('SECRET-person@example.invalid', '1.0.0', 1);

        $this->assertStringContainsString('a trace could not be stored (', $this->perfbaseLogs());
        // Nor what the database driver logs itself.
        $all = implode("\n", $this->logs());
        $this->assertStringNotContainsString('SECRET', $all);
        $this->assertStringNotContainsString(base64_encode('SECRET-person@example.invalid'), $all);
    }

    #[DataProvider('databases')]
    public function testAFailedInsertWithoutDebugIsNoticedToo(string $backend): void
    {
        $this->useBackend($backend);
        $databases = config('Database');
        $databases->buffer['DBDebug'] = false;
        BufferWorld::disconnect();
        // The size is cached now, so that the insert is what fails.
        $this->buffer()->store('first', '1.0.0', 1);
        $this->connection()->query('DROP TABLE perfbase_traces');

        $this->buffer()->store('SECRET-person@example.invalid', '1.0.0', 1);

        $this->assertStringContainsString('a trace could not be stored (', $this->perfbaseLogs());
        $this->assertStringNotContainsString('SECRET', implode("\n", $this->logs()));
    }

    #[DataProvider('databases')]
    public function testARollbackByTheApplicationDoesNotTakeTheTraceWithIt(string $backend): void
    {
        $this->useBackend($backend);
        $application = $this->connection();
        $application->transBegin();

        $this->profile();
        $application->transRollback();

        $this->assertSame(1, $this->buffer()->count());
    }

    #[DataProvider('databases')]
    public function testAFailureLeavesTheApplicationsTransactionUsable(string $backend): void
    {
        $this->useBackend($backend);
        $application = $this->connection();
        $application->query('CREATE TABLE app_rows (id INT)');

        // The size is cached now, so that the insert is what fails.
        $this->buffer()->store('first', '1.0.0', 1);
        try {
            $application->query('DROP TABLE perfbase_traces');
            $application->transBegin();
            $application->query('INSERT INTO app_rows VALUES (1)');

            $this->buffer()->store('payload', '1.0.0', 1);

            $this->assertTrue($application->transStatus());
            $application->query('INSERT INTO app_rows VALUES (2)');
            $this->assertTrue($application->transCommit());
            $this->assertSame(2, $application->table('app_rows')->countAllResults());
        } finally {
            $application->query('DROP TABLE app_rows');
        }
    }

    public function testSqliteDropsTheTraceWhenTheApplicationHoldsTheWriteLock(): void
    {
        $this->useBackend('sqlite');
        $application = $this->connection();
        $application->query('CREATE TABLE app_rows (id INT)');
        $application->transBegin();
        $application->query('INSERT INTO app_rows VALUES (1)');
        $started = microtime(true);

        $this->buffer()->store('payload', '1.0.0', 1);

        $this->assertLessThan(3, microtime(true) - $started);
        $this->assertStringContainsString('a trace could not be stored (', $this->perfbaseLogs());
        $this->assertTrue($application->transCommit());
        $this->assertSame(1, $application->table('app_rows')->countAllResults());
    }

    #[DataProvider('backends')]
    public function testDebugModeThrowsWithoutTheTraceInTheError(string $backend): void
    {
        $this->useBackend($backend, ['debug' => true]);
        if ($backend === 'file') {
            file_put_contents($this->directory . '/traces', 'a file where the folder goes');
        } else {
            $this->connection()->query('DROP TABLE perfbase_traces');
        }

        try {
            $this->buffer()->store('SECRET-person@example.invalid', '1.0.0', 1);
            $this->fail('Nothing was thrown.');
        } catch (PerfbaseException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('SECRET', $exception->getMessage());
        }
    }

    public function testATraceThatMemoryCannotTakeIsDroppedNotFatal(): void
    {
        $this->useBackend('sqlite');
        $buffer = $this->buffer();
        $payload = random_bytes(8 * 1048576);
        $previous = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 20 * 1048576));

        try {
            $buffer->store($payload, '1.0.0', 1);
        } finally {
            ini_set('memory_limit', $previous);
        }

        $this->assertStringContainsString('a trace could not be stored (', $this->perfbaseLogs());
        $this->assertSame(0, $buffer->count());
    }

    public function testAFolderThatCannotBeWrittenHurtsNothing(): void
    {
        $this->useBackend('file');
        mkdir($this->directory . '/traces', 0500);
        if (is_writable($this->directory . '/traces')) {
            $this->markTestSkipped('This user can write anywhere.');
        }

        $this->profile();

        $this->assertStringContainsString('a trace could not be stored (', $this->perfbaseLogs());
    }

    /**
     * Run with a small tmpfs: PERFBASE_TEST_TINY_DIR=/tiny.
     */
    #[DataProvider('tinyBackends')]
    public function testAFullDiskLosesOnlyThatTrace(string $backend): void
    {
        $tiny = (string) getenv('PERFBASE_TEST_TINY_DIR');
        if ($tiny === '') {
            $this->markTestSkipped('No small disk is configured.');
        }

        $folder = $tiny . '/' . basename($this->directory);
        mkdir($folder, 0700);
        try {
            if ($backend === 'file') {
                $this->useBackend('file', ['bufferPath' => $folder . '/traces']);
            } else {
                $this->config = BufferWorld::config(['sendingMode' => 'database']);
                BufferWorld::install($this->config, BufferWorld::database('sqlite', $folder));
                BufferWorld::migrate();
            }
            $buffer = $this->buffer();
            $buffer->store('small', '1.0.0', 1);

            $buffer->store(random_bytes(200000), '1.0.0', 1);

            $this->assertStringContainsString('a trace could not be stored (', $this->perfbaseLogs());
            $this->assertSame(1, $buffer->count());
            $this->assertSame([], glob($folder . '/traces/*.tmp') ?: []);
        } finally {
            BufferWorld::disconnect();
            foreach (array_merge(glob($folder . '/traces/{,.}[!.]*', GLOB_BRACE) ?: [], glob($folder . '/*') ?: []) as $file) {
                is_dir($file) ? @rmdir($file) : @unlink($file);
            }
            @rmdir($folder);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tinyBackends(): array
    {
        return ['sqlite' => ['sqlite'], 'file' => ['file']];
    }

    public function testTheSendingCommandsAreNeverProfiled(): void
    {
        $this->useBackend('sqlite');

        $this->profile('perfbase:sync');
        $this->profile('perfbase:clear');

        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame([], $this->extension->calls);
    }

    public function testTheClientProviderHandsOutTheSameExtension(): void
    {
        $config = BufferWorld::config([]);
        $provider = new PerfbaseClientProvider($config, new ErrorHandler(false, true), null, $this->extension);

        $this->assertSame($this->extension, $provider->getExtension());
    }
}
