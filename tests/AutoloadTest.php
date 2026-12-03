<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Exceptions must autoload from their own files. Each check runs in a fresh PHP process so that
 * classes already loaded by the test suite (ApiController.php used to define them) can't hide a missing file.
 */
final class AutoloadTest extends TestCase
{
    /** @return array<string, mixed> */
    private function freshProcess(string $code): array
    {
        $autoload = realpath(__DIR__ . '/../vendor/autoload.php');
        $script = "require " . var_export($autoload, true) . ";\n" . $code;
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1';
        exec($command, $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));
        return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testValidationFailedAutoloadsAsRuntimeException(): void
    {
        $result = $this->freshProcess(
            'echo json_encode(["exists" => class_exists("Notebook\\\\ValidationFailed"),'
            . ' "parent" => class_exists("Notebook\\\\ValidationFailed") ? get_parent_class("Notebook\\\\ValidationFailed") : null]);'
        );

        $this->assertTrue($result['exists'], 'Notebook\ValidationFailed must autoload');
        $this->assertSame(\RuntimeException::class, $result['parent']);
    }

    public function testNotFoundAutoloadsAsRuntimeException(): void
    {
        $result = $this->freshProcess(
            'echo json_encode(["exists" => class_exists("Notebook\\\\NotFound"),'
            . ' "parent" => class_exists("Notebook\\\\NotFound") ? get_parent_class("Notebook\\\\NotFound") : null]);'
        );

        $this->assertTrue($result['exists'], 'Notebook\NotFound must autoload');
        $this->assertSame(\RuntimeException::class, $result['parent']);
    }
}
