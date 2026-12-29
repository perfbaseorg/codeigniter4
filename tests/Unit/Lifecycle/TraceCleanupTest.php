<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Unit\Lifecycle;

use Perfbase\CodeIgniter4\Config\Perfbase;
use Perfbase\CodeIgniter4\Support\ErrorHandler;
use Perfbase\CodeIgniter4\Tests\Fixtures\CollectingExtension;
use Perfbase\CodeIgniter4\Tests\Fixtures\ScriptedHttpClient;
use Perfbase\CodeIgniter4\Tests\Fixtures\TestPerfbaseClientProvider;
use Perfbase\CodeIgniter4\Tests\Fixtures\TestProfiler;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase as PerfbaseClient;
use Perfbase\SDK\SubmitResult;
use PHPUnit\Framework\TestCase;

final class TraceCleanupTest extends TestCase
{
    private CollectingExtension $extension;
    private ScriptedHttpClient $http;
    private TestPerfbaseClientProvider $provider;

    protected function setUp(): void
    {
        $this->extension = new CollectingExtension();
        $this->http = new ScriptedHttpClient();
        $config = Config::fromArray(['api_key' => 'test-key']);
        $this->provider = new TestPerfbaseClientProvider(
            new PerfbaseClient($config, $this->extension, new ApiClient($config, $this->http))
        );
    }

    public function testRefusedUploadDoesNotCarryIntoTheNextTrace(): void
    {
        $this->http->responses = [
            SubmitResult::retryableFailure(429, 'rate limited'),
            SubmitResult::success(),
        ];

        $this->assertSecondTraceHoldsOnlyItsOwnData();
    }

    public function testThrowingUploadDoesNotCarryIntoTheNextTrace(): void
    {
        $this->http->responses = [new \RuntimeException('connection lost'), SubmitResult::success()];

        $this->assertSecondTraceHoldsOnlyItsOwnData();
    }

    public function testExceptionMessageNeverReachesTheTrace(): void
    {
        $profiler = $this->profiler();
        $profiler->startProfiling();
        $profiler->setException(new \InvalidArgumentException('No user markerA1@example.test with tok_markerB2abc'));
        $profiler->stopProfiling();

        $attributes = $this->http->traces[0]['attributes'];
        $encoded = (string) json_encode($attributes);
        self::assertStringNotContainsString('markerA1', $encoded);
        self::assertStringNotContainsString('tok_markerB2', $encoded);
        self::assertSame(\InvalidArgumentException::class, $attributes['exception']);
    }

    public function testTraceIsClearedWhenSettingAnAttributeThrows(): void
    {
        $profiler = $this->profiler();
        $profiler->startProfiling();
        $this->extension->attributeFailure = new \RuntimeException('attribute boom');
        $profiler->stopProfiling();

        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
        self::assertTrue($this->provider->claimTrace($this));
    }

    public function testTraceIsClearedWhenStartingFailsHalfWay(): void
    {
        $config = $this->config();
        $profiler = new class($this->provider, new ErrorHandler(false, false), $config) extends TestProfiler {
            protected function setDefaultAttributes(): void
            {
                throw new \RuntimeException('resolver boom');
            }
        };
        $profiler->startProfiling();

        self::assertFalse($profiler->hasStarted());
        self::assertSame([], $this->extension->calls);
        self::assertTrue($this->provider->claimTrace($this));
    }

    public function testInnerProfilerLeavesTheOuterTraceAlone(): void
    {
        $outer = $this->profiler();
        $outer->startProfiling();
        $outer->setAttribute('job', 'outer');

        $inner = $this->profiler();
        $inner->startProfiling();
        $inner->setAttribute('job', 'inner');
        $inner->stopProfiling();
        $inner->discard();

        $outer->stopProfiling();

        self::assertFalse($inner->hasStarted());
        self::assertCount(1, $this->http->traces);
        self::assertSame(['test'], $this->http->traces[0]['calls']);
        self::assertSame('outer', $this->http->traces[0]['attributes']['job']);
    }

    private function assertSecondTraceHoldsOnlyItsOwnData(): void
    {
        $first = $this->profiler();
        $first->startProfiling();
        $first->setAttribute('user_id', 'first-user');
        $first->stopProfiling();

        $second = $this->profiler();
        $second->startProfiling();
        $second->stopProfiling();

        self::assertCount(2, $this->http->traces);
        self::assertSame(['test'], $this->http->traces[1]['calls']);
        self::assertArrayNotHasKey('user_id', $this->http->traces[1]['attributes']);
    }

    private function profiler(): TestProfiler
    {
        return new TestProfiler($this->provider, new ErrorHandler(false, false), $this->config());
    }

    private function config(): Perfbase
    {
        $config = new Perfbase();
        $config->enabled = true;
        $config->apiKey = 'test-key';
        $config->sampleRate = 1.0;

        return $config;
    }
}
