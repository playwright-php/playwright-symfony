# Which requests reach Symfony?

A browser visit and a page's `fetch()` can run inside your test kernel.
`$page->request()` returns the API client. A call such as
`$page->request()->get($url)` sends HTTP over the network, even for an
intercepted host.
Only main requests handled by the test kernel appear in the
[request journal](helpers.md#kernel-requests-and-test-services).

Both examples use the `test` environment and a `GET /hello` route that
returns the plain text `hello from app` without loading other resources.

## State across visits

`PlaywrightTestCase` keeps one kernel and container throughout a test.
A second client has its own browser context and cookies but shares the kernel.
Symfony's `KernelBrowser` normally reboots the kernel between requests.
After handling a request, Symfony calls the configured reset method on
initialized services tagged `kernel.reset` the next time the kernel boots
outside a request. This normally happens as the next main request starts,
before `kernel.request`. The service instance stays the same. Its reset
method determines which state is cleared. Other shared services can retain state.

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

## Serve a generated image after a redirect

Suppose a Symfony controller generates a thumbnail and redirects the image
request to `/media/cache/thumb/photo.png`. Chromium follows that redirect
over HTTP, even on an intercepted host. The journal records only the
controller's 302. Check the image's `naturalWidth` in the page to verify
that the thumbnail loaded.

If Symfony CLI or another web server already serves the generated file,
use its URL as `PLAYWRIGHT_BASE_URL` and include its host in
`intercepted_hosts`. The browser must be able to load the redirect target
at that URL. A relative redirect keeps the scheme, host and port of the
original request. You do not need an additional server.

If you have no running server and want to exercise the redirect locally,
have the generator write to
`var/test-public/media/cache/thumb/photo.png`. Serve only test files.
Keep PHP scripts and private files out of this directory.

```sh
mkdir -p var/test-public
php -S 127.0.0.1:18183 -t var/test-public
```

Include `127.0.0.1` in `intercepted_hosts`. In another terminal, run the
test with the same host and port so a relative redirect reaches the server.

```sh
PLAYWRIGHT_BASE_URL=http://127.0.0.1:18183 vendor/bin/phpunit
```

For direct image requests, add the test directory to [`assets.public_roots`](configuration.md#assets)
and `/media/cache/thumb/` to `assets.prefixes`. The bundle can then serve an
existing thumbnail in-process. The redirected request still needs HTTP.
Stop the server with Ctrl+C after the test.
