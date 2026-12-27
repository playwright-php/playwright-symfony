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

use Playwright\Symfony\Test\PlaywrightTestCase;

final class BrowserContextOptionsTest extends PlaywrightTestCase
{
    protected static function browserContextOptions(): array
    {
        return [
            'locale' => 'nb-NO',
            'timezoneId' => 'Europe/Oslo',
            'viewport' => ['width' => 810, 'height' => 605],
        ];
    }

    public function testOptionsApplyToEachIsolatedContext(): void
    {
        foreach ([self::getPlaywrightClient(), self::createPlaywrightClient()] as $client) {
            $page = $client->visit('/hello');
            self::assertSame('nb_NO', $client->getLastSymfonyRequest()?->getPreferredLanguage());
            self::assertSame(
                ['nb-NO', 'Europe/Oslo', 810, 605],
                $page->evaluate('() => [navigator.language, Intl.DateTimeFormat().resolvedOptions().timeZone, innerWidth, innerHeight]'),
            );
        }
    }
}
