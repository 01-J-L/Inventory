<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use RuntimeException;
use Throwable;

final class AssertionFailed extends RuntimeException
{
}

final class SkippedTest extends RuntimeException
{
}

/**
 * Minimal assertion helpers for tests/run.php.
 */
abstract class TestCase
{
    public function setUp(): void
    {
    }

    public function tearDown(): void
    {
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '')
                . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    protected function assertTrue(bool $condition, string $message = 'Expected true'): void
    {
        if (!$condition) {
            throw new AssertionFailed($message);
        }
    }

    protected function assertFalse(bool $condition, string $message = 'Expected false'): void
    {
        $this->assertTrue(!$condition, $message);
    }

    protected function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . "'{$needle}' not found in output");
        }
    }

    protected function assertNotContains(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . "'{$needle}' should not appear");
        }
    }

    /**
     * @param class-string<Throwable> $class
     * @return Throwable the caught exception, for further checks
     */
    protected function assertThrows(string $class, callable $fn, string $message = ''): Throwable
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if ($e instanceof $class) {
                return $e;
            }
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '')
                . "expected {$class}, got " . get_class($e) . ' (' . $e->getMessage() . ')');
        }
        throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . "expected {$class}, nothing was thrown");
    }

    protected function skip(string $reason): never
    {
        throw new SkippedTest($reason);
    }

    /** Returns the database or skips the test when it is unreachable. */
    protected function dbOrSkip(): Database
    {
        try {
            $db = Database::instance();
            $db->fetchValue('SELECT 1');
            return $db;
        } catch (Throwable $e) {
            $this->skip('database not reachable: ' . Database::safeMessage($e));
        }
    }
}
