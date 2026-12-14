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

namespace Playwright\Symfony\Diagnostics;

/** Snapshot taken before Symfony renders or replaces the original throwable. */
final readonly class ServerException
{
    public function __construct(
        public string $class,
        public string $message,
        public string $trace,
    ) {
    }
}
