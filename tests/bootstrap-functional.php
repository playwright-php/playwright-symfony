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

/*
 * PHPUnit bootstrap of the browser suites: clears the fixture app cache,
 * installs its importmap vendor assets, which the UX pages load in the browser,
 * and compiles the container of every kernel the suites boot in-process, so the
 * deprecations of the compilation stay out of the test run.
 *
 *     vendor/bin/phpunit --bootstrap=tests/bootstrap-functional.php --testsuite=functional
 */

use Playwright\Symfony\Tests\Fixtures\App\BrowserConfigKernel;
use Playwright\Symfony\Tests\Fixtures\App\TestBrowserKernel;
use Playwright\Symfony\Tests\Fixtures\App\TestKernel;
use Symfony\Component\Process\PhpSubprocess;

require dirname(__DIR__).'/vendor/autoload.php';

$projectDir = dirname(__DIR__);

foreach ([
    [TestKernel::class, ['cache:clear', '--no-warmup']],
    [TestKernel::class, ['importmap:install']],
    [BrowserConfigKernel::class, ['cache:warmup']],
    [TestBrowserKernel::class, ['cache:warmup']],
] as [$kernelClass, $command]) {
    $process = new PhpSubprocess([
        $projectDir.'/tests/Fixtures/App/console',
        ...$command,
        '--no-interaction',
    ], $projectDir);
    $process->setTimeout(null);

    if (0 !== $process->run(null, ['KERNEL_CLASS' => $kernelClass])) {
        fwrite(STDERR, $process->getOutput().$process->getErrorOutput());

        exit($process->getExitCode() ?? 1);
    }
}
