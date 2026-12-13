<?php

declare(strict_types=1);

/*
 * This file is part of the community-maintained Playwright PHP project.
 * It is not affiliated with or endorsed by Microsoft.
 *
 * (c) 2025-Present - Playwright PHP - https://github.com/playwright-php
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Playwright\Symfony\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Playwright\Symfony\Client\BrowserRegistry;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs FailureArtifactsScenario in a PHPUnit subprocess, so its failing test fails for real, and
 * checks what it leaves on disk (#80).
 */
#[CoversClass(PlaywrightTestCase::class)]
#[CoversClass(BrowserRegistry::class)]
final class FailureArtifactsTest extends TestCase
{
    private const SCENARIO = 'Playwright_Symfony_Tests_Fixtures_Artifacts_FailureArtifactsScenario_test';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/playwright-symfony-artifacts-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testFailedTestKeepsItsScreenshotTraceAndVideos(): void
    {
        $this->runScenario(true);

        $screenshots = $this->files('screenshots');
        $traces = $this->files('traces');
        self::assertCount(4, $screenshots);
        self::assertCount(5, $this->files('videos'));
        self::assertSame(str_replace('.png', '.zip', $screenshots), $traces);
        foreach ($traces as $trace) {
            self::assertStringStartsWith(self::SCENARIO.'Fails', $trace);
            self::assertGreaterThan(0, filesize($this->dir.'/traces/'.$trace));
        }
    }

    public function testTraceSurvivesScreenshotFailure(): void
    {
        mkdir($this->dir);
        touch($this->dir.'/screenshots');

        $this->runScenario(true);

        $traces = $this->files('traces');
        self::assertCount(4, $traces);
        foreach ($traces as $trace) {
            self::assertStringStartsWith(self::SCENARIO.'Fails', $trace);
        }
    }

    public function testNothingIsKeptWithoutTestBrowser(): void
    {
        $this->runScenario(false);

        self::assertSame([], $this->files('screenshots'));
        self::assertSame([], $this->files('traces'));
        self::assertSame([], $this->files('videos'));
    }

    private function runScenario(bool $testBrowser): void
    {
        $root = dirname(__DIR__, 2);
        $process = new Process([
            \PHP_BINARY,
            $root.'/vendor/bin/phpunit',
            '--no-configuration',
            '--bootstrap', $root.'/vendor/autoload.php',
            $root.'/tests/Fixtures/Artifacts/FailureArtifactsScenario.php',
        ], $root, [
            'PLAYWRIGHT_ARTIFACTS_DIR' => $this->dir,
            'PLAYWRIGHT_ARTIFACTS_TEST_BROWSER' => $testBrowser ? '1' : '0',
        ]);
        $process->setTimeout(120);
        $process->run();

        self::assertMatchesRegularExpression('/^Tests: 5, Assertions: \d+, Failures: 4\.$/m', $process->getOutput(), $process->getOutput().$process->getErrorOutput());
    }

    /**
     * @return list<string>
     */
    private function files(string $subdirectory): array
    {
        $path = $this->dir.'/'.$subdirectory;
        if (!is_dir($path)) {
            return [];
        }

        $files = array_values(array_diff(scandir($path) ?: [], ['.', '..']));
        sort($files);

        return $files;
    }
}
