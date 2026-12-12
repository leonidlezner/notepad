<?php

declare(strict_types=1);

namespace Notebook\Tests;

require_once dirname(__DIR__) . '/bin/TestPlan.php';

use Notebook\Tools\TestPlan;
use PHPUnit\Framework\TestCase;

/**
 * Contract of bin/TestPlan.php, the pure planning rule behind bin/test-changed.php: which suites a set of changed
 * files needs. Frontend files under public/static/ run the UI suite and the node-driven module tests (the API suite
 * already includes them, so they are only planned when the API suite is not). Pure: no database, no node.
 */
final class TestPlanTest extends TestCase
{
    private const API = ['name' => 'API suite', 'command' => 'vendor/bin/phpunit --no-coverage --no-progress'];
    private const UI = ['name' => 'UI suite', 'command' => 'php bin/test-ui.php'];
    private const NODE_CLASSES = ['TreeSelectionTest', 'OpenDocumentTest', 'YoutubeIdTest'];

    private const NODE = [
        'name' => 'Node module tests',
        'command' => "vendor/bin/phpunit --no-coverage --no-progress --filter 'TreeSelectionTest|OpenDocumentTest|YoutubeIdTest'",
    ];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testDocsOnlyPlansNothing(): void
    {
        $this->assertSame([], TestPlan::forFiles(['README.md'], self::NODE_CLASSES));
        $this->assertSame([], TestPlan::forFiles(['docs/project-overview.md'], self::NODE_CLASSES));
        $this->assertSame([], TestPlan::forFiles(['docs/adr/0004-api-layering.md', 'GLOSSARY.md'], self::NODE_CLASSES));
        $this->assertSame([], TestPlan::forFiles(['.agents/skills/x/SKILL.md'], self::NODE_CLASSES));
    }

    public function testEmptyFileListPlansNothing(): void
    {
        $this->assertSame([], TestPlan::forFiles([], self::NODE_CLASSES));
    }

    public function testFrontendFileRunsNodeAndUiButNoApi(): void
    {
        $plan = TestPlan::forFiles(['public/static/notes/js/tree-selection.js'], self::NODE_CLASSES);

        $this->assertSame([self::NODE, self::UI], $plan);
    }

    public function testStylesheetRunsNodeAndUi(): void
    {
        $this->assertSame([self::NODE, self::UI], TestPlan::forFiles(['public/static/notes/style.css'], self::NODE_CLASSES));
    }

    public function testVendoredFrontendRunsNodeAndUi(): void
    {
        $this->assertSame(
            [self::NODE, self::UI],
            TestPlan::forFiles(['public/static/notes/vendor/codemirror/codemirror.js'], self::NODE_CLASSES),
        );
    }

    public function testToolsFileRunsUiOnly(): void
    {
        $this->assertSame([self::UI], TestPlan::forFiles(['tools/lint/eslint.config.js'], self::NODE_CLASSES));
    }

    public function testRouterRunsUiOnly(): void
    {
        $this->assertSame([self::UI], TestPlan::forFiles(['public/router.php'], self::NODE_CLASSES));
    }

    public function testUiTestRunsUiOnly(): void
    {
        $this->assertSame([self::UI], TestPlan::forFiles(['tests/Ui/TreeUiTest.php'], self::NODE_CLASSES));
    }

    public function testApiTestRunsApiOnly(): void
    {
        $this->assertSame([self::API], TestPlan::forFiles(['tests/TreeModelTest.php'], self::NODE_CLASSES));
    }

    public function testNodeHarnessAndRunnerRunApiOnly(): void
    {
        $this->assertSame([self::API], TestPlan::forFiles(['tests/js/harness.mjs'], self::NODE_CLASSES));
        $this->assertSame([self::API], TestPlan::forFiles(['tests/RunsNode.php'], self::NODE_CLASSES));
    }

    public function testInfrastructureTestFilesRunApiAndUi(): void
    {
        $this->assertSame([self::API, self::UI], TestPlan::forFiles(['tests/bootstrap.php'], self::NODE_CLASSES));
        $this->assertSame([self::API, self::UI], TestPlan::forFiles(['tests/DatabaseTestCase.php'], self::NODE_CLASSES));
    }

    public function testApplicationAndToolingFilesRunApiAndUi(): void
    {
        $files = ['src/App.php', 'templates/index.php', 'migrations/001_initial.sql', 'composer.json'];

        foreach ($files as $file) {
            $this->assertSame([self::API, self::UI], TestPlan::forFiles([$file], self::NODE_CLASSES), $file);
        }
    }

    public function testFrontendPlusApiTestRunsApiAndUiWithoutNodeEntry(): void
    {
        $plan = TestPlan::forFiles(['public/static/notes/js/tree-selection.js', 'tests/TreeModelTest.php'], self::NODE_CLASSES);

        $this->assertSame([self::API, self::UI], $plan);
    }

    public function testFrontendPlusUiTestRunsNodeAndUi(): void
    {
        $plan = TestPlan::forFiles(['public/static/notes/js/tree-selection.js', 'tests/Ui/TreeUiTest.php'], self::NODE_CLASSES);

        $this->assertSame([self::NODE, self::UI], $plan);
    }

    public function testPlanOrderIsApiNodeUi(): void
    {
        $plan = TestPlan::forFiles(['src/App.php', 'public/static/notes/js/tree-selection.js'], self::NODE_CLASSES);

        $this->assertSame(['API suite', 'UI suite'], array_column($plan, 'name'));
    }

    public function testFrontendWithoutNodeClassesRunsUiOnly(): void
    {
        $this->assertSame([self::UI], TestPlan::forFiles(['public/static/notes/js/tree-selection.js'], []));
    }

    public function testNodeClassesAreListedSortedFromTheDirectoryOnly(): void
    {
        $dir = $this->makeTempDir();
        file_put_contents($dir . '/ZetaTest.php', "<?php\n\nfinal class ZetaTest\n{\n    use RunsNode;\n}\n");
        file_put_contents($dir . '/AlphaTest.php', "<?php\n\nfinal class AlphaTest\n{\n    use RunsNode;\n}\n");
        file_put_contents($dir . '/PlainTest.php', "<?php\n\nfinal class PlainTest\n{\n}\n");
        file_put_contents($dir . '/RunsNode.php', "<?php\n\ntrait RunsNode\n{\n    // use RunsNode;\n}\n");
        file_put_contents($dir . '/notes.txt', 'use RunsNode;');
        mkdir($dir . '/Ui');
        file_put_contents($dir . '/Ui/NestedUiTest.php', "<?php\n\nfinal class NestedUiTest\n{\n    use RunsNode;\n}\n");

        $this->assertSame(['AlphaTest', 'ZetaTest'], TestPlan::nodeTestClasses($dir));
    }

    public function testNodeTestClassesOfRealTestsDirectory(): void
    {
        $classes = TestPlan::nodeTestClasses(dirname(__DIR__) . '/tests');

        $this->assertContains('TreeSelectionTest', $classes);
        $this->assertContains('OpenDocumentTest', $classes);
        $this->assertContains('YoutubeIdTest', $classes);
        $this->assertNotContains('RunsNode', $classes);
        $this->assertNotContains('TreeUiTest', $classes);
        $this->assertSame($classes, array_values(array_unique($classes)));
        $this->assertSame(sorted($classes), $classes);
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/testplan-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (basename($path) === '.' || basename($path) === '..') {
                continue;
            }
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}

/** @param list<string> $values @return list<string> */
function sorted(array $values): array
{
    sort($values);

    return $values;
}
