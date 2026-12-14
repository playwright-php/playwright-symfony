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

/** One main request handled by the in-process Symfony kernel. */
final readonly class KernelRequest
{
    public function __construct(
        public string $id,
        public string $method,
        public string $route,
        public string $uri,
        public int $status,
        public float $durationMs,
        public ?string $redirectTo = null,
        public ?ServerException $exception = null,
        public ?string $profiler = null,
        public ?string $contentType = null,
    ) {
    }
}
