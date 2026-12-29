<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Perfbase\CodeIgniter4\Buffer\TraceBuffer;
use Perfbase\CodeIgniter4\Lifecycle\AbstractProfiler;
use Perfbase\CodeIgniter4\Support\TraceText;

/**
 * `php spark perfbase:show`: print what a trace holds, send nothing. Never profiled.
 */
class PerfbaseShowCommand extends BaseCommand
{
    protected $group = 'Perfbase';
    protected $name = 'perfbase:show';
    protected $description = 'Print what a trace holds, without sending it.';
    protected $usage = 'perfbase:show [--run "command --option value"]';
    protected $options = [
        '--run' => 'Run this command, print its trace and send nothing.',
    ];

    public function run(array $params)
    {
        if (!function_exists('perfbase_decode')) {
            CLI::error('The installed Perfbase extension cannot print traces. Update it, then try again.');

            return EXIT_ERROR;
        }

        $line = self::runOption($params);

        if ($line === null) {
            return $this->showNewest();
        }

        if (trim($line) === '') {
            CLI::error('Name a command: perfbase:show --run "..."');

            return EXIT_ERROR;
        }

        return $this->showRun($line);
    }

    /**
     * `--run "x"`, and `--run="x"`, which spark hands over as an option of that whole name.
     *
     * @param array<int|string, string|null> $params
     */
    private static function runOption(array $params): ?string
    {
        foreach ($params + CLI::getOptions() as $name => $value) {
            if ($name === 'run') {
                return (string) $value;
            }

            if (str_starts_with((string) $name, 'run=')) {
                return substr((string) $name, 4);
            }
        }

        return null;
    }

    private function showNewest(): int
    {
        try {
            $buffer = TraceBuffer::make(config('Perfbase'));
            if ($buffer === null) {
                CLI::error('Traces are sent at once, so none is waiting. Name a command: perfbase:show --run "..."');

                return EXIT_ERROR;
            }

            $newest = $buffer->newest();
        } catch (\Throwable $throwable) {
            CLI::error(sprintf('Perfbase: the traces could not be read (%s).', TraceBuffer::reason($throwable)));

            return EXIT_ERROR;
        }

        if ($newest === null) {
            CLI::write('No trace is waiting.');

            return EXIT_SUCCESS;
        }

        return $this->printTraces([$newest]) ? EXIT_SUCCESS : EXIT_ERROR;
    }

    private function showRun(string $line): int
    {
        // Read the line as spark reads its own: the command sees the same
        // segments and options as when it is typed.
        $argv = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = array_merge(['spark'], self::split($line));
        CLI::init();

        try {
            $params = array_merge(CLI::getSegments(), CLI::getOptions());
            $command = (string) array_shift($params);

            // Spark says what is wrong with a name it does not know.
            if (!array_key_exists($command, $this->commands->getCommands())) {
                $this->commands->run($command, $params);

                return EXIT_ERROR;
            }

            $status = EXIT_SUCCESS;
            $failure = null;
            $traces = AbstractProfiler::capture(function () use ($command, $params, &$status, &$failure): void {
                service('perfbaseLifecycleRegistry')->apart(function () use ($command, $params, &$status, &$failure): void {
                    try {
                        $status = (int) $this->commands->run($command, $params);
                    } catch (\Throwable $throwable) {
                        $failure = $throwable;
                    }
                });
            });
        } finally {
            $_SERVER['argv'] = $argv;
            CLI::init();
        }

        if (!$this->printTraces($traces)) {
            $status = EXIT_ERROR;
        } elseif ($traces === []) {
            CLI::error('Nothing was recorded. See "enabled", "includeConsole" and "excludeConsole" in app/Config/Perfbase.php.');
            $status = EXIT_ERROR;
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $status;
    }

    /**
     * The words of a command line, with quotes as a shell reads them.
     *
     * @return array<int, string>
     */
    private static function split(string $line): array
    {
        preg_match_all('/(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+/', $line, $matches);

        return array_map(
            static fn (string $word): string => (string) preg_replace('/"([^"]*)"|\'([^\']*)\'/', '$1$2', $word),
            $matches[0]
        );
    }

    /**
     * @param array<int, string> $traces
     */
    private function printTraces(array $traces): bool
    {
        foreach ($traces as $payload) {
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                CLI::error('The trace is damaged.');

                return false;
            }

            // CLI::write() colours only when asked, so the text goes out as it is.
            foreach (TraceText::lines($trace) as $line) {
                CLI::write($line);
            }
        }

        return true;
    }
}
