# Cookies in browser tests

Each test client has its own browser context. A cookie added before
navigation is available on the first matching request. The browser chooses
which cookies to send. For an intercepted request, the bundle passes those
cookies to the Symfony kernel.

## Set a cookie before navigation

This example uses the configured base URL. It can run without an application
route because the client opens its browser context before navigation.

```php
use Playwright\Symfony\Test\PlaywrightTestCase;

final class LocaleCookieTest extends PlaywrightTestCase
{
    public function testLanguagePreference(): void
    {
        $this->setCookie('language', 'fr');
        self::assertSame('fr', $this->getCookie('language'));

        $this->clearCookie('language');
        self::assertNull($this->getCookie('language'));
    }
}
```

To test an application that reads this preference, call `$this->visit('/')`
after setting the cookie and check the translated content with a locator.

## BrowserKit Cookie Jar

When upgrading from 0.12, look for tests that pass a cookie jar to
`Playwright\Symfony\BrowserKit\PlaywrightClient`. The client copies those
cookies once. Later changes to that original jar have no effect on the
browser. Use `$client->getCookieJar()` to read or change the live cookies.

The kernel client in a `PlaywrightTestCase` also provides a live jar.
This example assumes the base URL is `http://localhost`.

```php
use Playwright\Symfony\Test\PlaywrightTestCase;
use Symfony\Component\BrowserKit\Cookie;

final class NoticeCookieTest extends PlaywrightTestCase
{
    public function testReadingTheBrowserCookie(): void
    {
        $client = static::getPlaywrightClient();
        $jar = $client->getCookieJar();
        $jar->set(new Cookie('notice', '1', domain: 'localhost'));

        self::assertSame('1', $this->getCookie('notice'));

        $this->clearCookie('notice');
        self::assertNull($jar->get('notice', '/', 'localhost'));
    }
}
```

The jar reflects changes from browser responses and JavaScript too.
`$cookie->getValue()` returns the decoded value. Use `getRawValue()` for
the encoded form. Calling `restart()` clears browser cookies.

If you omit the domain when setting a cookie through the jar, the client
uses the current page's host. Before the first visit it uses the host of the
kernel client's base URL or the standalone client's BrowserKit host.
Pass a domain to `$jar->expire('notice', '/', 'localhost')` to remove only
the cookie on that host. Without a domain, `$jar->expire('notice')`
removes root-path cookies with that name across domains.

## Choose the scope

| Goal | Method on `PlaywrightTestCase` |
| --- | --- |
| Set a cookie for the base host and root path | `$this->setCookie('language', 'fr')` |
| Limit a cookie to one path | `$this->setCookie('section', 'news', ['path' => '/news'])` |
| Read cookies as seen by a specific URL | `$this->getCookie('section', 'http://localhost/news')` |
| Clear the matching name, domain and path | `$this->clearCookie('section', 'localhost', '/news')` |
| Clear the current client's cookies | `$this->clearCookies()` |

`setCookie()` supplies the base URL's host and a default path of `/`.
Override `domain` and `path` as needed. Other options include `expires`
(a Unix timestamp), `secure`, `httpOnly` and `sameSite`. For lower-level
control, obtain the context from `static::getPlaywrightClient()->context()`
and use [Playwright's cookie options](https://playwright.dev/docs/api/class-browsercontext#browser-context-add-cookies).

## If a cookie is missing

- Check the URL passed to `getCookie()`. It defaults to the base URL.
  A cookie scoped to `/news` will not match a request to `/`.
- Check the host. A cookie set for `localhost` does not apply to `127.0.0.1`.
- Check the expiration, secure flag and same-site policy. JavaScript cannot
  read an HTTP-only cookie, even when the browser sends it.
- Read from the same client that received the cookie. Two test clients use
  isolated contexts even when they share the browser process.

See the [test helpers](helpers.md) for client creation and navigation.
