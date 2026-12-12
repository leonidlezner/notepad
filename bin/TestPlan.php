<?php

declare(strict_types=1);

namespace Notebook\Tools;

/**
 * Which test suites a set of changed files needs (used by bin/test-changed.php, tested by tests/TestPlanTest.php).
 * Documentation needs none. A change under public/static/ needs the node module tests and the UI suite; when the API
 * suite is planned anyway it already includes the node tests, so they get no step of their own.
 */
final class TestPlan
{
    private const TEST_INFRASTRUCTURE = '#^tests/(bootstrap|DatabaseTestCase|TestDatabase|TestUsers)#';

    /**
     * @param list<string> $files changed files, relative to the repository root
     * @param list<string> $nodeClasses short class names of the node-driven tests (see nodeTestClasses)
     * @return list<array{name: string, command: string}> the steps to run, in order
     */
    public static function forFiles(array $files, array $nodeClasses): array
    {
        $api = false;
        $ui = false;
        $node = false;
        foreach ($files as $file) {
            if (preg_match('#(?:^docs/)|(?:^\.agents/)|(?:^[^/]+\.md$)#', $file)) {
                continue;                                   // documentation: nothing to run
            }
            if (str_starts_with($file, 'tests/Ui/')) {
                $ui = true;
            } elseif (str_starts_with($file, 'public/static/')) {
                $ui = $node = true;                         // frontend: the browser tests and the pure modules' tests
            } elseif (str_starts_with($file, 'tools/') || $file === 'public/router.php') {
                $ui = true;
            } elseif (str_starts_with($file, 'tests/') && !preg_match(self::TEST_INFRASTRUCTURE, $file)) {
                $api = true;
            } else {
                $api = $ui = true;                          // backend, templates, test infrastructure, anything unknown
            }
        }

        $plan = [];
        if ($api) {
            $plan[] = ['name' => 'API suite', 'command' => 'vendor/bin/phpunit --no-coverage --no-progress'];
        }
        if ($node && !$api && $nodeClasses !== []) {
            $plan[] = [
                'name' => 'Node module tests',
                'command' => "vendor/bin/phpunit --no-coverage --no-progress --filter '" . implode('|', $nodeClasses) . "'",
            ];
        }
        if ($ui) {
            $plan[] = ['name' => 'UI suite', 'command' => 'php bin/test-ui.php'];
        }
        return $plan;
    }

    /**
     * The tests that run a module under node: the classes directly in $testsDir that use the RunsNode trait (a `use RunsNode;` line of its own).
     *
     * @return list<string> short class names, sorted
     */
    public static function nodeTestClasses(string $testsDir): array
    {
        $classes = [];
        foreach (glob(rtrim($testsDir, '/') . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if ($name !== 'RunsNode' && preg_match('/^[ \t]*use RunsNode;[ \t]*$/m', (string) file_get_contents($file)) === 1) {
                $classes[] = $name;
            }
        }
        sort($classes);
        return $classes;
    }
}
