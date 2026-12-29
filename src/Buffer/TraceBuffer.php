<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Buffer;

use Perfbase\CodeIgniter4\Config\Perfbase as PerfbaseConfig;
use Perfbase\SDK\Exception\PerfbaseException;

/**
 * Finished traces that wait for `php spark perfbase:sync`.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** The ingest refuses the whole request over a longer header. */
    private const HEADER_BYTES = 1024;

    /** Around each payload: two lengths of 4 bytes and the header. */
    private const FRAME_BYTES = self::HEADER_BYTES + 8;

    private static bool $problemReported = false;

    private static int $fullLoggedAt = 0;

    public function __construct(protected PerfbaseConfig $config)
    {
    }

    /**
     * The store of the configured mode, or null when traces are sent at once:
     * in `sync` mode, and when the settings cannot be used.
     *
     * @throws PerfbaseException Only in debug mode, for unusable settings.
     */
    public static function make(PerfbaseConfig $config): ?self
    {
        if ($config->sendingMode === 'database') {
            return new DatabaseBuffer($config);
        }

        $problem = self::problem($config);

        if ($config->sendingMode === 'file' && $problem === null) {
            return new FileBuffer($config);
        }

        if ($problem !== null && !self::$problemReported) {
            self::$problemReported = true;

            if ($config->debug) {
                throw new PerfbaseException($problem);
            }

            self::log($config, $problem);
        }

        return null;
    }

    /**
     * Why the configured mode cannot be used, or null when it can.
     */
    public static function problem(PerfbaseConfig $config): ?string
    {
        if (in_array($config->sendingMode, ['', 'sync', 'database'], true)) {
            return null;
        }

        if ($config->sendingMode !== 'file') {
            return 'unknown sendingMode, using sync. Use sync, database or file.';
        }

        $problem = FileBuffer::pathProblem(FileBuffer::path($config));

        return $problem === null ? null : "bufferPath $problem, using sync.";
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        // CodeIgniter logs a failed query with the arguments of every call, and
        // those hold the trace.
        $arguments = ini_set('zend.exception_ignore_args', '1');

        try {
            if ($this->cachedBytes() + strlen($payload) > $this->maxMegabytes() * 1048576) {
                $this->logFull();

                return;
            }

            $this->write([
                'id' => self::uuid(),
                'w' => $wireVersion,
                'v' => $extensionVersion,
                't' => gmdate('Y-m-d\TH:i:s\Z'),
            ], $payload);
        } catch (\Throwable $exception) {
            $message = sprintf('a trace could not be stored (%s).', self::reason($exception));

            if ($this->config->debug) {
                throw new PerfbaseException($message);
            }

            self::log($this->config, $message);
        } finally {
            $this->close();
            if ($arguments !== false) {
                ini_set('zend.exception_ignore_args', $arguments);
            }
        }
    }

    /**
     * The header of a trace in a request, or null when the ingest could never read it.
     *
     * @param array<string, mixed> $trace
     */
    public static function header(array $trace): ?string
    {
        $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

        return $header === false || strlen($header) > self::HEADER_BYTES ? null : $header;
    }

    /**
     * What may be said about a failure: a database error, for one, quotes the whole trace.
     */
    public static function reason(\Throwable $exception): string
    {
        return $exception instanceof BufferException ? $exception->getMessage() : get_class($exception);
    }

    /**
     * The payload of the trace that came last, left where it is.
     */
    abstract public function newest(): ?string;

    /**
     * Let go of what was opened to store a trace.
     */
    protected function close(): void
    {
    }

    /**
     * What a trace adds to the body of a request, at most.
     */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    public function maxAgeSeconds(): int
    {
        return ($this->config->bufferMaxHours > 0 ? $this->config->bufferMaxHours : 24) * 3600;
    }

    private function maxMegabytes(): float
    {
        return $this->config->bufferMaxMegabytes > 0 ? $this->config->bufferMaxMegabytes : 100;
    }

    /**
     * Logged as an error: CodeIgniter's production setting drops warnings.
     */
    public static function log(PerfbaseConfig $config, string $message): void
    {
        if ($config->logErrors) {
            log_message('error', 'Perfbase: ' . $message);
        }
    }

    /**
     * Add up the size again, so that requests see what was just sent.
     */
    public function renewCachedBytes(): void
    {
        try {
            cache()->save($this->cacheKey('bytes'), ['bytes' => $this->bytes()], 10);
        } catch (\Throwable) {
            // The cache only saves time.
        }
    }

    /**
     * The total size, at most 10 seconds old, so that requests don't add it up
     * each time.
     */
    private function cachedBytes(): int
    {
        try {
            $cached = cache($this->cacheKey('bytes'));
        } catch (\Throwable) {
            return $this->bytes();
        }

        if (is_array($cached) && isset($cached['bytes'])) {
            return (int) $cached['bytes'];
        }

        $bytes = $this->bytes();

        try {
            cache()->save($this->cacheKey('bytes'), ['bytes' => $bytes], 10);
        } catch (\Throwable) {
            // The cache only saves time.
        }

        return $bytes;
    }

    private function logFull(): void
    {
        $cached = false;

        try {
            $cached = (bool) cache($this->cacheKey('full'));
        } catch (\Throwable) {
            // Then once an hour for each process.
        }

        if ($cached || time() - self::$fullLoggedAt < 3600) {
            return;
        }

        self::$fullLoggedAt = time();

        try {
            cache()->save($this->cacheKey('full'), 1, 3600);
        } catch (\Throwable) {
            // As above.
        }

        self::log($this->config, 'the trace buffer is full, new traces are dropped. Is `php spark perfbase:sync` running?');
    }

    private function cacheKey(string $name): string
    {
        return 'perfbase_' . $name . '_' . md5($this->identity());
    }

    /**
     * A random (version 4) UUID.
     */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Which buffer this is, so that two of them never share a cached size.
     */
    abstract protected function identity(): string;

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /**
     * Free again whatever is still claimed with this token.
     */
    abstract public function release(string $token): void;

    /**
     * @param array<int, int|string> $keys
     */
    abstract public function delete(array $keys): void;

    /**
     * Delete unclaimed traces older than the given time, return how many.
     */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}
