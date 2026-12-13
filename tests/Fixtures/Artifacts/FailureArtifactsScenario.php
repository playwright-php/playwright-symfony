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

namespace Playwright\Symfony\Tests\Fixtures\Artifacts;

use PHPUnit\Framework\Attributes\TestWith;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Playwright\Symfony\Tests\Fixtures\App\ArtifactsKernel;
use Playwright\Symfony\Tests\Fixtures\App\TestBrowserArtifactsKernel;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Run in a PHPUnit subprocess by FailureArtifactsTest: one passing and four failing tests, whose
 * artifacts land under PLAYWRIGHT_ARTIFACTS_DIR. Not named *Test, so no suite collects it.
 */
final class FailureArtifactsScenario extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return '1' === getenv('PLAYWRIGHT_ARTIFACTS_TEST_BROWSER')
            ? new TestBrowserArtifactsKernel('test', false)
            : new ArtifactsKernel('test', false);
    }

    public function testPasses(): void
    {
        $this->visit('/hello');
        $this->assertPageContains('hello from app');
    }

    #[TestWith(['cart'], 'cart/add')]
    #[TestWith(['cart'], 'cart add')]
    #[TestWith([], 'first')]
    #[TestWith([], 'second')]
    public function testFails(string $item = 'default'): void
    {
        $this->visit('/hello');
        self::fail('Fails on purpose for '.$item);
    }
}
