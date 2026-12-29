<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

/**
 * Keeps what the SDK would upload.
 */
class RecordingSdkHttp implements HttpClientInterface
{
    /** @var array<int, string> */
    public array $bodies = [];

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->bodies[] = (string) $options['body'];

        return SubmitResult::success();
    }
}
