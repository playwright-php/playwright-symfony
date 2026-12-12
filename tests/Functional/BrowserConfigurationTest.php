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

namespace Playwright\Symfony\Tests\Functional;

use Playwright\Symfony\Client\BrowserRegistry;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Playwright\Symfony\Tests\Fixtures\App\ConfiguredBrowserKernel;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The browser of PlaywrightTestCase is launched with the playwright.browsers configuration (#77).
 */
final class BrowserConfigurationTest extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new ConfiguredBrowserKernel('test', false);
    }

    public function testConfiguredLaunchArgumentsReachTheBrowser(): void
    {
        if ('chromium' !== BrowserRegistry::fromEnvironment()->getBrowserType()) {
            self::markTestSkipped('--user-agent is a Chromium argument.');
        }

        $page = $this->visit('/hello');

        self::assertSame(ConfiguredBrowserKernel::USER_AGENT, $page->evaluate('() => navigator.userAgent'));
    }
}
