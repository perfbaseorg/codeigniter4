<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use CodeIgniter\HTTP\CURLRequest;
use Perfbase\CodeIgniter4\Commands\PerfbaseSyncCommand;
use Perfbase\CodeIgniter4\Config\Perfbase as PerfbaseConfig;
use Perfbase\SDK\Config;
use ReflectionProperty;

/**
 * The real command. The SDK only takes https, the test ingest speaks plain
 * http, so the address comes from here.
 */
class TestSyncCommand extends PerfbaseSyncCommand
{
    public ?string $apiUrl = null;

    public ?CURLRequest $client = null;

    protected function sdkConfig(PerfbaseConfig $config): Config
    {
        $sdk = parent::sdkConfig($config);
        if ($this->apiUrl !== null) {
            (new ReflectionProperty(Config::class, 'api_url'))->setValue($sdk, $this->apiUrl);
        }

        return $sdk;
    }

    protected function httpClient(): CURLRequest
    {
        return $this->client ?? parent::httpClient();
    }
}
