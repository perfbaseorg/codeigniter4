<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Perfbase\CodeIgniter4\Buffer\TraceBuffer;

/**
 * `php spark perfbase:clear`: delete what is waiting. Never profiled.
 */
class PerfbaseClearCommand extends BaseCommand
{
    protected $group = 'Perfbase';
    protected $name = 'perfbase:clear';
    protected $description = 'Delete the buffered traces without sending them.';
    protected $usage = 'perfbase:clear [--force]';
    protected $options = [
        '--force' => 'Do not ask first.',
    ];

    public function run(array $params)
    {
        $config = config('Perfbase');

        try {
            $problem = TraceBuffer::problem($config);
            if ($problem !== null) {
                CLI::error('Perfbase: ' . $problem);

                return EXIT_ERROR;
            }

            $buffer = TraceBuffer::make($config);
            if ($buffer === null) {
                CLI::write('Traces are sent at once (sending mode "sync"), nothing is buffered.');

                return EXIT_SUCCESS;
            }

            $waiting = $buffer->count();
            $forced = array_key_exists('force', $params) || CLI::getOption('force');

            if ($waiting === 0 || (!$forced && !$this->confirm("Delete $waiting waiting traces unsent?"))) {
                CLI::write('Nothing was deleted.');

                return EXIT_SUCCESS;
            }

            CLI::write(sprintf('Deleted %d traces.', $buffer->clear()));
            $buffer->renewCachedBytes();

            return EXIT_SUCCESS;
        } catch (\Throwable $throwable) {
            CLI::error(sprintf('Perfbase: the traces could not be deleted (%s).', get_class($throwable)));

            return EXIT_ERROR;
        }
    }

    protected function confirm(string $question): bool
    {
        return CLI::prompt($question, ['n', 'y']) === 'y';
    }
}
