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

namespace Playwright\Symfony\Client;

use Playwright\Browser\BrowserContextInterface;
use Playwright\Browser\BrowserInterface;
use Playwright\Browser\BrowserType;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\Exception\PlaywrightExceptionInterface;
use Playwright\Page\PageInterface;
use Playwright\PlaywrightClient;
use Playwright\PlaywrightFactory;
use Psr\Log\NullLogger;

/**
 * Manages a shared Playwright browser and the isolated sessions created from it.
 *
 * This class acts as a factory and lifecycle manager for Playwright browser contexts and pages.
 * It handles browser startup, shutdown, session cleanup, and provides a centralized point for
 * browser configuration (browser type, headless mode, launch options).
 *
 * Primary role in architecture:
 * - Used by PlaywrightTestCase to share a single browser instance across multiple tests
 * - Provides browser context and page instances to PlaywrightKernelClient
 * - Manages browser lifecycle hooks (start, stop, restartContext)
 * - Configures request routing for the kernel-based interception flow
 *
 * Key responsibilities:
 * - Start/stop Playwright browsers (chromium, firefox, webkit)
 * - Create and manage browser contexts and pages
 * - Close contexts between tests for isolation while reusing the browser instance
 * - Set up routing callbacks for request interception via setupRouting()
 * - Launch the browser from a PlaywrightConfig, with environment variables (including PLAYWRIGHT_*) on top
 *
 * Usage:
 * - Typically instantiated in PlaywrightTestCase via BrowserRegistry::fromEnvironment(), or via
 *   BrowserRegistry::fromConfig() with the browser named by the bundle's test_browser option
 * - Browser instance is shared across the tests of the PHP process, or of a class with PLAYWRIGHT_REUSE_BROWSER=false
 * - Sessions are closed between tests to ensure test isolation
 *
 * This is NOT a browser itself - it's a registry/manager that creates and holds browser instances.
 *
 * @author Simon André <smn.andre@gmail.com>
 */
class BrowserRegistry implements BrowserSessionInterface
{
    private ?PlaywrightClient $client = null;
    private ?BrowserInterface $browser = null;
    private ?BrowserSessionInterface $session = null;
    /** @var array<int, BrowserSessionInterface> */
    private array $sessions = [];

    /**
     * The configuration the browser is launched with: $config, overridden by the other arguments.
     */
    private readonly PlaywrightConfig $config;

    /**
     * Configures the browser process shared by sessions created from this registry.
     *
     * $config supplies every launch and transport setting. The browser type, headless mode, and
     * the "channel", "wsEndpoint", "slowMo" and "args" launch options take precedence over it.
     *
     * @param array<string, mixed> $launchOptions
     */
    public function __construct(
        private readonly string $browserType = 'chromium',
        private readonly bool $headless = true,
        private readonly array $launchOptions = [],
        ?PlaywrightConfig $config = null,
    ) {
        $this->config = $this->resolveConfig($config ?? new PlaywrightConfig());
    }

    /**
     * Starts the registry's primary session if it has not been started yet.
     */
    public function start(): void
    {
        if (null !== $this->session) {
            return;
        }

        $this->session = $this->createSession();
    }

    /**
     * Whether this registry uses the same browser configuration as another registry.
     */
    public function equals(self $other): bool
    {
        return $this->browserType === $other->browserType
            && $this->headless === $other->headless
            && $this->launchOptions === $other->launchOptions
            && $this->config->toArray() === $other->config->toArray();
    }

    /**
     * Closes every session, the shared browser, and its Playwright client process.
     */
    public function stop(): void
    {
        // each close is best-effort: a broken connection - an exception thrown while handling a
        // routed request is re-raised by every later call - would otherwise abort before the
        // client is closed, leaving its Node process running for the rest of the PHP process
        $this->resetSessions();

        // the browser and its Node process outlive the context, so they need closing too
        $this->closeQuietly($this->browser);
        $this->closeQuietly($this->client);

        $this->browser = null;
        $this->client = null;
    }

    /**
     * Closes every managed session while keeping the shared browser reusable.
     */
    public function resetSessions(): void
    {
        foreach ($this->sessions as $session) {
            $this->closeQuietly($session);
        }

        $this->session = null;
        $this->sessions = [];
    }

    /**
     * Closes this registry and all resources it manages.
     */
    public function close(): void
    {
        $this->stop();
    }

    /**
     * Replaces the primary session while keeping the shared browser running.
     */
    public function restartContext(): void
    {
        $session = $this->session;
        $this->session = null;
        if (null !== $session) {
            unset($this->sessions[spl_object_id($session)]);
            $session->close();
        }

        $this->start();
    }

    /**
     * Returns the primary session's browser context, starting it when needed.
     */
    public function getContext(): ?BrowserContextInterface
    {
        $this->ensureStarted();

        return $this->session?->getContext();
    }

    /**
     * Returns the primary session's page, starting it when needed.
     */
    public function getPage(): ?PageInterface
    {
        $this->ensureStarted();

        return $this->session?->getPage();
    }

    /**
     * Registers request routing on the primary session's page.
     */
    public function setupRouting(callable $routeHandler): void
    {
        $this->ensureStarted();
        $this->session?->setupRouting($routeHandler);
    }

    /**
     * Whether the browser is configured to run headless.
     */
    public function isHeadless(): bool
    {
        return $this->headless;
    }

    /**
     * Returns the configured browser engine name.
     */
    public function getBrowserType(): string
    {
        return $this->browserType;
    }

    /**
     * Creates a registry from browser, headless, channel, and endpoint environment settings.
     */
    public static function fromEnvironment(): self
    {
        return self::fromConfig(new PlaywrightConfig());
    }

    /**
     * Creates a registry from a configuration, with the browser, headless, channel, and endpoint
     * environment settings on top of it.
     */
    public static function fromConfig(PlaywrightConfig $config): self
    {
        /** @var string|null $env */
        $env = $_ENV['PLAYWRIGHT_BROWSER'] ?? $_SERVER['PLAYWRIGHT_BROWSER'] ?? getenv('PLAYWRIGHT_BROWSER');
        $browserType = strtolower((string) $env);
        if (!in_array($browserType, ['chromium', 'firefox', 'webkit'], true)) {
            $browserType = $config->browser->value;
        }

        $headlessEnv = $_ENV['PLAYWRIGHT_HEADLESS'] ?? $_SERVER['PLAYWRIGHT_HEADLESS'] ?? getenv('PLAYWRIGHT_HEADLESS');
        $headless = is_string($headlessEnv) && '' !== $headlessEnv ? 'false' !== $headlessEnv : $config->headless;
        $channel = $_ENV['PLAYWRIGHT_CHANNEL'] ?? $_SERVER['PLAYWRIGHT_CHANNEL'] ?? (getenv('PLAYWRIGHT_CHANNEL') ?: null)
            ?? $_ENV['PW_CHANNEL'] ?? $_SERVER['PW_CHANNEL'] ?? getenv('PW_CHANNEL');
        $launchOptions = is_string($channel) && '' !== $channel ? ['channel' => $channel] : [];
        $wsEndpoint = $_ENV['PLAYWRIGHT_WS_ENDPOINT'] ?? $_SERVER['PLAYWRIGHT_WS_ENDPOINT'] ?? getenv('PLAYWRIGHT_WS_ENDPOINT');
        if (!is_string($wsEndpoint) || '' === trim($wsEndpoint)) {
            $wsEndpoint = $_ENV['PW_WS_ENDPOINT'] ?? $_SERVER['PW_WS_ENDPOINT'] ?? getenv('PW_WS_ENDPOINT');
        }

        if (is_string($wsEndpoint) && '' !== trim($wsEndpoint)) {
            $launchOptions['wsEndpoint'] = trim($wsEndpoint);
        }

        return new self($browserType, $headless, $launchOptions, $config);
    }

    /**
     * Launched here rather than via the Playwright facade: the facade discards the browser handle
     * and only closes its client on shutdown, so every context needed a whole new browser.
     */
    private function launchBrowser(): BrowserInterface
    {
        // the client applies the configuration to the browser builder; with an endpoint, launch()
        // connects to that browser and still applies slowMo and the timeout
        $this->client = PlaywrightFactory::create($this->config, $this->config->logger ?? new NullLogger());

        $builder = match ($this->config->browser) {
            BrowserType::FIREFOX => $this->client->firefox(),
            BrowserType::WEBKIT => $this->client->webkit(),
            default => $this->client->chromium(),
        };

        return $builder->launch();
    }

    /**
     * Applies the explicit browser type, headless mode and launch options over the given configuration.
     */
    private function resolveConfig(PlaywrightConfig $base): PlaywrightConfig
    {
        $browser = BrowserType::tryFrom($this->browserType) ?? BrowserType::CHROMIUM;

        $channel = $this->launchOptions['channel'] ?? null;
        $channel = is_string($channel) && '' !== $channel ? $channel : $base->channel;
        // a channel names a Chromium distribution
        if (BrowserType::CHROMIUM !== $browser) {
            $channel = null;
        }

        $slowMo = $this->launchOptions['slowMo'] ?? null;
        $args = $this->launchOptions['args'] ?? null;
        $wsEndpoint = $this->launchOptions['wsEndpoint'] ?? null;

        // PlaywrightTestCase controls trace retention per test. Automatic tracing
        // would try to save a second trace when closing each context.
        return new PlaywrightConfig(
            nodePath: $base->nodePath,
            minNodeVersion: $base->minNodeVersion,
            browser: $browser,
            channel: $channel,
            headless: $this->headless,
            timeoutMs: $base->timeoutMs,
            slowMoMs: is_numeric($slowMo) ? (int) $slowMo : $base->slowMoMs,
            args: is_array($args) && [] !== $args ? array_values(array_filter($args, 'is_string')) : $base->args,
            env: $base->env,
            downloadsDir: $base->downloadsDir,
            videosDir: $base->videosDir,
            screenshotDir: $base->screenshotDir,
            proxy: $base->proxy,
            logger: $base->logger,
            executablePath: $base->executablePath,
            wsEndpoint: is_string($wsEndpoint) && '' !== $wsEndpoint ? $wsEndpoint : $base->wsEndpoint,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function contextOptions(): array
    {
        $options = $this->launchOptions['context'] ?? null;

        if (!is_array($options)) {
            return [];
        }

        $typed = [];

        foreach ($options as $key => $value) {
            if (is_string($key)) {
                $typed[$key] = $value;
            }
        }

        return $typed;
    }

    /**
     * Creates an isolated context and page while reusing the browser process.
     *
     * The returned session is managed by this registry and remains open until closeSession(),
     * resetSessions(), or stop() closes it.
     */
    public function createSession(): BrowserSessionInterface
    {
        return $this->createSessionWithOptions([]);
    }

    /**
     * @param array<string, mixed> $options Playwright options for this context only
     */
    public function createSessionWithOptions(array $options): BrowserSessionInterface
    {
        $session = new BrowserSession($this->newContext(array_replace($this->contextOptions(), $options)));
        $this->sessions[spl_object_id($session)] = $session;

        return $session;
    }

    /**
     * Opens a context, on a new browser when the current one fails to open it.
     *
     * The browser is only replaced while no session is open, so a failure never closes
     * sessions that are still in use.
     *
     * @param array<string, mixed> $options
     */
    private function newContext(array $options): BrowserContextInterface
    {
        $replaceable = null !== $this->browser && [] === $this->sessions;
        $this->browser ??= $this->launchBrowser();

        try {
            return $this->browser->newContext($options);
        } catch (PlaywrightExceptionInterface|\ErrorException $failure) {
            // ErrorException: the base package raises a PHP warning before its own exception,
            // and an error handler that throws, such as the one of a Symfony debug kernel,
            // gets there first. An exception raised by the application is not caught.
            if (!$replaceable) {
                throw $failure;
            }
        }

        // the failure is the only signal that the browser crashed or that its Playwright process
        // is gone, as the base package still reports a crashed browser as connected: start over
        // once, and let a second failure through
        $this->stop();
        $this->browser = $this->launchBrowser();

        return $this->browser->newContext($options);
    }

    /**
     * Closes a session created by this registry without stopping the shared browser.
     *
     * @throws \InvalidArgumentException When the session is not managed by this registry
     */
    public function closeSession(BrowserSessionInterface $session): void
    {
        $id = spl_object_id($session);
        $managedSession = $this->sessions[$id] ?? null;

        if ($managedSession !== $session) {
            throw new \InvalidArgumentException('The browser session is not managed by this registry.');
        }

        unset($this->sessions[$id]);

        if ($this->session === $managedSession) {
            $this->session = null;
        }

        $managedSession->close();
    }

    private function closeQuietly(BrowserSessionInterface|BrowserInterface|PlaywrightClient|null $closable): void
    {
        try {
            $closable?->close();
        } catch (\Throwable) {
            // already unusable, nothing left to salvage
        }
    }

    private function ensureStarted(): void
    {
        if (null === $this->session) {
            $this->start();
        }
    }
}
