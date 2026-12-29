<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Support;

use CodeIgniter\HTTP\CURLRequest;

/**
 * CodeIgniter's CURLRequest with a proxy, which it only knows from 4.4 on.
 */
class BulkRequest extends CURLRequest
{
    /**
     * @param array<int, mixed>    $curlOptions
     * @param array<string, mixed> $config
     *
     * @return array<int, mixed>
     */
    protected function setCURLOptions(array $curlOptions = [], array $config = [])
    {
        $proxy = $config['bulkProxy'] ?? null;
        $curlOptions = parent::setCURLOptions($curlOptions, $config);

        if (is_string($proxy)) {
            $curlOptions[CURLOPT_PROXY] = $proxy;
            // The proxy's own answer to CONNECT is not part of the response.
            $curlOptions[CURLOPT_SUPPRESS_CONNECT_HEADERS] = true;
        }

        return $curlOptions;
    }
}
