<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use Config\Database;

/**
 * Named, as CodeIgniter reads the environment by class name.
 */
class TestDatabaseConfig extends Database
{
    /** @var array<string, mixed> */
    public array $buffer = [];
}
