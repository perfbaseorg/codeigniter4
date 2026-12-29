<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Runtime;

use Perfbase\CodeIgniter4\Config\Perfbase as PerfbaseConfig;
use Perfbase\CodeIgniter4\Support\ErrorHandler;
use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\Perfbase;

class PerfbaseClientProvider
{
    private PerfbaseConfig $config;
    private ErrorHandler $errorHandler;

    /** @var callable */
    private $clientFactory;

    private ?Perfbase $client = null;
    private bool $initialized = false;
    private ?object $traceOwner = null;

    private ?ExtensionInterface $extension;

    /**
     * @param callable|null $clientFactory
     */
    public function __construct(
        PerfbaseConfig $config,
        ErrorHandler $errorHandler,
        $clientFactory = null,
        ?ExtensionInterface $extension = null
    ) {
        $this->config = $config;
        $this->errorHandler = $errorHandler;
        $this->extension = $extension;
        $this->clientFactory = $clientFactory ?? static function (Config $config) use ($extension): Perfbase {
            return new Perfbase($config, $extension);
        };
    }

    /**
     * The extension the client uses, for the versions of a buffered trace.
     */
    public function getExtension(): ExtensionInterface
    {
        return $this->extension ??= new PerfbaseExtension();
    }

    /**
     * The client holds one trace, so one profiler owns it at a time. A profiler
     * started inside another one (a command inside a request) gets false and
     * stays part of the running trace.
     */
    public function claimTrace(object $owner): bool
    {
        if ($this->traceOwner !== null) {
            return false;
        }

        $this->traceOwner = $owner;

        return true;
    }

    public function releaseTrace(object $owner): void
    {
        if ($this->traceOwner === $owner) {
            $this->traceOwner = null;
        }
    }

    public function getClient(): ?Perfbase
    {
        if ($this->initialized) {
            return $this->client;
        }

        $this->initialized = true;

        try {
            $sdkConfig = Config::fromArray([
                'api_key' => $this->config->apiKey,
                'api_url' => $this->config->apiUrl,
                'flags' => $this->config->flags,
                'timeout' => $this->config->timeout,
                'proxy' => $this->config->proxy,
            ]);

            $factory = $this->clientFactory;
            $client = $factory($sdkConfig);
            if (!$client instanceof Perfbase) {
                throw new \RuntimeException('Perfbase client factory must return a Perfbase instance.');
            }

            $this->client = $client;
        } catch (\Throwable $throwable) {
            $this->client = null;
            $this->errorHandler->handle($throwable, 'sdk_init');
        }

        return $this->client;
    }
}
