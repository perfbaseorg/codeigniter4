<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

/**
 * Keeps every uploaded trace and answers from a script.
 */
class ScriptedHttpClient implements HttpClientInterface
{
    /** @var array<int, SubmitResult|\Throwable> */
    public array $responses = [];

    /** @var array<int, array{calls: array<int, string>, attributes: array<string, string>}> */
    public array $traces = [];

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->traces[] = json_decode($options['body'], true);
        $response = array_shift($this->responses) ?? SubmitResult::success();

        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }
}
