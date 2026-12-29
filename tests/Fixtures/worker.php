<?php

/*
 * A second process for the tests: `perfbase:sync` with the settings and the
 * database of PERFBASE_WORKER (JSON).
 */

require __DIR__ . '/../bootstrap.php';

use CodeIgniter\Test\TestLogger;
use Config\Services;
use Perfbase\CodeIgniter4\Tests\Fixtures\BufferWorld;
use Perfbase\CodeIgniter4\Tests\Fixtures\TestSyncCommand;

$worker = json_decode((string) getenv('PERFBASE_WORKER'), true);
$config = BufferWorld::config($worker['settings']);
BufferWorld::install($config, $worker['database']);
// The test's cache is not shared with this process.
Services::injectMock('cache', new CodeIgniter\Test\Mock\MockCache());

$command = new TestSyncCommand(service('logger'), service('commands'));
$command->apiUrl = $worker['apiUrl'];

// Booting takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$before = memory_get_usage();
$code = (int) $command->run([]);
// What sending needed on top of the booted app.
$peak = memory_get_peak_usage() - $before;

$logs = new ReflectionProperty(TestLogger::class, 'op_logs');
foreach ((array) $logs->getValue() as $entry) {
    echo 'log: ' . $entry['message'] . "\n";
}
echo 'peak=' . $peak . "\n";
exit($code);
