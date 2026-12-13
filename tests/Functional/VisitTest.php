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

final class VisitTest extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', false);
    }

    public function testAbsoluteUrlReachesTheKernelOnAnotherInterceptedHost(): void
    {
        $this->visit('http://testapp.local/cookie?set=1');

        self::assertSame('http://testapp.local', $this->getLastRequest()?->getSchemeAndHttpHost());
        self::assertSame('testapp.local', static::getPlaywrightClient()->getCookieJar()->get('set_by', '/', 'testapp.local')?->getValue());
    }

    public function testDocumentSelectionSurvivesFetchAndAnotherBrowserSession(): void
    {
        $page = $this->visit('/hello');
        $journal = static::getContainer()->get(RequestJournal::class);
        self::assertInstanceOf(RequestJournal::class, $journal);
        $id = $journal->documentId();
        $page->evaluate("async () => (await fetch('/hello')).text()");
        $second = static::createPlaywrightClient()->visit('/hello');
        self::assertNotSame($id, $journal->documentId($second));
        self::assertSame($id, $journal->documentId($page));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('explicit request ID');
        $journal->documentId();
    }

    public function testLateFrameRequiresAnExplicitRequestId(): void
    {
        $page = $this->visit('/hello');
        $journal = static::getContainer()->get(RequestJournal::class);
        $id = $journal->documentId($page);

        $page->evaluate(<<<'JS'
            () => new Promise(resolve => {
                const frame = document.createElement('iframe');
                frame.onload = () => resolve(true);
                frame.src = '/hello';
                document.body.append(frame);
            })
            JS);

        self::assertSame($id, $journal->match($id, 200)->id);
        $this->expectException(\LogicException::class);
        $journal->documentId($page);
    }

    public function testRedirectAndSubsequentNavigationSelectTheFinalResponse(): void
    {
        $page = $this->visit('/redirect?target=/hello');
        $journal = static::getContainer()->get(RequestJournal::class);
        self::assertInstanceOf(RequestJournal::class, $journal);
        $id = $journal->documentId($page);
        self::assertSame('http://localhost/hello', $journal->match($id, 200)->uri);
        $this->visit('/hello');
        self::assertNotSame($id, $journal->documentId());

        $page->goto('http://localhost/hello');
        $this->expectException(\LogicException::class);
        $journal->documentId($page);
    }
}
