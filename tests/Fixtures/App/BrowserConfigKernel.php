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

namespace Playwright\Symfony\Tests\Fixtures\App;

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * The test application with launch arguments on its default browser, and no test_browser.
 *
 * Its container is cached under its own class name, next to the TestKernel one, so the
 * bootstrap of the browser suites clears both.
 */
class BrowserConfigKernel extends TestKernel
{
    public const USER_AGENT = 'PlaywrightSymfonyConfiguredBrowser';

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);

        $container->extension('playwright', [
            'browsers' => [
                'default' => ['args' => ['--user-agent='.self::USER_AGENT]],
            ],
        ]);
    }
}
