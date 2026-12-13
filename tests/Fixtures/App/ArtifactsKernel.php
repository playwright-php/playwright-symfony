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
 * The test application with screenshot, trace and video directories on its default browser, under
 * PLAYWRIGHT_ARTIFACTS_DIR, and no test_browser.
 */
class ArtifactsKernel extends TestKernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);

        $container->extension('playwright', [
            'browsers' => [
                'default' => [
                    'screenshot_dir' => '%env(PLAYWRIGHT_ARTIFACTS_DIR)%/screenshots',
                    'videos_dir' => '%env(PLAYWRIGHT_ARTIFACTS_DIR)%/videos',
                    'tracing' => [
                        'enabled' => true,
                        'dir' => '%env(PLAYWRIGHT_ARTIFACTS_DIR)%/traces',
                        'screenshots' => true,
                        'snapshots' => true,
                    ],
                ],
            ],
        ]);
    }
}
