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
 * PHPUnit bootstrap of the browser suites: clears the fixture app cache and
 * installs its importmap vendor assets, which the UX pages load in the browser.
 *
 *     vendor/bin/phpunit --bootstrap=tests/bootstrap-functional.php --testsuite=functional
 */

use Symfony\Component\Process\PhpSubprocess;

require dirname(__DIR__).'/vendor/autoload.php';

$projectDir = dirname(__DIR__);

foreach ([
    ['cache:clear', '--no-warmup'],
    ['importmap:install'],
] as $command) {
    $process = new PhpSubprocess([
        $projectDir.'/tests/Fixtures/App/console',
        ...$command,
        '--no-interaction',
    ], $projectDir);
    $process->setTimeout(null);

    if (0 !== $process->run()) {
        fwrite(STDERR, $process->getOutput().$process->getErrorOutput());

        exit($process->getExitCode() ?? 1);
    }
}
