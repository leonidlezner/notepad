<?php

declare(strict_types=1);

// Runs the UI test classes in parallel workers, each against its own database (notebook_test_1, notebook_test_2, ...).
// Usage: php bin/test-ui.php [--workers=N]   (default 3)
// Never run it together with another UI run; the API suite uses `notebook_test` and may run alongside.

require __DIR__ . '/../tests/bootstrap.php';

$root = dirname(__DIR__);
$workers = 3;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--workers=(\d+)$/', $arg, $m)) {
        $workers = max(1, (int) $m[1]);
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}

// Split the classes over the workers, biggest first, each onto the least loaded one (weight = number of tests).
$classes = [];
foreach (glob($root . '/tests/Ui/*Test.php') ?: [] as $file) {
    $classes[basename($file, '.php')] = preg_match_all('/function test/', (string) file_get_contents($file));
}
arsort($classes);
$workers = max(1, min($workers, count($classes)));
$load = array_fill(0, $workers, 0);
$assigned = array_fill(0, $workers, []);
foreach ($classes as $class => $weight) {
    $i = array_search(min($load), $load, true);
    $assigned[$i][] = $class;
    $load[$i] += $weight;
}

$config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
$server = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $config['db_host'], $config['db_port']),
    $config['db_user'],
    $config['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$started = microtime(true);
$runs = [];
foreach ($assigned as $i => $names) {
    $database = 'notebook_test_' . ($i + 1);
    $server->exec("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4"); // NOSONAR: the name is built from a loop index
    $log = tempnam(sys_get_temp_dir(), 'ui-worker-');
    $env = getenv();
    $env['DB_TEST_NAME'] = $database;
    $command = [
        PHP_BINARY, $root . '/vendor/bin/phpunit', '--testsuite', 'ui', '--no-coverage', '--no-progress',
        '--filter', '/\\\\(' . implode('|', $names) . ')::/',
    ];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $root, $env);
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start worker $database\n");
        exit(1);
    }
    $runs[$i] = ['process' => $process, 'log' => $log, 'database' => $database, 'classes' => $names, 'weight' => $load[$i]];
    printf("Worker %d (%s): %d classes, %d tests\n", $i + 1, $database, count($names), $load[$i]);
}

$status = 0;
foreach ($runs as $i => $run) {
    while (proc_get_status($run['process'])['running']) {
        usleep(200000);
    }
    $code = proc_close($run['process']);
    $output = trim((string) file_get_contents($run['log']));
    unlink($run['log']);
    $lines = explode("\n", $output);
    $summary = '';
    foreach (array_reverse($lines) as $line) {
        $plain = preg_replace('/\e\[[0-9;]*m/', '', $line);
        if (preg_match('/^(OK|Tests:|No tests executed)/', (string) $plain)) {
            $summary = (string) $plain;
            break;
        }
    }
    printf("\n== Worker %d (%s): %s\n", $i + 1, $run['database'], $summary !== '' ? $summary : 'no summary (crashed?)');
    if ($code !== 0 || $summary === '') {
        $status = 1;
        echo $output . "\n";
        echo 'Classes of this worker: ' . implode(', ', $run['classes']) . "\n";
    }
}

printf("\n%s in %.0f s with %d worker(s).\n", $status === 0 ? 'All UI tests passed' : 'UI tests FAILED', microtime(true) - $started, $workers);
exit($status);
