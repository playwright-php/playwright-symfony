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

use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Playwright\Symfony\Tests\Fixtures\App\TestKernel;
use Symfony\Component\HttpKernel\KernelInterface;

final class BrowserKitRequestTest extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', false);
    }

    public function testBrowserAndKernelSeeTheSameRequest(): void
    {
        $client = static::getPlaywrightClient();

        $client->request('GET', 'http://testapp.local/hello?page=2', ['filter' => ['tag' => 'a']]);

        self::assertSame('http://testapp.local/hello?page=2&filter%5Btag%5D=a', $this->getPage()->url());
        self::assertSame('http://testapp.local', $this->getLastRequest()?->getSchemeAndHttpHost());
        self::assertSame(['page' => '2', 'filter' => ['tag' => 'a']], $this->getLastRequest()->query->all());
    }

    public function testHistoryKeepsTheHost(): void
    {
        $client = static::getPlaywrightClient();

        $client->request('GET', 'http://testapp.local/hello');
        $client->request('GET', 'http://localhost/hello');
        $client->back();

        self::assertSame('http://testapp.local/hello', $this->getPage()->url());
    }

    public function testFragmentOfTheCurrentPageStillReachesTheKernel(): void
    {
        $client = static::getPlaywrightClient();
        $client->request('GET', '/hello');
        $journal = static::getContainer()->get(RequestJournal::class);
        self::assertInstanceOf(RequestJournal::class, $journal);
        $offset = $journal->count();

        $client->request('GET', '/hello#top');

        self::assertCount(1, $journal->since($offset));
    }
}
