<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\URI;
use Config\App;
use Perfbase\CodeIgniter4\Support\BulkRequest;
use RuntimeException;

/**
 * Answers the bulk requests from a script instead of the network.
 */
class ScriptedBulkClient extends BulkRequest
{
    /** @var array<int, array{url: string, options: array<string, mixed>, traces: array<int, array<string, mixed>>}> */
    public array $requests = [];

    /**
     * @param \Closure(array<int, array<string, mixed>>, int): array{int, mixed} $script
     *        Gets the traces and the number of the request, returns status and JSON;
     *        a status of 0 is no answer at all.
     */
    public function __construct(private \Closure $script)
    {
        parent::__construct(new App(), new URI(), new Response(new App()), []);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request($method, string $url, array $options = []): ResponseInterface
    {
        $traces = self::parse((string) $options['body']);
        $this->requests[] = ['url' => $url, 'options' => $options, 'traces' => $traces];

        [$status, $json] = ($this->script)($traces, count($this->requests));
        if ($status === 0) {
            throw new RuntimeException('Could not resolve host');
        }

        return (new Response(new App()))->setStatusCode($status)->setBody((string) json_encode($json));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function parse(string $body): array
    {
        if (substr($body, 0, 4) !== 'PBB1') {
            throw new RuntimeException('Not a batch');
        }

        $offset = 4;
        $next = static function () use ($body, &$offset): string {
            $length = unpack('N', substr($body, $offset, 4))[1];
            $part = substr($body, $offset + 4, $length);
            $offset += 4 + $length;
            if (strlen($part) !== $length) {
                throw new RuntimeException('Cut off');
            }

            return $part;
        };

        $traces = [];
        while ($offset < strlen($body)) {
            $header = (array) json_decode($next(), true);
            $payload = $next();
            $traces[] = $header + ['payload' => $payload];
        }

        return $traces;
    }
}
