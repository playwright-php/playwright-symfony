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

namespace Playwright\Symfony\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\Exception\PlaywrightException;
use Playwright\PlaywrightFactory;
use Playwright\Symfony\Client\BrowserRegistry;

/**
 * BrowserRegistry behaviour that launches a real browser.
 */
#[CoversClass(BrowserRegistry::class)]
class BrowserRegistryTest extends TestCase
{
    public function testRegistryUsesTheBrowserAtTheConfiguredEndpoint(): void
    {
        $client = PlaywrightFactory::create();
        try {
            $server = $client->launchServer('chromium', [
                'host' => '127.0.0.1',
                'args' => ['--user-agent=RemoteRegistryTest'],
            ]);
            $registry = new BrowserRegistry(launchOptions: ['wsEndpoint' => $server->wsEndpoint()]);
            try {
                $page = $registry->getPage();
                $this->assertNotNull($page);
                $this->assertSame('RemoteRegistryTest', $page->evaluate('() => navigator.userAgent'));
            } finally {
                $registry->stop();
                $server->close();
            }
        } finally {
            $client->close();
        }
    }

    public function testStartPassesConfiguredChannelToPlaywright(): void
    {
        $browser = new BrowserRegistry(launchOptions: ['channel' => 'missing-channel-for-regression-test']);

        try {
            $this->expectException(PlaywrightException::class);
            $this->expectExceptionMessage('Unsupported chromium channel "missing-channel-for-regression-test"');

            $browser->start();
        } finally {
            $browser->stop();
        }
    }

    public function testStartInitializesContextAndPage(): void
    {
        $browser = new BrowserRegistry('chromium', true);
        $browser->start();

        $context = $browser->getContext();
        $page = $browser->getPage();

        $this->assertNotNull($context);
        $this->assertNotNull($page);

        $browser->stop();
    }

    public function testStartIsIdempotent(): void
    {
        $browser = new BrowserRegistry('chromium', true);
        $browser->start();

        $firstContext = $browser->getContext();

        // Calling start again should not create new context
        $browser->start();

        $secondContext = $browser->getContext();

        $this->assertSame($firstContext, $secondContext);

        $browser->stop();
    }

    public function testGetContextAutoStartsIfNotStarted(): void
    {
        $browser = new BrowserRegistry('chromium', true);
        $context = $browser->getContext();

        $this->assertNotNull($context);

        $browser->stop();
    }

    public function testRestartContextClosesOldContextAndStartsNew(): void
    {
        $browser = new BrowserRegistry('chromium', true);
        $browser->start();

        $firstContext = $browser->getContext();
        $firstPage = $browser->getPage();

        $browser->restartContext();

        $secondContext = $browser->getContext();
        $secondPage = $browser->getPage();

        // Context and page should be different instances after restart
        $this->assertNotSame($firstContext, $secondContext);
        $this->assertNotSame($firstPage, $secondPage);

        $browser->stop();
    }

    public function testResetClosesTheContextWhenTheTraceDirectoryIsAFile(): void
    {
        $registry = BrowserRegistry::fromConfig(new PlaywrightConfig(tracingEnabled: true, traceDir: __FILE__));

        try {
            $context = $registry->createSession()->getContext();
            self::assertNotNull($context);
            $browser = $context->browser();
            self::assertNotNull($browser);
            self::assertContains($context, $browser->contexts());

            $registry->resetSessions();

            self::assertNotContains($context, $browser->contexts());
        } finally {
            $registry->stop();
        }
    }

    public function testCreateSessionIsolatesCookies(): void
    {
        $browser = new BrowserRegistry('chromium', true);
        $first = $browser->createSession();
        $second = $browser->createSession();

        $firstContext = $first->getContext();
        $secondContext = $second->getContext();

        $this->assertNotNull($firstContext);
        $this->assertNotNull($secondContext);
        $this->assertNotSame($firstContext, $secondContext);
        $this->assertNotSame($first->getPage(), $second->getPage());

        $firstContext->addCookies([
            ['name' => 'session', 'value' => 'first', 'domain' => 'example.test', 'path' => '/'],
        ]);

        $this->assertSame('first', $firstContext->cookies()[0]['value']);
        $this->assertSame([], $secondContext->cookies());

        $browser->stop();
    }
}
