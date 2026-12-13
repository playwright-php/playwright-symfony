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
