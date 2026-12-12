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

$files = array_values(array_unique([
    ...git($root, 'diff --name-only ' . escapeshellarg($base) . '...HEAD'),
    ...git($root, 'diff --name-only HEAD'),
    ...git($root, 'ls-files --others --exclude-standard'),
]));

require_once __DIR__ . '/TestPlan.php';

$plan = array_map(
    static fn (array $step): array => [$step['name'], $step['command']],
    \Notebook\Tools\TestPlan::forFiles($files, \Notebook\Tools\TestPlan::nodeTestClasses($root . '/tests')),
);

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
