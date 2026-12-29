<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use Perfbase\CodeIgniter4\Config\Perfbase;

/**
 * Settings written before buffered sending: they know none of its values.
 */
class OlderPublishedConfig extends Perfbase
{
    public bool $enabled = true;
    public string $apiKey = 'key';
}
