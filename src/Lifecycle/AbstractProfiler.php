<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Lifecycle;

use Perfbase\CodeIgniter4\Buffer\TraceBuffer;
use Perfbase\CodeIgniter4\Config\Perfbase;
use Perfbase\CodeIgniter4\Runtime\PerfbaseClientProvider;
use Perfbase\CodeIgniter4\Support\ErrorHandler;
use Perfbase\SDK\Perfbase as PerfbaseClient;

abstract class AbstractProfiler
{
    protected PerfbaseClientProvider $clientProvider;
    protected ErrorHandler $errorHandler;
    protected Perfbase $config;

    /** @var array<string, string> */
    protected array $attributes = [];

    protected string $spanName;

    /** @var array<int, string>|null The traces of capture() while it runs. */
    private static ?array $captured = null;

    private ?PerfbaseClient $client = null;
    private bool $started = false;

    public function __construct(
        string $spanName,
        PerfbaseClientProvider $clientProvider,
        ErrorHandler $errorHandler,
        Perfbase $config
    ) {
        $this->spanName = $spanName;
        $this->clientProvider = $clientProvider;
        $this->errorHandler = $errorHandler;
        $this->config = $config;
    }

    public function startProfiling(): void
    {
        if ($this->started) {
            return;
        }

        $claimed = false;

        try {
            // Decide before touching the SDK: a disabled or filtered context must
            // not build a client (which fails and logs when no API key is set).
            if ((self::$captured === null && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
                return;
            }

            $this->client = $this->clientProvider->getClient();
            if ($this->client === null) {
                return;
            }

            if (!$this->client->isExtensionAvailable()) {
                return;
            }

            if (!$this->clientProvider->claimTrace($this)) {
                return;
            }

            $claimed = true;
            $this->client->startTraceSpan($this->spanName);
            $this->setDefaultAttributes();
            $this->started = true;
        } catch (\Throwable $throwable) {
            $this->started = false;
            if ($claimed) {
                $this->clearTrace();
            }
            $this->errorHandler->handle($throwable, 'start_profiling');
        }
    }

    public function stopProfiling(): void
    {
        if (!$this->started || $this->client === null) {
            return;
        }

        try {
            foreach ($this->attributes as $key => $value) {
                $this->client->setAttribute($key, $value);
            }

            if (!$this->client->stopTraceSpan($this->spanName)) {
                return;
            }

            if (!$this->shouldSubmitTrace()) {
                return;
            }

            if (self::$captured !== null) {
                self::$captured[] = $this->takeTrace($this->client)['payload'];

                return;
            }

            $buffer = TraceBuffer::make($this->config);
            if ($buffer !== null) {
                $trace = $this->takeTrace($this->client);
                $buffer->store($trace['payload'], $trace['version'], $trace['wire']);

                return;
            }

            $result = $this->client->submitTrace();
            if (!$result->isSuccess()) {
                $this->errorHandler->handle(
                    new \RuntimeException(sprintf(
                        'Trace submission failed (%s): %s',
                        $result->getStatus(),
                        $result->getMessage()
                    )),
                    'submit_trace'
                );
            }
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'stop_profiling');
        } finally {
            $this->clearTrace();
        }
    }

    /**
     * Run something and return its traces instead of sending them. Nothing is
     * left out by the sample rate.
     *
     * @internal
     * @return array<int, string>
     */
    public static function capture(callable $run): array
    {
        self::$captured = [];

        try {
            $run();

            return self::$captured ?? [];
        } finally {
            self::$captured = null;
        }
    }

    /**
     * Take the finished trace from the extension. The caller clears the trace,
     * also when this fails.
     *
     * @return array{payload: string, version: string, wire: int}
     */
    private function takeTrace(PerfbaseClient $client): array
    {
        $extension = $this->clientProvider->getExtension();

        // As submitTrace() does, so that both ways record the same.
        $client->setAttribute('feature_flags', (string) $extension->getFlags());
        $payload = $client->getTraceData();
        $version = $extension->getVersion();
        $wireVersion = $extension->getWireVersion();

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new \RuntimeException('Extension returned no usable trace');
        }

        return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
    }

    /**
     * Drops a started trace without submitting it, for a lifecycle that ends
     * without being stopped. Does nothing when this profiler holds no trace.
     */
    public function discard(): void
    {
        if ($this->started) {
            $this->clearTrace();
        }
    }

    private function clearTrace(): void
    {
        $this->started = false;

        try {
            if ($this->client !== null) {
                $this->client->reset();
            }
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'reset_trace');
        } finally {
            $this->clientProvider->releaseTrace($this);
        }
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
    }

    /**
     * Records the class name only: messages can hold personal data and secrets.
     */
    public function setException(\Throwable $throwable): void
    {
        $this->setAttribute('exception', get_debug_type($throwable));
    }

    public function setExitCode(int $exitCode): void
    {
        $this->setAttribute('exit_code', (string) $exitCode);
    }

    public function hasStarted(): bool
    {
        return $this->started;
    }

    protected function setDefaultAttributes(): void
    {
        $this->setAttributes([
            'hostname' => gethostname() ?: '',
            'environment' => defined('ENVIRONMENT') ? (string) ENVIRONMENT : '',
            'app_version' => $this->config->appVersion,
            'php_version' => phpversion() ?: '',
        ]);
    }

    protected function passesSampleRateCheck(): bool
    {
        $sampleRate = $this->config->sampleRate;

        if ($sampleRate < 0.0 || $sampleRate > 1.0) {
            throw new \RuntimeException('Configured perfbase sampleRate must be between 0.0 and 1.0.');
        }

        if ($sampleRate === 1.0) {
            return true;
        }

        if ($sampleRate === 0.0) {
            return false;
        }

        return (mt_rand() / mt_getrandmax()) <= $sampleRate;
    }

    abstract protected function shouldProfile(): bool;

    protected function shouldSubmitTrace(): bool
    {
        return true;
    }
}
