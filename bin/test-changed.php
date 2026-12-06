<?php

declare(strict_types=1);

// Runs only the test suites a change can affect. Usage: php bin/test-changed.php [--run] [base-branch]
// Without --run it only prints the plan. The suites run one after the other (the UI suite uses parallel workers).

$root = dirname(__DIR__);
$run = in_array('--run', $argv, true);
$base = (string) (array_values(array_filter(array_slice($argv, 1), fn (string $a): bool => !str_starts_with($a, '--')))[0] ?? 'main');

/**
 * @return list<string>
 */
function git(string $root, string $args): array
{
    exec('git -C ' . escapeshellarg($root) . ' ' . $args . ' 2>/dev/null', $lines);
    return array_values(array_filter($lines, fn (string $l): bool => $l !== ''));
}

$files = array_unique([
    ...git($root, 'diff --name-only ' . escapeshellarg($base) . '...HEAD'),
    ...git($root, 'diff --name-only HEAD'),
    ...git($root, 'ls-files --others --exclude-standard'),
]);

$api = false;
$ui = false;
foreach ($files as $file) {
    if (preg_match('#(?:^docs/)|(?:^\.agents/)|(?:^[^/]+\.md$)#', $file)) {
        continue;                                   // documentation: nothing to run
    }
    if (str_starts_with($file, 'tests/Ui/')) {
        $ui = true;
    } elseif (str_starts_with($file, 'public/static/') || str_starts_with($file, 'tools/') || $file === 'public/router.php') {
        $ui = true;                                 // frontend: only the browser tests exercise it
    } elseif (str_starts_with($file, 'tests/') && !preg_match('#^tests/(bootstrap|DatabaseTestCase|TestDatabase|TestUsers)#', $file)) {
        $api = true;
    } else {
        $api = $ui = true;                          // backend, templates, test infrastructure, anything unknown
    }
}

$plan = array_filter([
    $api ? ['API suite', 'vendor/bin/phpunit --no-coverage --no-progress'] : null,
    $ui ? ['UI suite', 'php bin/test-ui.php'] : null,
]);

printf("%d changed file(s) against %s.\n", count($files), $base);
if (!$plan) {
    echo "Documentation only: no tests to run.\n";
    exit(0);
}
foreach ($plan as [$name, $command]) {
    echo ($run ? 'Running ' : 'Would run ') . "$name: $command\n";
}
if (!$run) {
    exit(0);
}
$status = 0;
foreach ($plan as [$name, $command]) {
    passthru('cd ' . escapeshellarg($root) . ' && ' . $command, $code);
    $status = $status ?: $code;
}
exit($status);
