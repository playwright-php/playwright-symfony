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

namespace Playwright\Symfony\Test\Assert;

use Playwright\Assertions\Failure\AssertionException;
use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;
use Playwright\Testing\Expect;
use Playwright\Testing\ExpectDecorator;
use Playwright\Testing\ExpectInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author Simon André <smn.andre@gmail.com>
 */
trait PlaywrightTestAssertionsTrait
{
    protected function assertPageContains(string $text): void
    {
        $content = $this->getPage()->content() ?? '';
        $this->assertStringContainsString($text, $content);
    }

    protected function assertPageNotContains(string $text): void
    {
        $content = $this->getPage()->content() ?? '';
        $this->assertStringNotContainsString($text, $content);
    }

    protected function assertSelectorVisible(string $selector): void
    {
        try {
            $this->expectSelector($selector)->toBeVisible();
        } catch (AssertionException $e) {
            $this->fail("Selector '$selector' is not visible.\n".$e->getMessage());
        }
    }

    protected function assertSelectorHidden(string $selector): void
    {
        try {
            $this->expectSelector($selector)->toBeHidden();
        } catch (AssertionException $e) {
            $this->fail("Selector '$selector' is not hidden.\n".$e->getMessage());
        }
    }

    /**
     * Timeout in milliseconds for the visibility helpers, or null for the Playwright default.
     *
     * @internal
     */
    protected function getVisibilityAssertionTimeout(): ?int
    {
        return null;
    }

    private function expectSelector(string $selector): ExpectInterface
    {
        $expect = $this->expect($this->getPage()->locator($selector));
        $timeout = $this->getVisibilityAssertionTimeout();

        return null === $timeout ? $expect : $expect->withTimeout(max(0, $timeout));
    }

    /**
     * Create assertions for a page or locator using the tracing context of its page.
     */
    protected function expect(LocatorInterface|PageInterface $subject): ExpectInterface
    {
        $page = $subject instanceof PageInterface ? $subject : $subject->page();

        return new ExpectDecorator(new Expect($subject, $page->context()->tracing()), $this);
    }

    protected function assertResponseStatusCode(int $expectedCode): void
    {
        $response = $this->getLastResponse();
        $this->assertNotNull($response, 'No response available');
        $this->assertSame($expectedCode, $response->getStatusCode(), sprintf('Expected status code %d, got %d', $expectedCode, $response->getStatusCode()));
    }

    protected function assertResponseIsRedirect(): void
    {
        $response = $this->getLastResponse();
        $this->assertNotNull($response, 'No response available');
        $this->assertTrue($response->isRedirect(), sprintf('Expected redirect response, got %d', $response->getStatusCode()));
    }

    protected function click(string $selector): void
    {
        $this->getPage()->locator($selector)->click();
    }

    protected function fill(string $selector, string $value): void
    {
        $this->getPage()->locator($selector)->fill($value);
    }

    protected function select(string $selector, string $value): void
    {
        $this->getPage()->locator($selector)->selectOption($value);
    }

    protected function check(string $selector): void
    {
        $this->getPage()->locator($selector)->check();
    }

    protected function uncheck(string $selector): void
    {
        $this->getPage()->locator($selector)->uncheck();
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function waitForSelector(string $selector, array $options = []): void
    {
        $this->getPage()->waitForSelector($selector, $options);
    }

    protected function screenshot(string $path): void
    {
        $this->getPage()->screenshot($path);
    }

    /**
     * Must be implemented by the class using this trait.
     */
    abstract protected function getPage(): PageInterface;

    /**
     * Must be implemented by the class using this trait.
     */
    abstract protected function getLastResponse(): ?Response;
}
