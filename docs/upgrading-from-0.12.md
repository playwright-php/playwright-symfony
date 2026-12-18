# Upgrading from 0.12 to 0.13

## Check how you set cookies

If you pass a BrowserKit cookie jar to `Playwright\Symfony\BrowserKit\PlaywrightClient`,
the client copies its cookies into the browser once. Subsequent writes to the
original jar no longer reach the browser. Use `$client->getCookieJar()` to
read or change [the live cookies](cookies.md#browserkit-cookie-jar).
Calling `restart()` clears the browser's cookies too.

## Choose the test browser

By default, `PlaywrightTestCase` still reads browser settings from the
environment. To use a named browser's configuration in your tests, select it
with [`test_browser`](configuration.md#test_browser). Environment variables
can override the selected launch settings.

| Setting | What it selects |
| --- | --- |
| `default_browser` | The [browser context service](advanced.md#using-multiple-browsers) exposed as `playwright.browser` |
| `test_browser` | The configuration used to create isolated clients in `PlaywrightTestCase` |

Tests now reuse a browser across classes with the same configuration. Each
client still opens its own context. Set `PLAYWRIGHT_REUSE_BROWSER=false` to
start a new browser for each class.

## Review assertions and response headers

Symfony DOM assertions now retry for up to five seconds by default.
Override `getDomAssertionTimeout()` to set their timeout in milliseconds.

You can also use Playwright assertions on a page or locator. Here the
profile page displays a status message after the save request completes.

```php
use Playwright\Symfony\Test\PlaywrightTestCase;

final class ProfileTest extends PlaywrightTestCase
{
    public function testSavingTheProfile(): void
    {
        $page = $this->visit('/profile');
        $page->getByRole('button', ['name' => 'Save'])->click();
        $this->expect($page->getByRole('status'))->toHaveText('Saved');
    }
}
```

In the `test` environment the [request journal](helpers.md#kernel-requests-and-test-services)
adds a unique `X-Playwright-Symfony-Request` header to each recorded main
response, including in `WebTestCase`. Exclude this header from snapshots.
Only [requests handled by the test kernel](request-lifecycle.md) reach the
journal.

## Check intercepted uploads

For small files sent with same-origin `fetch()` or asynchronous
`XMLHttpRequest`, call `$client->enableUploadBuffering()` before visiting
the page. Native form submissions are outside its scope. See the
[upload recipe](recipes.md#buffer-javascript-uploads-in-process) to verify
the bytes received by the application.
