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
use Playwright\Network\RequestInterface;
use Playwright\Network\ResponseInterface;
use Playwright\Page\PageInterface;
use Playwright\Symfony\Client\Interception\AssetServer;
use Playwright\Symfony\Cookie\CookieJar;
use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Util\FormInteractor;
use Playwright\Symfony\Util\XPathHelper;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\TestBrowserToken;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\BrowserKit\Request as BrowserKitRequest;
use Symfony\Component\BrowserKit\Response as BrowserKitResponse;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\DomCrawler\Link;
use Symfony\Component\DomCrawler\UriResolver;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * BrowserKit client that intercepts browser requests and routes them through Symfony's HttpKernel.
 *
 * This is the core client for in-process E2E testing of Symfony applications. It combines a real
 * Playwright browser with Symfony's HttpKernel to enable full browser testing while maintaining
 * access to Symfony internals (services, events, profiler, request/response inspection).
 *
 * Primary role in architecture:
 * - Returned by PlaywrightTestCase client factories
 * - Intercepts HTTP requests from the browser to configured hosts (localhost, 127.0.0.1)
 * - Routes intercepted requests through Symfony's kernel in the same PHP process
 * - Provides access to last Symfony request/response for assertions
 * - Integrates AssetServer for fast static asset serving (bypasses kernel)
 *
 * How request interception works:
 * 1. User calls visit('/path') → navigates browser to http://localhost/path
 * 2. Browser makes HTTP request → intercepted via BrowserSessionInterface->setupRouting()
 * 3. Request matched against interceptedHosts → if matched, proceeds to step 4
 * 4. AssetServer checks if request is for static asset → if yes, serves directly
 * 5. Otherwise: RequestConverter → HttpKernel->handle() → Kernel->terminate() → ResponseConverter → browser
 * 6. Test can inspect via getLastSymfonyRequest(), getLastSymfonyResponse()
 *
 * Key features:
 * - In-process kernel execution (no real HTTP, no separate server)
 * - Full access to Symfony container, services, and profiler
 * - beforeRequest() and afterResponse() hooks for custom logic
 * - Cookie management and authentication helpers
 * - BrowserKit API compatibility (visit, click, submit, getCrawler)
 *
 * When to use:
 * - Testing your Symfony application with real browser behavior
 * - Need to inspect Symfony internals (request, response, services)
 * - Want fast E2E tests without network overhead
 *
 * When NOT to use:
 * - Testing external websites → use BrowserKit\PlaywrightClient instead
 * - Need real HTTP networking behavior → use BrowserKit\PlaywrightClient instead
 *
 * @final
 *
 * @extends AbstractBrowser<object, object>
 *
 * @author Simon André <smn.andre@gmail.com>
 */
class PlaywrightKernelClient extends AbstractBrowser
{
    private const FETCH_REDIRECT_SCRIPT = <<<'JS'
        (() => {
            const nativeFetch = window.fetch.bind(window);

            const withRedirectedFlag = (response, url) => new Proxy(response, {
                get(target, property) {
                    if (property === 'redirected') {
                        return true;
                    }

                    if (property === 'url') {
                        return url;
                    }

                    const value = Reflect.get(target, property, target);

                    return typeof value === 'function' ? value.bind(target) : value;
                },
            });

            window.fetch = async (input, init) => {
                let request = new Request(input, init);
                const bufferUpload = window[Symbol.for('playwright-php.bufferUploads')] === true && request.body
                    && /^multipart\/form-data\s*;/i.test(request.headers.get('Content-Type'))
                    && new URL(request.url).origin === window.location.origin;
                // Keep the browser's boundary and reuse the exact bytes for method-preserving redirects.
                let upload = bufferUpload ? await request.arrayBuffer() : null;
                if (upload) {
                    request = new Request(request, {body: upload});
                }

                for (let redirects = 0; redirects <= 10; ++redirects) {
                    const preservedRequest = upload ? request : request.clone();
                    const response = await nativeFetch(request);
                    const location = response.headers.get('X-Playwright-PHP-Redirect');

                    if (!location) {
                        return redirects === 0 ? response : withRedirectedFlag(response, request.url);
                    }

                    if (redirects === 10) {
                        throw new TypeError('Maximum redirect count exceeded');
                    }

                    const status = Number(response.headers.get('X-Playwright-PHP-Redirect-Status'));
                    const changeToGet = (status === 303 && preservedRequest.method !== 'GET' && preservedRequest.method !== 'HEAD')
                        || ((status === 301 || status === 302) && preservedRequest.method === 'POST');
                    const headers = new Headers(preservedRequest.headers);
                    const method = changeToGet ? 'GET' : preservedRequest.method;

                    if (changeToGet) {
                        upload = null;
                        headers.delete('Content-Length');
                        headers.delete('Content-Type');
                    } else if (upload && new URL(location).origin !== window.location.origin) {
                        throw new TypeError('Cannot replay a buffered upload across origins');
                    }

                    request = new Request(location, {
                        body: method === 'GET' || method === 'HEAD' ? undefined : upload ?? await preservedRequest.blob(),
                        cache: preservedRequest.cache,
                        credentials: preservedRequest.credentials,
                        headers,
                        keepalive: preservedRequest.keepalive,
                        method,
                        mode: preservedRequest.mode,
                        redirect: preservedRequest.redirect,
                        referrer: preservedRequest.referrer,
                        referrerPolicy: preservedRequest.referrerPolicy,
                        signal: preservedRequest.signal,
                    });
                }
            };
        })();
        JS;

    private ?SymfonyRequest $lastSymfonyRequest = null;
    private ?SymfonyResponse $lastSymfonyResponse = null;
    /** @var string[] */
    private array $interceptedHosts = ['localhost', '127.0.0.1', 'testapp.local'];
    private ?object $hookReceiver = null;
    private ?AssetServer $assetServer;
    private ?string $lastProfileToken = null;
    private bool $continuingRedirect = false;
    private bool $profileNextRequest = false;
    private ?bool $profilerWasEnabled = null;
    private bool $catchExceptions = true;
    private readonly BrowserSessionInterface $session;
    private ?string $pendingRedirect = null;
    /** The BrowserKit request whose navigation the kernel route has not handled yet */
    private ?BrowserKitRequest $pendingRequest = null;

    /**
     * Creates a client that routes browser requests through a Symfony kernel.
     *
     * @param array<string, mixed> $server
     * @param string[]|null        $interceptedHosts
     */
    public function __construct(
        BrowserSessionInterface $browser,
        private readonly HttpKernelInterface $kernel,
        private readonly RequestConverter $requestConverter,
        private readonly ResponseConverter $responseConverter,
        array $server = [],
        ?array $interceptedHosts = null,
        ?object $hookReceiver = null,
        ?AssetServer $assetServer = null,
        private readonly string $baseUrl = 'http://localhost',
        private ?LoggerInterface $logger = null,
        private readonly bool $debugLogging = false,
    ) {
        $this->session = $browser;

        parent::__construct($server, cookieJar: new CookieJar(
            $browser->getContext(...),
            fn (): string => parse_url($this->getPage()?->url() ?? '', \PHP_URL_HOST) ?: parse_url($this->getBaseUrl(), \PHP_URL_HOST) ?: 'localhost',
        ));

        if (null !== $interceptedHosts) {
            $this->interceptedHosts = $interceptedHosts;
        }

        $this->hookReceiver = $hookReceiver;
        $this->assetServer = $assetServer;
        $this->logger = $logger ?? new NullLogger();

        // registered before any route a test adds, so those run first and can fall back to the kernel
        $this->setupRequestInterception();

        $browser->getContext()?->addInitScript(self::FETCH_REDIRECT_SCRIPT);
    }

    /**
     * Controls whether exceptions thrown by the kernel are converted to responses.
     */
    public function catchExceptions(bool $catchExceptions): void
    {
        $this->catchExceptions = $catchExceptions;
    }

    /**
     * Buffers same-origin multipart fetch and asynchronous XHR uploads on subsequent page loads.
     */
    public function enableUploadBuffering(): void
    {
        $url = parse_url($this->baseUrl);
        if (!$this->shouldInterceptRequest($url) || !isset($url['scheme'], $url['host']) || !in_array($url['scheme'], ['http', 'https'], true)) {
            throw new \LogicException('Upload buffering requires an intercepted base URL.');
        }

        $origin = $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
        $script = file_get_contents(__DIR__.'/Interception/buffer-uploads.js');
        if (false === $script) {
            throw new \RuntimeException('Cannot read the upload buffering script.');
        }

        $page = $this->getPage() ?? throw new \LogicException('Upload buffering requires an active page.');
        $page->addInitScript('('.$script.')('.json_encode($origin, \JSON_THROW_ON_ERROR).');');
    }

    /**
     * Navigates the browser page to a path relative to the configured base URL, or to an absolute URL.
     */
    public function visit(string $path): PageInterface
    {
        $url = $this->getBaseUrl().$path;
        $parts = parse_url($path);

        // an absolute URL keeps its host, which must be one the kernel serves: any other would reach the network
        if (isset($parts['host'])) {
            $url = UriResolver::resolve($path, $this->getBaseUrl());

            if (!$this->shouldInterceptRequest($parts)) {
                throw new \InvalidArgumentException(sprintf('Cannot visit "%s": its host is not one of the intercepted hosts.', $path));
            }
        }

        $this->log('debug', 'Navigating with Playwright', ['url' => $url]);
        $page = $this->session->getPage();

        if (null === $page) {
            throw new \RuntimeException('No page available. Browser may not be started.');
        }

        $this->selectDocument($page, $page->goto($url));

        return $page;
    }

    /**
     * Navigates to the target of the redirect the browser was stopped on.
     */
    public function followRedirect(): Crawler
    {
        if (null === $target = $this->pendingRedirect) {
            throw new \LogicException('The last request was not a redirect the browser was stopped on.');
        }

        $this->pendingRedirect = null;
        $page = $this->session->getPage();

        if (null === $page) {
            throw new \RuntimeException('No page available. Browser may not be started.');
        }

        $this->selectDocument($page, $page->goto($target));

        return $this->getCrawler();
    }

    /**
     * Returns the client's Playwright page, or null after its session is closed.
     */
    public function getPage(): ?PageInterface
    {
        return $this->session->getPage();
    }

    /**
     * Returns the client's isolated browser context, or null after its session is closed.
     */
    public function context(): ?BrowserContextInterface
    {
        return $this->session->getContext();
    }

    /**
     * Clicks a BrowserKit link in the live page and returns its updated crawler.
     *
     * @param array<string, mixed> $serverParameters
     */
    public function click(Link $link, array $serverParameters = []): Crawler
    {
        $xpath = XPathHelper::buildXPath($link->getNode());
        $page = $this->getPage();
        if (null === $page) {
            throw new \RuntimeException('No page available');
        }

        $page->locator('xpath='.$xpath)->click();

        return $this->getCrawler();
    }

    /**
     * Fills and submits a BrowserKit form in the live page.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $serverParameters
     */
    public function submit(Form $form, array $values = [], array $serverParameters = []): Crawler
    {
        if (!empty($values)) {
            $form->setValues($values);
        }

        $page = $this->getPage();
        if (null === $page) {
            throw new \RuntimeException('No page available');
        }

        FormInteractor::fill($page, $form);

        // Submit via JS to trigger Playwright's network interception
        $xpath = XPathHelper::buildXPath($form->getNode());
        $page->locator('xpath='.$xpath)->evaluate('el => el.requestSubmit ? el.requestSubmit() : el.submit()');

        // Wait for any navigation to complete
        try {
            $page->waitForLoadState('networkidle', ['timeout' => 2000]);
        } catch (\Throwable) {
            // Ignore timeout, we'll try to get content anyway
        }

        return $this->getCrawler();
    }

    /**
     * Returns a crawler built from the live page content.
     */
    public function getCrawler(): Crawler
    {
        $page = $this->getPage();
        if (null === $page) {
            return new Crawler('', $this->baseUrl);
        }

        for ($retryCount = 0; $retryCount < 5; ++$retryCount) {
            $crawler = $this->readCrawler($page);
            if (null !== $crawler) {
                return $crawler;
            }
            usleep(200000); // 200ms
        }

        return new Crawler('', $page->url());
    }

    /**
     * Reads the live page content once, without waiting for a navigation in progress.
     *
     * Returns null while the page is navigating, so callers can apply their own deadline.
     *
     * @internal
     */
    public function readCurrentCrawler(): ?Crawler
    {
        $page = $this->getPage();

        return null === $page ? new Crawler('', $this->baseUrl) : $this->readCrawler($page);
    }

    private function readCrawler(PageInterface $page): ?Crawler
    {
        try {
            return new Crawler($page->content() ?? '', $page->url());
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'navigating')) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Adds or replaces a cookie in both Playwright and BrowserKit.
     *
     * @param array<string, mixed> $options
     */
    public function setCookie(string $name, string $value, array $options = []): void
    {
        // Extract domain from baseUrl if not provided
        $domain = $options['domain'] ?? parse_url($this->getBaseUrl(), PHP_URL_HOST) ?? 'localhost';

        $cookie = array_merge([
            'name' => $name,
            'value' => $value,
            'domain' => $domain,
            'path' => $options['path'] ?? '/',
        ], $options);

        // Ensure expires is int if set
        if (isset($cookie['expires'])) {
            if (is_int($cookie['expires'])) {
                // Already an int, nothing to do
            } elseif (is_numeric($cookie['expires'])) {
                $cookie['expires'] = (int) $cookie['expires'];
            } else {
                unset($cookie['expires']); // Invalid value, remove it
            }
        }

        /** @var array{name: string, value: string, url?: string, domain?: string, path?: string, expires?: int, httpOnly?: bool, secure?: bool, sameSite?: 'Lax'|'None'|'Strict'} $cookie */
        $context = $this->session->getContext();

        if (null === $context) {
            throw new \RuntimeException('Browser context is null - browser may not be started');
        }

        $context->addCookies([$cookie]);
    }

    /**
     * Returns a browser cookie value for the given URL.
     */
    public function getCookie(string $name, ?string $url = null): ?string
    {
        $url ??= $this->getBaseUrl();
        $cookies = $this->session->getContext()?->cookies([$url]) ?? [];

        foreach ($cookies as $cookie) {
            if ($cookie['name'] === $name) {
                $value = $cookie['value'];

                return '' === $value ? null : $value;
            }
        }

        return null;
    }

    /**
     * Clears every cookie from Playwright and BrowserKit.
     */
    public function clearCookies(): void
    {
        $this->getCookieJar()->clear();
    }

    /**
     * Removes a cookie from Playwright and BrowserKit.
     */
    public function clearCookie(string $name, ?string $domain = null, string $path = '/'): void
    {
        $domain = $domain ?: (parse_url($this->getBaseUrl(), \PHP_URL_HOST) ?: 'localhost');

        $this->getCookieJar()->expire($name, $path ?: '/', $domain);
    }

    /**
     * Sets the legacy AUTH cookie used by the package's simple authentication helper.
     *
     * @param array<string, mixed> $context
     */
    public function authenticate(string $identifier = 'user', array $context = []): void
    {
        $payload = json_encode(['id' => $identifier, 'ctx' => $context], JSON_THROW_ON_ERROR);
        $this->setCookie('AUTH', $payload);
    }

    /**
     * Stores a Symfony security token and synchronizes its session cookie to Playwright.
     *
     * @param array<string, mixed> $tokenAttributes
     *
     * @return $this
     */
    public function loginUser(object $user, string $firewallContext = 'main', array $tokenAttributes = []): static
    {
        $container = $this->getContainer();
        if (null === $container) {
            throw new \LogicException(sprintf('"%s" requires a Symfony KernelInterface instance.', __METHOD__));
        }

        if (!$container->has('security.untracked_token_storage')) {
            throw new \LogicException('The SecurityBundle is not registered in your application. Try running "composer require symfony/security-bundle".');
        }

        if (!$user instanceof UserInterface) {
            throw new \LogicException(sprintf('The first argument of "%s" must be an instance of "%s", "%s" provided.', __METHOD__, UserInterface::class, get_debug_type($user)));
        }

        $token = new TestBrowserToken($user->getRoles(), $user, $firewallContext);
        $token->setAttributes($tokenAttributes);

        $tokenStorage = $container->get('security.untracked_token_storage');
        if (!$tokenStorage instanceof TokenStorageInterface) {
            throw new \LogicException(sprintf('The "security.untracked_token_storage" service must implement "%s".', TokenStorageInterface::class));
        }
        $tokenStorage->setToken($token);

        $session = $this->getSession();
        if (null === $session) {
            return $this;
        }

        try {
            $session->set('_security_'.$firewallContext, serialize($token));
        } catch (\Throwable $e) {
            throw new \LogicException(sprintf('Cannot store the security token in the session: the user object of class "%s" is not serializable.', $user::class), 0, $e);
        }

        $session->save();
        $this->setCookie($session->getName(), $session->getId(), ['httpOnly' => true]);

        return $this;
    }

    /**
     * Clears the selected Symfony firewall token and its browser session cookie.
     *
     * @return $this
     */
    public function logout(string $firewallContext = 'main'): static
    {
        $this->clearCookie('AUTH');

        $container = $this->getContainer();
        if (null === $container) {
            return $this;
        }

        if ($container->has('security.untracked_token_storage')) {
            $tokenStorage = $container->get('security.untracked_token_storage');
            if ($tokenStorage instanceof TokenStorageInterface) {
                $tokenStorage->setToken(null);
            }
        }

        $session = $this->getSession();
        if (null === $session) {
            return $this;
        }

        $session->remove('_security_'.$firewallContext);
        $session->save();
        $this->clearCookie($session->getName());

        return $this;
    }

    /**
     * Returns the Symfony session associated with the browser's session cookie.
     */
    public function getSession(): ?SessionInterface
    {
        $container = $this->getContainer();
        if (null === $container) {
            return null;
        }

        if (!$container->has('session.factory')) {
            return null;
        }

        $sessionFactory = $container->get('session.factory');
        if (!$sessionFactory instanceof SessionFactoryInterface) {
            throw new \LogicException(sprintf('The "session.factory" service must implement "%s".', SessionFactoryInterface::class));
        }

        $session = $sessionFactory->createSession();

        if (null !== $sessionId = $this->getCookie($session->getName())) {
            $session->setId($sessionId);
        }

        $session->start();

        return $session;
    }

    /**
     * Returns the last Symfony request handled through browser interception.
     */
    public function getLastSymfonyRequest(): ?SymfonyRequest
    {
        return $this->lastSymfonyRequest;
    }

    /**
     * Returns the intercepted Symfony request when available, otherwise the BrowserKit request.
     */
    public function getRequest(): object
    {
        return $this->lastSymfonyRequest ?? parent::getRequest();
    }

    /**
     * Returns the last Symfony response handled through browser interception.
     */
    public function getLastSymfonyResponse(): ?SymfonyResponse
    {
        return $this->lastSymfonyResponse;
    }

    /**
     * Returns the kernel's test container when available, exposing private test services.
     *
     * Returns null when the configured HttpKernelInterface does not implement KernelInterface.
     */
    public function getContainer(): ?ContainerInterface
    {
        if (!$this->kernel instanceof KernelInterface) {
            return null;
        }

        $container = $this->kernel->getContainer();

        if (!$container->has('test.service_container')) {
            return $container;
        }

        $testContainer = $container->get('test.service_container');

        return $testContainer instanceof ContainerInterface ? $testContainer : $container;
    }

    /**
     * Enable the profiler for the next request, mirroring KernelBrowser::enableProfiler().
     */
    public function enableProfiler(): void
    {
        $this->profileNextRequest = true;
    }

    /**
     * Returns the intercepted Symfony response when available, otherwise the BrowserKit response.
     */
    public function getResponse(): object
    {
        return $this->lastSymfonyResponse ?? parent::getResponse();
    }

    /**
     * Returns the profile collected for the last profiled request.
     */
    public function getProfile(): ?Profile
    {
        if (null === $this->lastProfileToken) {
            return null;
        }

        return $this->profiler()?->loadProfile($this->lastProfileToken);
    }

    /**
     * Returns the base URL used to resolve relative navigation paths.
     */
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Replaces the host names whose requests are routed through the Symfony kernel.
     *
     * @param string[] $hosts
     */
    public function setInterceptedHosts(array $hosts): void
    {
        $this->interceptedHosts = $hosts;
    }

    /**
     * Returns the host names whose requests are routed through the Symfony kernel.
     *
     * @return string[]
     */
    public function getInterceptedHosts(): array
    {
        return $this->interceptedHosts;
    }

    /**
     * Navigates to the request's URI, and has the kernel handle that navigation as the BrowserKit request:
     * with its method, parameters, files, body and server parameters.
     *
     * @param BrowserKitRequest $request
     */
    protected function doRequest(object $request): BrowserKitResponse
    {
        $previousResponse = $this->lastSymfonyResponse;
        $this->pendingRequest = $request;

        try {
            // a navigation that only changes the fragment sends no request
            $this->visit(explode('#', $request->getUri(), 2)[0]);
        } catch (\Throwable $e) {
            // the browser does not navigate to a 204, a 205 or a download, and Playwright reports that as an error
            $response = $this->lastSymfonyResponse;
            $staysOnPage = $response !== $previousResponse
                && (in_array($response?->getStatusCode(), [204, 205], true) || str_contains($e->getMessage(), 'Download is starting'));

            if (!$staysOnPage) {
                throw $e;
            }
        } finally {
            // left over when a test route answers the navigation instead of the kernel
            $this->pendingRequest = null;
        }

        $response = $this->lastSymfonyResponse;
        if (null === $response) {
            return new BrowserKitResponse('No response captured', 500);
        }

        $browserResponse = new BrowserKitResponse(
            $response->getContent() ?: '',
            $response->getStatusCode(),
            $this->responseConverter->formatHeaders($response->headers->all())
        );

        $jar = $this->getCookieJar();

        if ($jar instanceof CookieJar) {
            $jar->skipResponseCookies($browserResponse);
        }

        return $browserResponse;
    }

    private function selectDocument(PageInterface $page, ?ResponseInterface $response): void
    {
        $container = $this->getContainer();
        if ($container?->has(RequestJournal::class)) {
            $journal = $container->get(RequestJournal::class);
            \assert($journal instanceof RequestJournal);
            $journal->selectDocument($page, $response);
        }
    }

    /**
     * Resolves a relative URI against base_url until a first request gives BrowserKit a URI to resolve it against.
     */
    protected function getAbsoluteUri(string $uri): string
    {
        if ($this->history->isEmpty() && !preg_match('{^https?://}i', $uri)) {
            // a path is prefixed with base_url, as visit() does
            return str_starts_with($uri, '/') && !str_starts_with($uri, '//')
                ? $this->getBaseUrl().$uri
                : UriResolver::resolve($uri, $this->getBaseUrl());
        }

        return parent::getAbsoluteUri($uri);
    }

    private function setupRequestInterception(): void
    {
        $this->session->setupRouting(function (mixed $route): void {
            if (!is_object($route) || !method_exists($route, 'request')) {
                return;
            }
            $request = $route->request();
            \assert($request instanceof RequestInterface);
            // A routed document can also be a child frame. Wait for goto() to identify the main response.
            if ('document' === $request->resourceType() && null !== $page = $this->getPage()) {
                $this->selectDocument($page, null);
            }
            $url = parse_url($request->url());

            if (!$this->shouldInterceptRequest($url)) {
                $this->log('debug', 'Falling back for external request', [
                    'url' => $request->url(),
                    'method' => $request->method(),
                ]);
                // not continue(): that would skip context routes on its way to the network
                if (method_exists($route, 'fallback')) {
                    $route->fallback();
                }

                return;
            }

            if (
                $this->assetServer
                && $this->assetServer->supports($request->url(), $request->method())
            ) {
                $assetResponse = $this->assetServer->handle($request->url(), $request->method());
                if (null !== $assetResponse) {
                    $this->log('debug', 'AssetServer fulfilled request', [
                        'url' => $request->url(),
                        'method' => $request->method(),
                    ]);
                    if (method_exists($route, 'fulfill')) {
                        $route->fulfill($assetResponse);
                    }

                    return;
                }

                $this->log('debug', 'AssetServer miss falling back to kernel', [
                    'url' => $request->url(),
                    'method' => $request->method(),
                ]);
            }

            // the document request of the navigation doRequest() started carries its BrowserKit request
            $browserKitRequest = null;

            if (null !== $this->pendingRequest && 'document' === $request->resourceType()) {
                $browserKitRequest = $this->pendingRequest;
                $this->pendingRequest = null;
            }

            $response = $this->handleInternalRequest($request, $browserKitRequest);
            $location = $response->headers->get('location');
            $statusCode = $response->getStatusCode();
            $isRedirectNavigation = 'document' === $request->resourceType()
                && (
                    in_array($statusCode, [301, 302, 303], true)
                    || ('GET' === $request->method() && in_array($statusCode, [307, 308], true))
                )
                && null !== $location
                && '' !== $location;

            if ('document' === $request->resourceType()) {
                $this->pendingRedirect = null;
            }

            if ($isRedirectNavigation && !$this->isFollowingRedirects()) {
                // stop the browser on the url that redirected, as BrowserKit does. the status and
                // Location stay on getLastSymfonyResponse() for the caller to inspect, and the body
                // has to go: a RedirectResponse carries a meta refresh that navigates whatever the
                // status says
                $this->pendingRedirect = UriResolver::resolve($location, $request->url());

                if (method_exists($route, 'fulfill')) {
                    $route->fulfill([
                        'status' => 200,
                        'headers' => $this->fulfillHeadersWithoutLocation($response),
                        'body' => '',
                    ]);
                }

                return;
            }

            if ($isRedirectNavigation) {
                // Route::redirectNavigationRequest() is @internal in playwright-php/playwright.
                // Depending on it is deliberate, so its absence must fail loudly: falling back to
                // a plain fulfill() would leave the page on the 3xx with no error of any kind.
                if (!method_exists($route, 'redirectNavigationRequest')) {
                    throw new \RuntimeException(sprintf('Cannot follow the %d redirect to "%s": %s::redirectNavigationRequest() is missing. Upgrade playwright-php/playwright to 1.4.0 or later.', $statusCode, $location, get_debug_type($route)));
                }

                $this->continuingRedirect = true;
                $route->redirectNavigationRequest(
                    UriResolver::resolve($location, $request->url()),
                    ['headers' => $this->fulfillHeadersWithoutLocation($response)],
                );

                return;
            }

            if (
                'fetch' === $request->resourceType()
                && in_array($statusCode, [301, 302, 303, 307, 308], true)
                && null !== $location
                && '' !== $location
                && method_exists($route, 'fulfill')
            ) {
                $headers = $this->fulfillHeadersWithoutLocation($response);
                $headers['X-Playwright-PHP-Redirect'] = UriResolver::resolve($location, $request->url());
                $headers['X-Playwright-PHP-Redirect-Status'] = (string) $statusCode;

                $route->fulfill([
                    'status' => 200,
                    'headers' => $headers,
                    'body' => '',
                ]);

                return;
            }

            if (method_exists($route, 'fulfill')) {
                $route->fulfill($this->responseConverter->prepareFulfillOptions($response));
            }
        });
    }

    /**
     * @param array<string, mixed>|false $url
     */
    private function shouldInterceptRequest(array|false $url): bool
    {
        if (!is_array($url) || !isset($url['host'])) {
            return false;
        }

        $host = $url['host'];

        if (!is_string($host) || '' === $host) {
            return false;
        }

        $hostWithPort = $host;
        $port = $url['port'] ?? null;

        if (is_int($port) && $port > 0) {
            $hostWithPort .= ':'.$port;
        }

        return in_array($host, $this->interceptedHosts, true) || in_array($hostWithPort, $this->interceptedHosts, true);
    }

    /**
     * @return array<mixed, mixed>
     */
    private function fulfillHeadersWithoutLocation(SymfonyResponse $response): array
    {
        $fulfillOptions = $this->responseConverter->prepareFulfillOptions($response);
        $headers = is_array($fulfillOptions['headers'] ?? null) ? $fulfillOptions['headers'] : [];
        unset($headers['location'], $headers['Location']);

        return $headers;
    }

    private function handleInternalRequest(RequestInterface $playwrightRequest, ?BrowserKitRequest $browserKitRequest = null): SymfonyResponse
    {
        $symfonyRequest = null === $browserKitRequest
            ? $this->requestConverter->convertToSymfonyRequest($playwrightRequest)
            : $this->requestConverter->convertBrowserKitRequest($browserKitRequest, $playwrightRequest);
        $startedAt = microtime(true);

        $this->beforeRequest($symfonyRequest);

        // Capture any debug output that might be generated
        $bufferLevel = ob_get_level();
        ob_start();

        try {
            $this->lastSymfonyRequest = $symfonyRequest;
            $this->startProfiling();
            $response = $this->kernel->handle($symfonyRequest, HttpKernelInterface::MAIN_REQUEST, $this->catchExceptions);
            $this->lastSymfonyResponse = $response;

            if ($this->kernel instanceof TerminableInterface) {
                $this->kernel->terminate($symfonyRequest, $response);
            }

            // only after terminate: that is where the profile is written to storage
            $this->stopProfiling();

            $token = $response->headers->get('X-Debug-Token');
            $continuingRedirect = $this->continuingRedirect;
            $this->continuingRedirect = false;

            // a request that was not profiled must not report the previous profile, but only a
            // fresh navigation replaces it: the hops of a redirect and the subresources of a page
            // belong to the navigation that was profiled, and would otherwise erase its token
            if (null !== $token) {
                $this->lastProfileToken = $token;
            } elseif ('document' === $playwrightRequest->resourceType() && !$continuingRedirect) {
                $this->lastProfileToken = null;
            }

            // Only clean the buffer if we started it
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            $this->afterResponse($response);

            $this->log('info', 'Fulfilled intercepted request', [
                'method' => $symfonyRequest->getMethod(),
                'uri' => $symfonyRequest->getUri(),
                'status_code' => $response->getStatusCode(),
                'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
            ]);

            return $response;
        } catch (\Throwable $e) {
            $this->stopProfiling();

            // Clean up output buffers even when an exception occurs
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            $this->log('error', 'Exception while handling intercepted request', [
                'method' => $symfonyRequest->getMethod(),
                'uri' => $symfonyRequest->getUri(),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ], false);

            throw $e;
        }
    }

    protected function beforeRequest(SymfonyRequest $request): void
    {
        if ($this->hookReceiver && method_exists($this->hookReceiver, 'beforeRequest')) {
            $this->hookReceiver->beforeRequest($request);
        }
    }

    protected function afterResponse(SymfonyResponse $response): void
    {
        if ($this->hookReceiver && method_exists($this->hookReceiver, 'afterResponse')) {
            $this->hookReceiver->afterResponse($response);
        }
    }

    private function startProfiling(): void
    {
        if (!$this->profileNextRequest) {
            return;
        }

        $this->profileNextRequest = false;

        // Kernel::handle() boots the kernel, and booting an already booted kernel resets the
        // services tagged kernel.reset, which puts the profiler back to its configured "collect"
        // setting. Boot here so that reset happens before the profiler is enabled: otherwise every
        // request after the first is handled with profiling switched back off.
        if ($this->kernel instanceof KernelInterface) {
            $this->kernel->boot();
        }

        if (!$profiler = $this->profiler()) {
            return;
        }

        $this->profilerWasEnabled = $profiler->isEnabled();
        $profiler->enable();
    }

    /**
     * Restores whatever state the profiler was in before the request, so an application that
     * collects globally is not silently switched off.
     */
    private function stopProfiling(): void
    {
        if (null === $this->profilerWasEnabled) {
            return;
        }

        $wasEnabled = $this->profilerWasEnabled;
        $this->profilerWasEnabled = null;

        if (!$wasEnabled) {
            $this->profiler()?->disable();
        }
    }

    private function profiler(): ?Profiler
    {
        $container = $this->getContainer();

        if (!$container?->has('profiler')) {
            return null;
        }

        $profiler = $container->get('profiler');

        return $profiler instanceof Profiler ? $profiler : null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = [], bool $requiresDebug = true): void
    {
        if ($requiresDebug && !$this->debugLogging) {
            return;
        }

        if (null !== $this->logger) {
            $this->logger->log($level, $message, $context);
        }
    }
}
