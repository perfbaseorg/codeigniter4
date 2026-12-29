<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Perfbase\CodeIgniter4\Tests\Fixtures\CollectingExtension;
use RuntimeException;

class ImportCommand extends BaseCommand
{
    public static ?CollectingExtension $extension = null;

    protected $group = 'Tests';
    protected $name = 'orders:import';
    protected $description = 'Imports made-up orders.';

    public function run(array $params): int
    {
        // Both ways a command reads its options.
        $limit = $params['limit'] ?? '';
        self::$extension->calls[] = 'import of ' . $limit . ' and ' . (CLI::getOption('limit') ?? '');
        CLI::write('imported');
        if (array_key_exists('throw', $params)) {
            throw new RuntimeException('the import broke');
        }

        return 3;
    }
}
