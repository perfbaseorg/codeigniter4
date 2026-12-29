<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Buffer;

use CodeIgniter\Config\Services;
use Perfbase\CodeIgniter4\Commands\PerfbaseShowCommand;
use Perfbase\CodeIgniter4\Runtime\ActiveLifecycleRegistry;
use Perfbase\CodeIgniter4\Runtime\PerfbaseClientProvider;
use Perfbase\CodeIgniter4\Support\ErrorHandler;
use Perfbase\CodeIgniter4\Support\TraceText;
use Perfbase\CodeIgniter4\Tests\Fixtures\BufferWorld;
use Perfbase\CodeIgniter4\Tests\Fixtures\Commands\ImportCommand;
use Perfbase\CodeIgniter4\Tests\Fixtures\RecordingSdkHttp;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class ShowCommandTest extends BufferTestCase
{
    private RecordingSdkHttp $sdkHttp;

    protected function setUp(): void
    {
        parent::setUp();

        ImportCommand::$extension = $this->extension;
        $this->sdkHttp = new RecordingSdkHttp();
    }

    protected function tearDown(): void
    {
        ImportCommand::$extension = null;

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array
    {
        return ['sync' => ['sync'], 'sqlite' => ['sqlite'], 'file' => ['file']];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stores(): array
    {
        return ['sqlite' => ['sqlite'], 'file' => ['file']];
    }

    #[DataProvider('modes')]
    public function testRunsACommandAndPrintsItsTraceUnsent(string $mode): void
    {
        $this->mode($mode, ['sampleRate' => 0.0]);

        [$status, $text] = $this->show(['run' => 'orders:import --limit 5']);

        $this->assertSame(3, $status, 'The status of the command itself');
        $this->assertStringContainsString('imported', $text);
        $this->assertStringContainsString('calls: cli, import of 5 and 5', $text);
        $this->assertStringContainsString('  action: orders:import', $text);
        $this->assertStringContainsString('  exit_code: 3', $text);
        $this->assertSame(1, substr_count($text, 'attributes:'), 'show itself is not recorded');
        $this->assertSame([], $this->sdkHttp->bodies, 'Nothing is sent');
        if ($mode !== 'sync') {
            $this->assertSame(0, $this->buffer()->count(), 'Nothing is kept');
        }
        $this->assertSame([], $this->extension->calls, 'Nothing is left for the next trace');
    }

    public function testRunWrittenWithAnEqualsSignIsReadToo(): void
    {
        $this->mode('sync');

        [$status, $text] = $this->show(['run=orders:import --limit 5' => null]);

        $this->assertSame(3, $status, $text);
        $this->assertStringContainsString('import of 5 and 5', $text);
    }

    public function testRunWithoutACommandIsRefused(): void
    {
        $this->mode('sync');

        [$status, $text] = $this->show(['run' => null]);

        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString('Name a command', $text);
    }

    public function testAnUnknownCommandIsNamed(): void
    {
        $this->mode('sync');

        [$status, $text] = $this->show(['run' => 'orders:export']);

        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString('orders:export', $text);
        $this->assertStringNotContainsString('Nothing was recorded', $text);
    }

    public function testACommandThatIsLeftOutIsNamedAsSuch(): void
    {
        $this->mode('sync', ['excludeConsole' => ['orders:*']]);

        [$status, $text] = $this->show(['run' => 'orders:import']);

        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString('Nothing was recorded', $text);
    }

    public function testACommandThatThrowsIsPrintedAndLeavesNothingBehind(): void
    {
        $this->mode('sync');

        $this->resetStreamFilterBuffer();
        try {
            $this->commands()->run('perfbase:show', ['run' => 'orders:import --throw']);
            $this->fail('The exception of the command is passed on');
        } catch (\RuntimeException $exception) {
            $this->assertSame('the import broke', $exception->getMessage());
        }
        $text = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('  exception: RuntimeException', $text);
        $this->assertSame([], $this->sdkHttp->bodies);
        $this->assertSame([], $this->extension->calls);

        $this->commands()->run('orders:import', []);
        $this->assertCount(1, $this->sdkHttp->bodies);
    }

    public function testTracesAreSentAgainAfterwards(): void
    {
        $this->mode('sync');
        $this->show(['run' => 'orders:import --limit 9']);

        $this->commands()->run('orders:import', []);

        $this->assertCount(1, $this->sdkHttp->bodies);
        $this->assertStringNotContainsString('import of 9', $this->sdkHttp->bodies[0]);
    }

    #[DataProvider('stores')]
    public function testPrintsTheNewestWaitingTraceAndLeavesIt(string $mode): void
    {
        $this->mode($mode);
        $this->assertStringContainsString('No trace is waiting', $this->show()[1]);

        $this->buffer()->store('{"formatVersion":2,"attributes":{"action":"older"}}', '1.0.0', 1);
        usleep(2000);
        $this->buffer()->store('{"formatVersion":2,"attributes":{"action":"newer"}}', '1.0.0', 1);

        [$status, $text] = $this->show();

        $this->assertSame(EXIT_SUCCESS, $status);
        $this->assertStringContainsString('action: newer', $text);
        $this->assertStringNotContainsString('older', $text);
        $this->assertSame(2, $this->buffer()->count());
        $batch = $this->buffer()->claim('looking');
        $this->assertCount(2, $batch['traces'] ?? [], 'Unclaimed and undamaged');
    }

    #[DataProvider('databases')]
    public function testTheNewestOfLargeTracesOnEveryDatabase(string $backend): void
    {
        $this->useBackend($backend);
        foreach (['a', 'b', 'c'] as $letter) {
            $this->buffer()->store(str_repeat($letter, 3 * 1048576), '1.0.0', 1);
        }

        $this->assertSame(str_repeat('c', 3 * 1048576), $this->buffer()->newest());
        $this->assertSame(3, $this->buffer()->count());
    }

    public function testNothingWaitsWhenTracesAreSentAtOnce(): void
    {
        $this->mode('sync');

        [$status, $text] = $this->show();

        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString('--run ', $text);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnExtensionThatCannotDecodeIsNamed(): void
    {
        $this->mode('sync');

        [$status, $text] = $this->show(['run' => 'orders:import'], false);

        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString('Update it', $text);
        $this->assertStringNotContainsString('imported', $text);
    }

    public function testATraceOfTheInstalledExtensionReadsAsText(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            $this->markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real', 0);
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        $this->assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        $this->assertStringContainsString('calls of "real":', $text);
        $this->assertStringContainsString('usleep', $text);
    }

    public function testATraceReadsAsText(): void
    {
        $lines = [];
        foreach (TraceText::lines([
            'formatVersion' => 2,
            'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
            'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => false, 'line' => null]]],
            'histogram' => ['timeMs' => [0, 25]],
            'processes' => [],
            'spans' => ['http' => [
                ['name' => 'main', 'depth' => 0],
                [
                    'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
                    'details' => ['query' => 'SELECT <info>?</info>'],
                    'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
                    'callSite' => ['file' => '/app/a.php', 'line' => 3],
                ],
            ]],
        ]) as $line) {
            $lines[] = $line;
        }

        $this->assertSame([
            'formatVersion: 2',
            'attributes:',
            '  action: GET / [31mx',
            '  empty: ',
            'exceptions:',
            '  count: 1',
            '  samples:',
            '    0:',
            '      class: A',
            '      handled: no',
            '      line: none',
            'histogram:',
            '  timeMs: 0, 25',
            'processes:',
            '',
            'calls of "http":',
            '  main',
            '    PDO::query  2 x  1.500 ms',
            '        file: /app/a.php',
            '        line: 3',
            '        query: SELECT <info>?</info>',
            '        rows:',
            '          count: 2',
            '          sum: 7',
        ], $lines);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function mode(string $mode, array $settings = []): void
    {
        if ($mode === 'sync') {
            $this->config = BufferWorld::config($settings);
            BufferWorld::install($this->config, null);
        } else {
            $this->useBackend($mode, $settings);
        }

        // As the application has them, with the test's extension and no network.
        $handler = new ErrorHandler(false, true);
        Services::injectMock('perfbaseClientProvider', new PerfbaseClientProvider(
            $this->config,
            $handler,
            fn (Config $sdk): Perfbase => new Perfbase($sdk, $this->extension, new ApiClient($sdk, $this->sdkHttp)),
            $this->extension
        ));
        Services::injectMock('perfbaseLifecycleRegistry', new ActiveLifecycleRegistry());

        $commands = $this->commands();
        $map = [];
        foreach (['orders:import' => ImportCommand::class, 'perfbase:show' => PerfbaseShowCommand::class] as $name => $class) {
            $map[$name] = ['class' => $class, 'file' => __FILE__, 'group' => 'Tests', 'description' => $name];
        }
        (new \ReflectionProperty(\CodeIgniter\CLI\Commands::class, 'commands'))->setValue($commands, $map);
    }

    private function commands(): \CodeIgniter\CLI\Commands
    {
        return service('commands');
    }

    /**
     * Through the application's command runner, with its events.
     *
     * @param array<int|string, string|null> $params
     * @return array{int, string}
     */
    private function show(array $params = [], bool $withDecoder = true): array
    {
        $GLOBALS['perfbase_test_no_decoder'] = !$withDecoder;
        require_once dirname(__DIR__) . '/Fixtures/decode.php';

        $this->resetStreamFilterBuffer();
        $status = (int) $this->commands()->run('perfbase:show', $params);

        return [$status, $this->getStreamFilterBuffer()];
    }
}
