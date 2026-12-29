<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use Config\App;
use Perfbase\CodeIgniter4\Buffer\TraceBuffer;
use Perfbase\CodeIgniter4\Config\Perfbase as PerfbaseConfig;
use Perfbase\CodeIgniter4\Support\BulkRequest;
use Perfbase\SDK\Config;
use RuntimeException;

/**
 * `php spark perfbase:sync`: send the buffered traces in bulk. Never profiled.
 */
class PerfbaseSyncCommand extends BaseCommand
{
    private const RUN_SECONDS = 50;

    /** A request holds up to 16 MB. With the run above it stays within the claim. */
    private const UPLOAD_SECONDS = 60;

    /** The ingest will never take such a trace, so it is not kept. */
    private const REFUSED = [400, 413, 415, 422];

    protected $group = 'Perfbase';
    protected $name = 'perfbase:sync';
    protected $description = 'Send the buffered traces to Perfbase.';
    protected $usage = 'perfbase:sync [--dry-run]';
    protected $options = [
        '--dry-run' => 'Show what is waiting and send nothing.',
    ];

    public function run(array $params)
    {
        $config = $this->perfbaseConfig();

        try {
            $problem = TraceBuffer::problem($config);
            if ($problem !== null) {
                return $this->failed($config, $problem);
            }

            $buffer = TraceBuffer::make($config);
            if ($buffer === null) {
                CLI::write('Traces are sent at once (sending mode "sync"), nothing is buffered.');

                return EXIT_SUCCESS;
            }

            if (array_key_exists('dry-run', $params) || CLI::getOption('dry-run')) {
                CLI::write(sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes()));

                return EXIT_SUCCESS;
            }

            return $this->sendWaiting($config, $buffer);
        } catch (\Throwable $throwable) {
            return $this->failed($config, sprintf('sending failed (%s), the traces are kept.', get_class($throwable)));
        }
    }

    protected function perfbaseConfig(): PerfbaseConfig
    {
        return config('Perfbase');
    }

    protected function sdkConfig(PerfbaseConfig $config): Config
    {
        return Config::fromArray([
            'api_key' => $config->apiKey,
            'api_url' => $config->apiUrl,
            'flags' => $config->flags,
            'timeout' => $config->timeout,
            'proxy' => $config->proxy,
        ]);
    }

    protected function httpClient(): CURLRequest
    {
        $app = config(App::class);

        return new BulkRequest($app, new URI(), new Response($app), []);
    }

    private function sendWaiting(PerfbaseConfig $config, TraceBuffer $buffer): int
    {
        if (trim($config->apiKey) === '') {
            return $this->failed($config, 'no API key is set, the traces are kept.');
        }

        $sdk = $this->sdkConfig($config);
        $started = time();
        $token = bin2hex(random_bytes(16));
        $sent = 0;

        $expired = $buffer->expire(time() - $buffer->maxAgeSeconds());
        if ($expired > 0) {
            TraceBuffer::log($config, sprintf('deleted %d traces that were too old to send.', $expired));
        }

        try {
            while (time() - $started < self::RUN_SECONDS && ($batch = $buffer->claim($token)) !== null) {
                if ($batch['damaged'] > 0) {
                    TraceBuffer::log($config, sprintf('removed %d damaged traces.', $batch['damaged']));
                }

                // Move, do not copy: sendBatch() frees each payload as it goes.
                $traces = $batch['traces'];
                unset($batch);

                if ($traces === []) {
                    continue;
                }

                $done = $this->sendBatch($config, $sdk, $buffer, $traces);
                if ($done === null) {
                    return EXIT_ERROR;
                }
                $sent += $done;
            }
        } finally {
            // What was not accepted waits for the next run.
            $buffer->release($token);
            $buffer->renewCachedBytes();
        }

        CLI::write(sprintf('Sent %d traces.', $sent));

        return EXIT_SUCCESS;
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     *
     * @return int|null Accepted traces, or null when the run has to stop
     */
    private function sendBatch(PerfbaseConfig $config, Config $sdk, TraceBuffer $buffer, array &$traces): ?int
    {
        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $sdk->getApiKey(),
                'Content-Type' => 'application/vnd.perfbase.batch',
                // No "100 Continue" round before the body.
                'Expect' => '',
            ],
            'body' => $this->body($traces),
            // The configured timeout is made for one trace: here it bounds the connecting only.
            'connect_timeout' => $sdk->getTimeout(),
            'timeout' => self::UPLOAD_SECONDS,
            'allow_redirects' => false,
            'http_errors' => false,
        ];
        if ($sdk->getProxy() !== null) {
            $options['bulkProxy'] = $sdk->getProxy();
        }

        try {
            $response = $this->httpClient()->request('POST', rtrim($sdk->getApiUrl(), '/') . '/v1/submit', $options);
            $status = $response->getStatusCode();
            $json = $status === 200 ? json_decode((string) $response->getBody(), true) : null;
        } catch (\Throwable) {
            $this->failed($config, 'no answer from the ingest, the traces are kept.');

            return null;
        }
        unset($options);

        $results = is_array($json) ? ($json['results'] ?? null) : null;

        // A trace too large even on its own can never be sent, and would block the rest.
        if ($status === 413 && count($traces) === 1) {
            $results = [['id' => array_values($traces)[0]['id'], 'status' => 413]];
        }

        if (!is_array($results)) {
            $this->failed($config, sprintf('the ingest answered %d, the traces are kept.', $status));

            return null;
        }

        $statuses = array_column($results, 'status', 'id');
        $accepted = [];
        $refused = [];

        foreach ($traces as $trace) {
            $answer = $statuses[$trace['id']] ?? null;

            if ($answer === 202) {
                $accepted[] = $trace['key'];
            } elseif (in_array($answer, self::REFUSED, true)) {
                $refused[] = $trace['key'];
                TraceBuffer::log($config, sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $answer));
            }
        }

        $buffer->delete(array_merge($accepted, $refused));

        // Nothing got through: more requests would only get the same answer.
        if ($accepted === [] && $refused === []) {
            $this->failed($config, 'the ingest took no trace, they are kept.');

            return null;
        }

        return count($accepted);
    }

    /**
     * The request body, built in a stream that goes to disk beyond 2 MB and
     * read once, as CURLRequest takes a string. Each payload is let go once
     * written, so it is never held twice.
     *
     * @param array<int, array<string, mixed>> $traces
     */
    private function body(array &$traces): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('No room to build the request');
        }

        $write = static function (string $bytes) use ($stream): void {
            if (@fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('No room to build the request');
            }
        };

        try {
            $write('PBB1');
            foreach ($traces as $i => $trace) {
                $header = (string) json_encode([
                    'id' => $trace['id'],
                    'w' => $trace['w'],
                    'v' => $trace['v'],
                    't' => $trace['t'],
                ]);
                $write(pack('N', strlen($header)) . $header . pack('N', strlen($trace['payload'])));
                $write($trace['payload']);
                unset($traces[$i]['payload'], $trace);
            }
            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private function failed(PerfbaseConfig $config, string $message): int
    {
        TraceBuffer::log($config, $message);
        CLI::error('Perfbase: ' . $message);

        return EXIT_ERROR;
    }
}
