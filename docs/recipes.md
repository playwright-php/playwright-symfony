# Recipes & How-To Guides

Common patterns and solutions for specific testing needs.

## Configure Playwright per Environment

Set a default delay of zero and choose the browser that `PlaywrightTestCase` launches.

```yaml
# config/packages/playwright.yaml
when@test:
    parameters:
        env(PLAYWRIGHT_SLOWMO): '0'

    playwright:
        test_browser: default
        browsers:
            default:
                slowmo_ms: '%env(int:PLAYWRIGHT_SLOWMO)%'
```

To watch a local run with a 250 ms delay between actions, run the following command.

```sh
PLAYWRIGHT_HEADLESS=false PLAYWRIGHT_SLOWMO=250 vendor/bin/phpunit
```

## Caching Responses

If your tests crawl external websites, you can speed them up by caching responses or serving local fixtures.

```php
public function testWithMockedExternalApi(): void
{
    $this->getPage()->route('**/*', function ($route) {
        $url = $route->request()->url();
        
        if (str_contains($url, 'external-api.com/data')) {
            $route->fulfill([
                'status' => 200,
                'contentType' => 'application/json',
                'body' => json_encode(['mock' => 'data']),
            ]);
            return;
        }
        
        $route->fallback();
    });

    $this->visit('/dashboard'); // Dashboard calls the external API
}
```

## Persistent Storage (Authentication)

Instead of calling `$this->authenticate()` in every test, you can reuse a Playwright storage state (cookies +
localStorage).

```php
public function testWithStorageState(): void
{
    // Generate state once
    $context = static::getPlaywrightClient()->context();
    // ... perform login ...
    $context->saveStorageState('var/storage/admin.json');

    // Reuse in other tests/classes
    // Note: This requires custom BrowserContext initialization in your test
}
```

## Testing a narrow viewport

Select WebKit for `PlaywrightTestCase` and set the page size before visiting the application.

```yaml
# config/packages/playwright.yaml
when@test:
    playwright:
        test_browser: webkit
        browsers:
            webkit:
                type: webkit
```

```php
use Playwright\Symfony\Test\PlaywrightTestCase;

final class MobileLayoutTest extends PlaywrightTestCase
{
    public function testMobileLayout(): void
    {
        $this->getPage()->setViewportSize(390, 844);
        $this->visit('/');

        $this->assertSelectorVisible('.mobile-menu');
    }
}
```

## Check uploaded file contents

Under kernel interception, a file selected with `setInputFiles()` can reach Symfony
with its original name, `UPLOAD_ERR_OK` and
[**zero bytes**](https://github.com/playwright-php/playwright-symfony/issues/70).
Check the bytes the server received, even when the browser shows the right filename.

These are the bytes received by default for a 13-byte text file ending in a newline with Playwright JS 1.66.0.
The XHR and `fetch()` columns use `FormData` from the form.

| Request path | Native multipart submit | XMLHttpRequest | `fetch()` |
|---|---:|---:|---:|
| HTTP server, all three browsers | 13 | 13 | 13 |
| Intercepted Chromium | 0 | 0 | 13 |
| Intercepted Firefox | 13 | 13 | 13 |
| Intercepted WebKit | 0 | 0 | 0 |

An intentionally empty file also arrived as a named, zero-byte upload. The intercepted body alone cannot
distinguish it from missing bytes. Leaving the input unselected produced no uploaded file.
The Chromium `fetch()` result depends on how the client handles requests and can change.

### Buffer JavaScript uploads in process

Call `enableUploadBuffering()` before visiting the page that sends the file.
It applies to subsequent documents on that client's page at the configured base
origin. The browser encodes the multipart body before Playwright intercepts it.

This example assumes the page sends `FormData` with `fetch()` or asynchronous
`XMLHttpRequest` and displays the server's SHA-256 digest in `#sha256`.

```php
use Playwright\Symfony\Test\PlaywrightTestCase;

final class DocumentTest extends PlaywrightTestCase
{
    public function testDocumentUpload(): void
    {
        $client = static::getPlaywrightClient();
        $client->enableUploadBuffering();
        $page = $client->visit('/upload');

        $file = __DIR__.'/Fixtures/report.pdf';
        $page->locator('input[type="file"]')->setInputFiles($file);
        $page->getByRole('button', ['name' => 'Upload'])->click();

        $digest = $page->waitForSelector('#sha256');
        self::assertSame(hash_file('sha256', $file), $digest->textContent());
    }
}
```

Let the browser set the multipart `Content-Type` and boundary. Buffering only
applies to same-origin requests. A buffered `fetch()` can replay a file after
a same-origin 307 or 308. It rejects a redirect that would resend the file
to another origin.

The browser reads the whole body into memory before sending it. Use small
fixtures. For large files, upload progress, timing or native HTML form
submissions, use the HTTP check below. For native forms in process,
[Firefox](getting-started.md) preserved the 13 bytes in the table above.

### Compare the server's SHA-256 digest

Run your test application on `http://127.0.0.1:18870`. This example assumes `/upload` serves a multipart
form with a file input named `file` and a submit button. After submission, the test endpoint renders
`hash_file('sha256', $file->getPathname())` in `<output id="sha256">`, where `$file` is the received
`UploadedFile`. Put a non-empty file at `Fixtures/upload.txt` next to the test.

Use the base Playwright PHP test case here so the browser sends the request to the HTTP server.

```php
use Playwright\Testing\PlaywrightTestCase;

final class UploadTest extends PlaywrightTestCase
{
    public function testServerReceivesTheFile(): void
    {
        $path = __DIR__.'/Fixtures/upload.txt';
        self::assertGreaterThan(0, filesize($path));
        $expected = hash_file('sha256', $path);

        $this->page->goto('http://127.0.0.1:18870/upload');
        $this->page->locator('input[name="file"]')->setInputFiles($path);
        $this->page->locator('button[type="submit"]')->click();

        $digest = $this->page->waitForSelector('#sha256');
        self::assertSame($expected, $digest->textContent());
    }
}
```
