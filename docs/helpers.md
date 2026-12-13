# Helper & Assertion Reference

This bundle provides a comprehensive set of test helpers to make E2E testing straightforward and productive. All helpers
are available on `Playwright\Symfony\Test\PlaywrightTestCase`.

## Navigation Helpers

### `visit(string $path): PageInterface`

Navigate to a path and return the Playwright Page instance.

**Parameters:**

- `$path` - Path relative to the configured `base_url`, or an absolute URL on one of the `intercepted_hosts`

**Returns:** `PageInterface` - The Playwright Page object

**Example:**

```php
public function testNavigate(): void
{
    $page = $this->visit('/login');
    $this->assertPageContains('Login');
}
```

### `getPage(): PageInterface`

Get the current Playwright Page instance.

**Returns:** `PageInterface` - The active Page object

**Example:**

```php
public function testGetPage(): void
{
    $this->visit('/dashboard');
    $page = $this->getPage();

    $page->click('#menu-toggle');
}
```

### `getPlaywrightClient(): PlaywrightKernelClient`

Return the primary client, creating it on first use and reusing it for the current test.

**Example:**

```php
public function testClient(): void
{
    $client = static::getPlaywrightClient();
    $client->visit('/form');
    $client->getPage()->fill('#email', 'user@example.com');
}
```

### `createPlaywrightClient(): PlaywrightKernelClient`

Create a fresh client backed by an isolated browser context and page. Clients created during one test share the browser
process and Symfony kernel, but not cookies or browser storage.

**Example:**

```php
public function testTwoUsers(): void
{
    $alice = static::getPlaywrightClient();
    $bob = static::createPlaywrightClient();
}
```

## Assertion Helpers

These assertions are provided by `PlaywrightTestAssertionsTrait` which is included in `PlaywrightTestCase`.

### `expect(LocatorInterface|PageInterface $subject): ExpectInterface`

Create a fluent, auto-waiting expectation for a locator or page. Expectations retry until they pass or reach their
timeout, are counted by PHPUnit, and appear as groups in the subject's browser trace when tracing is active.

```php
public function testAsyncStatus(): void
{
    $page = $this->visit('/jobs/123');

    $this->expect($page->locator('.status'))->toContainText('Complete');
    $this->expect($page)->toHaveURL('http://localhost/jobs/123/complete');
}
```

Use `withTimeout(1000)` to change the retry timeout for an expectation. The default is 5 seconds.
Retries read the current browser state; they do not repeat clicks, submissions, or other test actions.

### `assertPageContains(string $text): void`

Assert that the page HTML contains the specified text.

**Example:**

```php
public function testContent(): void
{
    $this->visit('/welcome');
    $this->assertPageContains('Welcome to our site');
}
```

### `assertPageNotContains(string $text): void`

Assert that the page HTML does not contain the specified text.

**Example:**

```php
public function testNoErrors(): void
{
    $this->visit('/dashboard');
    $this->assertPageNotContains('Error');
}
```

### `assertSelectorExists(string $selector): void`

Assert that a CSS selector exists on the page.

**Example:**

```php
public function testElement(): void
{
    $this->visit('/profile');
    $this->assertSelectorExists('.user-avatar');
    $this->assertSelectorExists('button[type="submit"]');
}
```

### `assertSelectorNotExists(string $selector): void`

Assert that a CSS selector does not exist on the page.

**Example:**

```php
public function testHidden(): void
{
    $this->visit('/public-page');
    $this->assertSelectorNotExists('.admin-menu');
}
```

The Symfony DOM assertions retry against fresh snapshots of the browser document for up to 5 seconds:

- `assertSelectorExists()`, `assertSelectorNotExists()` and `assertSelectorCount()`;
- `assertSelectorTextContains()`, `assertSelectorTextSame()` and `assertSelectorTextNotContains()`, including their `assertAnySelector*()` variants;
- `assertPageTitleSame()` and `assertPageTitleContains()`;
- `assertInputValueSame()`, `assertInputValueNotSame()`, `assertCheckboxChecked()` and `assertCheckboxNotChecked()`;
- `assertFormValue()` and `assertNoFormValue()`.

Their public static signatures and custom failure messages stay compatible with Symfony. Comparisons keep Symfony's
rules: text assertions inspect the first match, `assertAnySelector*()` uses Symfony's any-match constraints, and exact
text comparison normalizes whitespace. Intermediate attempts do not increase the PHPUnit assertion count.

Override `protected static function getDomAssertionTimeout(): int` to change this timeout in milliseconds. Returning
`0` checks the current document once. An invalid selector fails immediately.

`assertSelectorVisible()` and `assertSelectorHidden()` use auto-waiting Playwright expectations. Use `$this->expect()`
for browser properties such as an input's current value (`toHaveValue()`) or a custom timeout (`withTimeout()`).
The Symfony input and form assertions continue to inspect HTML attributes and successful form fields through DomCrawler.
`assertPageContains()` and `assertPageNotContains()` inspect the page HTML once.

### `waitForSelector(string $selector, array $options = []): void`

Wait for a selector to appear on the page.

**Example:**

```php
public function testAsync(): void
{
    $page = $this->visit('/products');
    $page->click('#load-more');

    $this->waitForSelector('.product-10');
}
```

## Additional Test Helpers

These are convenience methods that forward to the Playwright Page API:

### `click(string $selector): void`

Click an element matching the selector.

**Example:**

```php
public function testClick(): void
{
    $this->visit('/form');
    $this->click('button[type="submit"]');
}
```

### `fill(string $selector, string $value): void`

Fill an input field with a value.

**Example:**

```php
public function testFill(): void
{
    $this->visit('/contact');
    $this->fill('#name', 'John Doe');
    $this->fill('#email', 'john@example.com');
}
```

### `select(string $selector, string $value): void`

Select an option from a dropdown.

**Example:**

```php
public function testSelect(): void
{
    $this->visit('/register');
    $this->select('#country', 'US');
}
```

### `check(string $selector): void`

Check a checkbox.

**Example:**

```php
public function testCheck(): void
{
    $this->visit('/preferences');
    $this->check('#newsletter');
}
```

### `uncheck(string $selector): void`

Uncheck a checkbox.

**Example:**

```php
public function testUncheck(): void
{
    $this->visit('/preferences');
    $this->uncheck('#notifications');
}
```

### `screenshot(string $path): void`

Take a screenshot and save it to the specified path.

**Example:**

```php
public function testScreenshot(): void
{
    $this->visit('/dashboard');
    $this->screenshot('/tmp/dashboard.png');
}
```

## Cookie & Session Helpers

### `setCookie(string $name, string $value, array $options = []): void`

Set a cookie in the browser context.

**Parameters:**

- `$name` - Cookie name
- `$value` - Cookie value
- `$options` - Optional cookie attributes (path, domain, expires, etc.)

**Example:**

```php
public function testSetCookie(): void
{
    $this->setCookie('theme', 'dark');
    $this->setCookie('session_id', 'abc123', [
        'path' => '/',
        'expires' => time() + 3600,
    ]);

    $page = $this->visit('/');
}
```

### `getCookie(string $name, ?string $url = null): ?string`

Get a cookie value from the browser context.

**Parameters:**

- `$name` - Cookie name
- `$url` - Optional URL to scope the cookie (defaults to base_url)

**Returns:** `string|null` - Cookie value or null if not found

**Example:**

```php
public function testGetCookie(): void
{
    $this->visit('/login');
    // Assume login sets a cookie

    $sessionId = $this->getCookie('PHPSESSID');
    $this->assertNotNull($sessionId);
}
```

### `clearCookie(string $name, ?string $domain = null, string $path = '/'): void`

Remove a specific cookie.

**Example:**

```php
public function testClearCookie(): void
{
    $this->setCookie('temp', 'value');
    $this->clearCookie('temp');

    $value = $this->getCookie('temp');
    $this->assertNull($value);
}
```

### `clearCookies(): void`

Remove all cookies from the browser context.

**Example:**

```php
public function testClearAllCookies(): void
{
    $this->setCookie('cookie1', 'value1');
    $this->setCookie('cookie2', 'value2');

    $this->clearCookies();

    $this->assertNull($this->getCookie('cookie1'));
    $this->assertNull($this->getCookie('cookie2'));
}
```

### `loginUser(UserInterface $user, string $firewallContext = 'main', array $tokenAttributes = []): static`

Authenticate a Symfony user through the application's real firewall. The signature and no-session behavior match
Symfony's `KernelBrowser::loginUser()`: the token is always written to the untracked token storage; when sessions are
available it is also serialized under `_security_<firewallContext>` and the session cookie is synchronized with the
browser.

SecurityBundle is optional for the package. Calling this helper without it throws a `LogicException` with the command
to install it. Once installed, SecurityBundle must be enabled:

```bash
composer require symfony/security-bundle
```

```php
use App\Repository\UserRepository;

public function testAuthenticatedAccess(): void
{
    $user = static::getContainer()
        ->get(UserRepository::class)
        ->findOneBy(['email' => 'admin@example.com']);
    self::assertNotNull($user);

    $this->loginUser($user, 'main', ['source' => 'playwright-test']);
    $this->visit('/admin/users');

    self::assertResponseIsSuccessful();
    $this->assertPageContains('User Management');
}
```

The user and every object referenced by it must be serializable when the firewall uses a session, just as with
Symfony's standard test client. The method returns the test case for fluent setup.

### `authenticate(string $identifier = 'user', array $context = []): void`

Convenience helper that sets an `AUTH` cookie with user information. This is intended as a starting point - you'll
likely override this or use `beforeRequest()` for your authentication scheme.

**Parameters:**

- `$identifier` - User identifier (email, username, ID, etc.)
- `$context` - Additional context (roles, permissions, etc.)

**Example:**

```php
public function testAuthenticatedAccess(): void
{
    $this->authenticate('admin@example.com', [
        'roles' => ['ROLE_ADMIN'],
        'id' => 123,
    ]);

    $page = $this->visit('/admin/users');
    $this->assertPageContains('User Management');
}
```

**Note:** The `authenticate()` method stores data in an `AUTH` cookie as JSON. You'll need to handle this cookie in your
application's security layer or override this method for your authentication mechanism.

### `logout(string $firewallContext = 'main'): static`

Clear both authentication mechanisms: the legacy `AUTH` cookie and Symfony's real firewall token. For a stateful
firewall, the selected `_security_<firewallContext>` session entry and the browser session cookie are also removed.
The method returns the test case.

**Example:**

```php
public function testLogout(): void
{
    $this->authenticate('user@example.com');
    $this->visit('/dashboard');
    $this->assertPageContains('Dashboard');

    $this->logout('main');
    $this->visit('/dashboard');
    $this->assertPageContains('Please log in');
}
```

### Complete Authentication Example

```php
public function testAdminWorkflow(): void
{
    // Set up test data
    $this->loadFixtures([
        'users' => [
            ['email' => 'admin@example.test', 'roles' => ['ROLE_ADMIN']],
        ],
    ]);

    // Authenticate as admin
    $this->authenticate('admin@example.test', ['roles' => ['ROLE_ADMIN']]);

    // Access protected page
    $page = $this->visit('/admin/dashboard');
    $this->assertPageContains('Admin Dashboard');

    // Verify response
    $response = $this->getLastResponse();
    $this->assertSame(200, $response->getStatusCode());

    // Logout and verify access denied
    $this->logout();
    $this->visit('/admin/dashboard');
    $this->assertPageContains('Access Denied');
}
```

### Custom Authentication

If you need more control over authentication, override `beforeRequest()`. The method must stay
`public` (it is declared `public` in `PlaywrightTestCase`):

```php
public function beforeRequest(SymfonyRequest $request): void
{
    // Modify headers before the kernel handles the request
    $request->headers->set('Authorization', 'Bearer token123');

    // Or add cookies the firewall can read
    $request->cookies->set('AUTH', 'admin-token');
}
```

> **Note**
> The request has no session at this stage: the session is started later by the kernel while
> handling the request. Calling `$request->getSession()` here throws `SessionNotFoundException`.

## Request/Response Introspection

### `getLastRequest(): ?SymfonyRequest`

Get the last Symfony Request that was intercepted and handled by the kernel.

**Returns:** `SymfonyRequest|null` - The last request or null if no request yet

**Example:**

```php
public function testRequestHeaders(): void
{
    $page = $this->visit('/api/users');

    $request = $this->getLastRequest();
    $this->assertSame('GET', $request->getMethod());
    $this->assertSame('/api/users', $request->getPathInfo());
}
```

### `getLastResponse(): ?SymfonyResponse`

Get the last Symfony Response returned by the kernel.

**Returns:** `SymfonyResponse|null` - The last response or null if no response yet

**Example:**

```php
public function testResponseHeaders(): void
{
    $page = $this->visit('/api/users');

    $response = $this->getLastResponse();
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('application/json', $response->headers->get('Content-Type'));

    $data = json_decode($response->getContent(), true);
    $this->assertArrayHasKey('users', $data);
}
```

### `getBaseUrl(): string`

Get the configured base URL for the application.

**Returns:** `string` - The base URL (e.g., `http://localhost`)

**Example:**

```php
public function testBaseUrl(): void
{
    $baseUrl = $this->getBaseUrl();
    $this->assertSame('http://localhost', $baseUrl);
}
```

## Hooks & Lifecycle Methods

### `beforeRequest(SymfonyRequest $request): void`

Override this method to customize requests before they reach the kernel.

**Called:** Right before the kernel handles each intercepted request

**Use Cases:**

- Modify request headers
- Add authentication tokens
- Change locale

**Example:**

```php
public function beforeRequest(SymfonyRequest $request): void
{
    // Add custom header to all requests
    $request->headers->set('X-Test-Mode', 'true');

    // Set locale
    $request->setLocale('fr');
}
```

### `afterResponse(SymfonyResponse $response): void`

Override this method to inspect or modify responses after the kernel returns them.

**Called:** Immediately after the kernel responds to each intercepted request

**Use Cases:**

- Assert on response headers
- Collect performance metrics
- Log response data
- Verify security headers

**Example:**

```php
public function afterResponse(SymfonyResponse $response): void
{
    // Assert all responses have security headers
    $this->assertTrue($response->headers->has('X-Frame-Options'));

    // Log slow responses
    $time = $response->headers->get('X-Response-Time');
    if ($time && $time > 1000) {
        $this->fail("Response too slow: {$time}ms");
    }
}
```

### `loadFixtures(array $fixtures): void`

Override this method to centralize test data loading.

**Called:** When you explicitly call it from your tests

**Use Cases:**

- Load Doctrine fixtures
- Seed database data
- Create test files
- Set up test environment

**Example:**

```php
protected function loadFixtures(array $fixtures): void
{
    $em = static::getContainer()->get('doctrine.orm.entity_manager');

    // Load users
    foreach ($fixtures['users'] ?? [] as $userData) {
        $user = new User();
        $user->setEmail($userData['email']);
        $user->setPassword($userData['password']);
        $em->persist($user);
    }

    // Load products
    foreach ($fixtures['products'] ?? [] as $productData) {
        $product = new Product();
        $product->setName($productData['name']);
        $product->setPrice($productData['price']);
        $em->persist($product);
    }

    $em->flush();
}

public function testWithFixtures(): void
{
    $this->loadFixtures([
        'users' => [
            ['email' => 'user@example.com', 'password' => 'secret'],
        ],
        'products' => [
            ['name' => 'Product 1', 'price' => 19.99],
            ['name' => 'Product 2', 'price' => 29.99],
        ],
    ]);

    $page = $this->visit('/products');
    $this->assertPageContains('Product 1');
}
```

### Lifecycle Considerations

**Important:** If you override `setUp()` or `tearDown()`, always call the parent methods. The browser starts lazily,
its contexts are closed after each test, and its process is stopped on PHP shutdown, or in `tearDownAfterClass()` with
`PLAYWRIGHT_REUSE_BROWSER=false`.

```php
protected function setUp(): void
{
    parent::setUp(); // REQUIRED - registers the current test for request hooks

    // Your custom setup here
}

protected function tearDown(): void
{
    // Your custom cleanup here

    parent::tearDown(); // REQUIRED - closes contexts and restores exception handlers
}
```

## Complete Example

Here's a comprehensive example using many of the helpers:

```php
<?php

namespace App\Tests\E2E;

use Playwright\Symfony\Test\PlaywrightTestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\KernelInterface;

class OrderFlowTest extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new \App\Kernel('test', false);
    }

    protected function loadFixtures(array $fixtures): void
    {
        // Load test data
        $em = static::getContainer()->get('doctrine.orm.entity_manager');

        foreach ($fixtures['products'] ?? [] as $data) {
            $product = new \App\Entity\Product();
            $product->setName($data['name']);
            $product->setPrice($data['price']);
            $em->persist($product);
        }

        $em->flush();
    }

    public function beforeRequest(SymfonyRequest $request): void
    {
        // Add test header to all requests
        $request->headers->set('X-Test-Run', 'e2e');
    }

    public function afterResponse(SymfonyResponse $response): void
    {
        // Ensure no errors in responses
        $this->assertLessThan(400, $response->getStatusCode());
    }

    public function testCompleteOrderFlow(): void
    {
        // Set up test data
        $this->loadFixtures([
            'products' => [
                ['name' => 'Test Product', 'price' => 99.99],
            ],
        ]);

        // Authenticate user
        $this->authenticate('user@example.com', ['roles' => ['ROLE_USER']]);

        // Browse products
        $page = $this->visit('/products');
        $this->assertPageContains('Test Product');

        // Add to cart
        $this->click('button.add-to-cart');
        $this->waitForSelector('.cart-updated');

        // Go to checkout
        $page->click('a[href="/checkout"]');
        $page->waitForLoadState();

        // Fill checkout form
        $this->fill('#billing_name', 'John Doe');
        $this->fill('#billing_address', '123 Main St');
        $this->fill('#card_number', '4111111111111111');

        // Submit order
        $this->click('button[type="submit"]');
        $page->waitForLoadState();

        // Verify order success
        $this->assertPageContains('Order confirmed');
        $this->assertSelectorExists('.order-number');

        // Verify response
        $response = $this->getLastResponse();
        $this->assertSame(200, $response->getStatusCode());
    }
}
```

## Kernel requests and test services

Call `$this->replaceService(Inventory::class, $fake)` before the first visit.
It returns the same object. Symfony rejects replacements after initialization.

Read the request journal from the test container. Match a browser response
to a completed request by ID, status and the start of the observation.

```php
use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Test\PlaywrightTestCase;

final class ProfileTest extends PlaywrightTestCase
{
    public function testProfileRequest(): void
    {
        $page = $this->visit('/login');
        $journal = static::getContainer()->get(RequestJournal::class);
        $offset = $journal->count();

        $response = $page->goto('http://localhost/profile');
        self::assertNotNull($response);
        $id = $response->headerValue(RequestJournal::RESPONSE_HEADER);
        self::assertNotNull($id);

        $record = $journal->match($id, $response->status(), $offset);
        self::assertSame(200, $record->status);
        self::assertNull($record->exception);
    }
}
```

An unknown ID, a status mismatch or a response from before the offset fails.
Requests to the same URL can complete in any order. Inspect all main requests
in completion order with `$journal->since($offset)`. The journal keeps metadata
until cleared or the test kernel is discarded. Treat URIs, redirects and
exception messages and traces as sensitive.

After `visit()` or `followRedirect()`, use `$journal->documentId($page)`
to identify the final main response for that page. With one page, the page
argument is optional. A later iframe load or direct browser navigation
invalidates this selection. Read the ID from the relevant response instead.

With `followRedirects(false)`, Symfony returns a redirect and the client
shows an empty page to stop the browser. Until `followRedirect()` reaches
the final document, `documentId($page)` throws a `LogicException`. Inspect
the redirect with `$this->getLastResponse()` and use its
`RequestJournal::RESPONSE_HEADER` value to match the redirect in the journal.

In the `test` environment, the bundle adds an `X-Playwright-Symfony-Request`
header to every main response recorded by the journal, including responses
in ordinary Symfony `WebTestCase` tests. Subrequests and responses returned
before the journal starts have no journal ID. A separate HTTP server cannot
populate the journal in PHPUnit's kernel.

With TwigBundle installed, call `$this->overrideTemplate('profile.html.twig', '<main>Test profile</main>')`
before rendering. The in-memory loader belongs to the current test kernel.
Subsequent tests use their own kernel and the original templates.

## Twig render assertions

With TwigBundle enabled, the `test` kernel records template names and counts,
including layouts and includes. By default assertions use the main response
returned by the primary client's `visit()` or `followRedirect()`. Scripts,
fetch requests and other clients leave this selection unchanged. For another
client's page, pass `requestId: $journal->documentId($otherPage)`. Use an explicit request ID
when direct navigation or an iframe has invalidated the page selection.

Enable variable capture before the request. The test retains the captured
values until the journal is cleared or the test kernel is discarded.

```php
use Playwright\Symfony\Test\PlaywrightTestCase;

final class GreetingTest extends PlaywrightTestCase
{
    public function testGreeting(): void
    {
        $this->captureTemplateVariables();

        $this->visit('/twig');

        $this->assertTemplateRendered('assetmapper/demo.html.twig', count: 1);
        $this->assertTemplateRendered('profile/login.html.twig', count: 0);
        $this->assertTemplateVariable('assetmapper/demo.html.twig', 'title', 'Twig Template Demo');
    }
}
```

An unknown request ID fails even for a count of zero. For a template rendered
more than once, specify a zero-based `occurrence` in `assertTemplateVariable()`.
For example, `occurrence: 1` selects the second entry in that request.

Variables are compared strictly. A missing variable differs from a variable
set to `null`. Scalar values are captured at entry. Objects retain their
identity, so later mutations remain visible. The collector skips framework
keys `app`, `this`, `computed`, `outerScope` and `outerBlocks`. A template entry
can be recorded even if the render later throws. Use a browser assertion to
check what the user sees. A separate HTTP server cannot supply this test
kernel's render history.

## Next Steps

- Explore [Configuration Options](configuration.md)
- Understand the [Architecture](architecture.md)
- Enable [Request Logging](logging.md) for debugging
