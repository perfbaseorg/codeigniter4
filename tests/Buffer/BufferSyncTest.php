<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Buffer;

use Perfbase\CodeIgniter4\Buffer\TraceBuffer;
use Perfbase\CodeIgniter4\Commands\PerfbaseClearCommand;
use Perfbase\CodeIgniter4\Tests\Fixtures\BufferWorld;
use Perfbase\CodeIgniter4\Tests\Fixtures\ScriptedBulkClient;
use Perfbase\CodeIgniter4\Tests\Fixtures\TestSyncCommand;
use PHPUnit\Framework\Attributes\DataProvider;

class BufferSyncTest extends BufferTestCase
{
    private ?ScriptedBulkClient $client = null;

    /**
     * @param (\Closure(array<int, array<string, mixed>>, int): array{int, mixed})|null $script
     * @param array<int|string, mixed> $params
     */
    private function sync(?\Closure $script = null, array $params = []): int
    {
        $command = new TestSyncCommand(service('logger'), service('commands'));
        $command->client = $this->client = new ScriptedBulkClient($script ?? self::accept());
        $this->resetStreamFilterBuffer();

        return (int) $command->run($params);
    }

    private static function accept(): \Closure
    {
        return static fn (array $traces): array => self::answer($traces, static fn (): int => 202);
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     *
     * @return array{int, mixed}
     */
    private static function answer(array $traces, \Closure $status): array
    {
        $results = [];
        foreach ($traces as $i => $trace) {
            $results[] = ['id' => $trace['id'], 'status' => $status($i)];
        }

        return [200, ['results' => $results]];
    }

    /**
     * @return array<int, int>
     */
    private function requestSizes(): array
    {
        return array_map(static fn (array $r): int => count($r['traces']), $this->client->requests ?? []);
    }

    #[DataProvider('backends')]
    public function testWhatIsAcceptedIsSentOnceAndDeleted(string $backend): void
    {
        $this->useBackend($backend);
        $this->buffer()->store("first\0\xff", '1.2.3', 2);
        usleep(1100000);
        $this->buffer()->store('second', '1.2.3', 2);

        $this->assertSame(EXIT_SUCCESS, $this->sync());

        $this->assertStringContainsString('Sent 2 traces.', $this->getStreamFilterBuffer());
        $this->assertSame(0, $this->buffer()->count());
        $request = $this->client->requests[0];
        $this->assertSame('https://ingress.perfbase.cloud/v1/submit', $request['url']);
        $this->assertSame('Bearer test-key', $request['options']['headers']['Authorization']);
        $this->assertSame('application/vnd.perfbase.batch', $request['options']['headers']['Content-Type']);
        $this->assertSame(10, $request['options']['connect_timeout']);
        $this->assertSame(60, $request['options']['timeout']);
        $this->assertArrayNotHasKey('bulkProxy', $request['options']);
        $this->assertSame(["first\0\xff", 'second'], array_column($request['traces'], 'payload'));
        $this->assertSame(['id', 'w', 'v', 't', 'payload'], array_keys($request['traces'][0]));
        $this->assertSame(2, $request['traces'][0]['w']);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function failedRequests(): array
    {
        $cases = [];
        foreach (self::backends() as $name => [$backend]) {
            foreach ([0, 500, 502, 429, 401, 403] as $status) {
                $cases["$name, $status"] = [$backend, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('failedRequests')]
    public function testAFailedRequestKeepsEverythingAndStops(string $backend, int $status): void
    {
        $this->useBackend($backend);
        $this->seed(150);

        $this->assertSame(EXIT_ERROR, $this->sync(static fn (): array => [$status, ['error' => 'no']]));

        $this->assertSame([100], $this->requestSizes());
        $this->assertSame(150, $this->buffer()->count());
        $this->assertSame(1, substr_count($this->perfbaseLogs(), 'traces are kept'));
        // Nothing stays claimed: the next run takes them all.
        $this->assertSame(EXIT_SUCCESS, $this->sync());
        $this->assertSame([100, 50], $this->requestSizes());
        $this->assertSame(0, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function testEachAnswerIsFollowed(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(7);
        $statuses = [202, 400, 413, 415, 422, 429, 503];

        $this->assertSame(EXIT_SUCCESS, $this->sync(
            static fn (array $traces, int $n): array => $n === 1
                ? self::answer($traces, static fn (int $i): int => $statuses[$i])
                : [503, null]
        ));

        $this->assertSame(2, $this->buffer()->count());
        $this->assertSame(4, substr_count($this->perfbaseLogs(), 'the ingest refused trace'));
    }

    #[DataProvider('backends')]
    public function testARequestWithNothingTakenStopsTheRun(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(120);

        $this->assertSame(EXIT_ERROR, $this->sync(
            static fn (array $traces): array => self::answer($traces, static fn (): int => 429)
        ));

        $this->assertSame([100], $this->requestSizes());
        $this->assertSame(120, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function testBatchesStayWithinTheSizeLimit(string $backend): void
    {
        $this->useBackend($backend);
        // Two of these fill 16 MB to the byte, so with what is around them they do not fit together.
        $this->seed(2, 8388608);
        $this->seed(1, 1000);

        $this->assertSame(EXIT_SUCCESS, $this->sync());

        $this->assertSame([1, 2], $this->requestSizes());
        foreach ($this->client->requests as $request) {
            $this->assertLessThanOrEqual(TraceBuffer::BATCH_BYTES, strlen($request['options']['body']));
        }
        $this->assertSame(0, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function testATraceTooLargeOnItsOwnIsDeletedAndDoesNotBlock(string $backend): void
    {
        $this->useBackend($backend, ['bufferMaxMegabytes' => 200]);
        $this->seed(1, TraceBuffer::BATCH_BYTES);
        usleep(1100000);
        $this->seed(1);

        $this->assertSame(EXIT_SUCCESS, $this->sync(
            static fn (array $traces): array => strlen($traces[0]['payload']) > 1000
                ? [413, null]
                : self::answer($traces, static fn (): int => 202)
        ));

        $this->assertSame([1, 1], $this->requestSizes());
        $this->assertSame(0, $this->buffer()->count());
        $this->assertStringContainsString('(413), it is deleted.', $this->perfbaseLogs());
    }

    #[DataProvider('backends')]
    public function testA413ForSeveralTracesKeepsThem(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(3);

        $this->assertSame(EXIT_ERROR, $this->sync(static fn (): array => [413, null]));
        $this->assertSame(3, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function testTooOldTracesAreDeletedUnsent(string $backend): void
    {
        $this->useBackend($backend, ['bufferMaxHours' => 1]);
        $this->seed(2);
        $this->age(7200);
        $this->seed(1);

        $this->assertSame(EXIT_SUCCESS, $this->sync());

        $this->assertSame([1], $this->requestSizes());
        $this->assertStringContainsString('deleted 2 traces that were too old', $this->perfbaseLogs());
    }

    #[DataProvider('backends')]
    public function testADamagedTraceIsRemovedAndDoesNotBlock(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(1);
        if ($backend === 'file') {
            $file = (string) glob($this->directory . '/traces/*.trace')[0];
            $now = sprintf('%016d', (time() - 60) * 1000000);
            file_put_contents($this->directory . "/traces/$now-00000000-0000-4000-8000-000000000000.trace", "not a header\npayload");
            file_put_contents($this->directory . "/traces/$now-00000000-0000-4000-8000-000000000001.trace", '');
            copy($file, $this->directory . '/traces/9999999999999999-00000000-0000-4000-8000-000000000002.trace');
        } else {
            $row = ['extension_version' => '1', 'wire_version' => 1, 'created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)];
            $this->connection()->table('perfbase_traces')->insert($row + ['uuid' => 'a', 'payload' => '%%% not base64', 'size' => 5]);
            $this->connection()->table('perfbase_traces')->insert($row + ['uuid' => 'b', 'payload' => base64_encode('cut'), 'size' => 5000]);
        }

        $this->assertSame(EXIT_SUCCESS, $this->sync());

        $this->assertStringContainsString('removed 2 damaged traces.', $this->perfbaseLogs());
        $this->assertSame(0, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function testClaimedTracesAreLeftAloneUntilTheClaimRunsOut(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(2);
        $this->assertCount(2, $this->buffer()->claim('otherrun')['traces']);

        $this->assertNull($this->buffer()->claim('second'));
        $this->assertSame(EXIT_SUCCESS, $this->sync());
        $this->assertSame([], $this->requestSizes());

        $this->expireClaims();
        $this->assertSame(EXIT_SUCCESS, $this->sync());
        $this->assertSame([2], $this->requestSizes());
    }

    #[DataProvider('backends')]
    public function testWithoutAnApiKeyTheTracesAreKept(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(1);
        $this->config->apiKey = ' ';

        $this->assertSame(EXIT_ERROR, $this->sync());
        $this->assertSame([], $this->requestSizes());
        $this->assertSame(1, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function testDryRunOnlyCounts(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(3);

        $this->assertSame(EXIT_SUCCESS, $this->sync(null, ['dry-run' => null]));

        $this->assertStringContainsString(
            sprintf('3 traces waiting (%d bytes).', $this->buffer()->bytes()),
            $this->getStreamFilterBuffer()
        );
        $this->assertSame([], $this->requestSizes());
        $this->assertSame(3, $this->buffer()->count());
    }

    #[DataProvider('backends')]
    public function testNothingWaitingIsNotAnError(string $backend): void
    {
        $this->useBackend($backend);

        $this->assertSame(EXIT_SUCCESS, $this->sync());
        $this->assertStringContainsString('Sent 0 traces.', $this->getStreamFilterBuffer());
    }

    public function testInSyncModeThereIsNothingToSend(): void
    {
        $this->config = BufferWorld::config([]);
        BufferWorld::install($this->config, null);

        $this->assertSame(EXIT_SUCCESS, $this->sync());
        $this->assertStringContainsString('nothing is buffered', $this->getStreamFilterBuffer());
        $this->assertSame([], $this->requestSizes());
    }

    public function testUnusableSettingsFailTheCommand(): void
    {
        $this->config = BufferWorld::config(['sendingMode' => 'nonsense']);
        BufferWorld::install($this->config, null);

        $this->assertSame(EXIT_ERROR, $this->sync());
    }

    public function testAMissingTableFailsTheRunAndSaysSoWithoutContent(): void
    {
        $this->useBackend('sqlite');
        $this->connection()->query('DROP TABLE perfbase_traces');

        $this->assertSame(EXIT_ERROR, $this->sync());
        $this->assertStringContainsString('sending failed (', $this->perfbaseLogs());
    }

    #[DataProvider('backends')]
    public function testClearAsksFirst(string $backend): void
    {
        $this->useBackend($backend);
        $this->seed(3);
        $command = new class (service('logger'), service('commands')) extends PerfbaseClearCommand {
            public bool $answer = false;

            protected function confirm(string $question): bool
            {
                return $this->answer;
            }
        };

        $this->assertSame(EXIT_SUCCESS, $command->run([]));
        $this->assertSame(3, $this->buffer()->count());

        $command->answer = true;
        $this->assertSame(EXIT_SUCCESS, $command->run([]));
        $this->assertSame(0, $this->buffer()->count());

        $this->seed(2);
        $command->answer = false;
        $this->assertSame(EXIT_SUCCESS, $command->run(['force' => null]));
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function headerStores(): array
    {
        return ['sqlite' => ['sqlite'], 'file' => ['file']];
    }

    #[DataProvider('headerStores')]
    public function testATraceWithAHeaderTheIngestCannotReadIsDropped(string $backend): void
    {
        $this->useBackend($backend);
        $this->buffer()->store('trace-0', '1.0.0', 1);
        $this->buffer()->store('trace-1', '1.0.0', 1);
        $this->buffer()->store('long', str_repeat('9', 2000), 1);
        $bad = 1;
        if ($backend === 'sqlite') {
            // Not UTF-8, so no JSON can be made of it. A file cannot hold this and still be read.
            $this->buffer()->store('bytes', '1.0.0', 1);
            $this->connection()->table('perfbase_traces')
                ->set('extension_version', "1.0\xff")->where('payload', base64_encode('bytes'))->update();
            $bad++;
        }

        // As the real ingest: a header over 1 KB fails the request, one that is not JSON its trace.
        $this->assertSame(EXIT_SUCCESS, $this->sync(function (array $traces, int $number): array {
            $body = (string) $this->client->requests[$number - 1]['options']['body'];
            $offset = 4;
            foreach ($traces as $trace) {
                $length = unpack('N', substr($body, $offset, 4))[1];
                if ($length > 1024) {
                    return [400, null];
                }
                $offset += 8 + $length + strlen($trace['payload']);
            }

            return [200, ['results' => array_map(static fn (array $trace): array => isset($trace['id'])
                ? ['id' => $trace['id'], 'status' => 202]
                : ['id' => '', 'status' => 400], $traces)]];
        }));

        $this->assertSame(['trace-0', 'trace-1'], array_column($this->client->requests[0]['traces'], 'payload'));
        $this->assertSame(0, $this->buffer()->count());
        $this->assertStringContainsString("removed $bad damaged traces.", $this->perfbaseLogs());
        $this->assertStringNotContainsString('refused', $this->perfbaseLogs());
    }

    public function testTheAdviceOfAFolderThatCannotBeReadReachesTheOperator(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read every folder.');
        }
        $this->useBackend('file');
        $this->buffer()->store('secretPayload', '1.0.0', 1);
        chmod($this->directory . '/traces', 0);

        try {
            foreach ([[], ['dry-run' => null]] as $params) {
                (new \ReflectionProperty(\CodeIgniter\Test\TestLogger::class, 'op_logs'))->setValue(null, []);
                $this->assertSame(EXIT_ERROR, $this->sync(null, $params));

                foreach ([$this->getStreamFilterBuffer(), $this->perfbaseLogs()] as $shown) {
                    $this->assertStringContainsString('Run `perfbase:sync` as the user of your app.', $shown);
                    $this->assertStringNotContainsString('secretPayload', $shown);
                }
            }
        } finally {
            chmod($this->directory . '/traces', 0700);
        }
    }

    private function age(int $seconds): void
    {
        if ($this->backend === 'file') {
            foreach ((array) glob($this->directory . '/traces/*.trace') as $file) {
                $lines = explode("\n", (string) file_get_contents((string) $file), 2);
                $header = (array) json_decode($lines[0], true);
                $header['t'] = gmdate('Y-m-d\TH:i:s\Z', time() - $seconds);
                file_put_contents((string) $file, json_encode($header) . "\n" . $lines[1]);
                touch((string) $file, time() - $seconds);
                $name = sprintf('%016d', (time() - $seconds) * 1000000) . substr(basename((string) $file), 16);
                rename((string) $file, dirname((string) $file) . '/' . $name);
            }
        } else {
            $this->connection()->table('perfbase_traces')->set('created_at', gmdate('Y-m-d\TH:i:s\Z', time() - $seconds))->where('id >', 0)->update();
        }
    }

    private function expireClaims(): void
    {
        if ($this->backend === 'file') {
            foreach ((array) glob($this->directory . '/traces/*.claim-*') as $file) {
                rename((string) $file, (string) preg_replace('/\.claim-\d+-/', '.claim-1-', (string) $file));
            }
        } else {
            $this->connection()->table('perfbase_traces')->set('claimed_until', 1)->where('claim IS NOT NULL')->update();
        }
    }
}
