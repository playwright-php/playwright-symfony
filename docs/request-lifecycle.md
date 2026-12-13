# Which requests reach Symfony?

A browser visit and a page's `fetch()` can run inside your test kernel.
`$page->request()` sends HTTP over the network, even for an intercepted host.
Only main requests handled by the test kernel appear in the
[request journal](helpers.md#kernel-requests-and-test-services).

Both examples use the `test` environment and a `GET /hello` route that
returns the plain text `hello from app` without loading other resources.

## State across visits

`PlaywrightTestCase` keeps one kernel and container throughout a test.
A second client has its own browser context and cookies but shares the kernel.
Symfony's `KernelBrowser` normally reboots the kernel between requests.
Here, Symfony resets initialized services tagged `kernel.reset` before
the next main request. Other shared services can retain state.

To see the difference, register two bags in `config/services_test.yaml`.

```yaml
services:
    test.shared:
        class: Symfony\Component\HttpFoundation\ParameterBag
        public: true
    test.resettable:
        class: Symfony\Component\HttpFoundation\ParameterBag
        public: true
        tags:
            - { name: kernel.reset, method: replace }
```

```php
<?php

use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

final class KernelStateTest extends PlaywrightTestCase
{
    public function testTwoVisits(): void
    {
        $shared = $this->replaceService('test.shared', new ParameterBag());
        $resettable = $this->replaceService('test.resettable', new ParameterBag());
        $this->visit('/hello');
        $container = static::getContainer();
        $shared->set('name', 'Ada');
        $resettable->set('name', 'Ada');

        $this->visit('/hello');

        self::assertSame($shared, static::getContainer()->get('test.shared'));
        self::assertSame('Ada', $shared->get('name'));
        self::assertSame($resettable, $container->get('test.resettable'));
        self::assertNull($resettable->get('name'));
        self::assertSame(2, $container->get(RequestJournal::class)->count());
    }

    public function testFreshKernel(): void
    {
        $this->visit('/hello');
        $container = static::getContainer();
        self::assertNull($container->get('test.shared')->get('name'));
        self::assertNull($container->get('test.resettable')->get('name'));
        self::assertSame(1, $container->get(RequestJournal::class)->count());
    }
}
```

Replace services before their consumers initialize. A replacement keeps the
reset behavior configured for its service ID. Use a separate test when you
need a fresh container and journal. Browser process reuse is independent.

## Browser fetch or API client?

The page and its browser context share one API client and cookie jar.
API requests bypass browser routes. A relative API URL requires a Playwright
context base URL. The bundle's `base_url` resolves visits separately. An
absolute URL fixes URL resolution but still needs a listening server.

For a local comparison, include `127.0.0.1` in `intercepted_hosts` and start
a second responder in a separate terminal. Stop it with Ctrl+C after the test.

```sh
root=$(mktemp -d)
printf 'from network' > "$root/hello"
php -S 127.0.0.1:18182 -t "$root"
```

```php
<?php

use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Test\PlaywrightTestCase;

final class RequestRoutingTest extends PlaywrightTestCase
{
    public function testSameUrlViaTwoTransports(): void
    {
        $url = 'http://127.0.0.1:18182/hello';
        $page = $this->visit($url);
        self::assertSame('hello from app', $page->locator('body')->innerText());
        $journal = static::getContainer()->get(RequestJournal::class);
        self::assertSame(1, $journal->count());

        $body = $page->evaluate("async () => (await fetch('/hello')).text()");
        self::assertSame('hello from app', $body);
        self::assertSame(2, $journal->count());

        $api = $page->request();
        self::assertSame($page->context()->request(), $api);
        self::assertSame('from network', $api->get($url)->text());
        self::assertSame(2, $journal->count());
    }
}
```

Use a same-origin `fetch()` in the page to exercise a kernel endpoint while
keeping the current document open. Use `visit()` to navigate. Neither needs
the second responder. Assets served directly by the bundle also bypass the
kernel and leave no journal entry.
