# Changelog

All notable changes to this project are documented in this file.

The project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Before 1.0, breaking changes are released in minor versions.

## [Unreleased]

### Added

- `PlaywrightKernelClient::enableUploadBuffering()` preserves file contents in intercepted same-origin `fetch()` and asynchronous `XMLHttpRequest` uploads (#97).
- In the `test` environment, `RequestJournal` adds an `X-Playwright-Symfony-Request` header to each recorded main response, including in `WebTestCase`. `PlaywrightTestCase` now supports `replaceService()`.
- Retrieve browser contexts directly from the container with `playwright.browser` or `playwright.browser.<name>`.
- Add auto-waiting `$this->expect()` assertions to `PlaywrightTestCase`, with PHPUnit assertion counting and tracing.
- Reuse the same browser for every test class of a PHP process in `PlaywrightTestCase`, and reset the contexts after each test. The browser stops on PHP shutdown. Disable with `PLAYWRIGHT_REUSE_BROWSER=false` to get one browser per test class (#68).
- Relaunch a browser that crashed: `BrowserRegistry::createSession()` starts a new browser once when the current one fails to open a context while no session is open (#68).
- `visit()` accepts an absolute URL, so a test can start on any of the `intercepted_hosts`. A URL on another host throws an `InvalidArgumentException` (#72).
- Configure remote browser connections with the per-browser `ws_endpoint` option or the `PLAYWRIGHT_WS_ENDPOINT` / `PW_WS_ENDPOINT` environment variables (#69).
- Add the `test_browser` option: the name of a `browsers` entry that `PlaywrightTestCase` launches, with the `PLAYWRIGHT_*` environment variables on top. Without it, the test case reads the environment variables only, as before. `BrowserRegistry::fromConfig()` and an optional `PlaywrightConfig` constructor argument carry the configuration (#77).

### Changed

- Require Playwright PHP 1.6 or newer.
- `assertSelectorVisible()` and `assertSelectorHidden()` now retry until the locator reaches the expected state.
- Symfony selector, text, count, title, input, checkbox and form assertions now retry against the browser document for up to 5 seconds, configurable through `getDomAssertionTimeout()`.
- `getCookieJar()` now returns a jar backed by the browser context, so it reads the cookies the browser actually holds and writing to it reaches the browser. The internal `CookieJarSync`, which copied cookies into a separate jar at a few fixed points, is gone (#52).
- **BC break:** a `CookieJar` passed to `PlaywrightClient` now seeds the browser context. `getCookieJar()` returns the live jar, and further changes to the supplied jar do not affect the client (#52).
- **BC break:** `request()` on the kernel client throws a `LogicException` for a method other than GET, files, a body or custom server parameters. It used to ignore them and send a plain GET (#94).

### Fixed

- Serve a matching asset with the default Symfony AssetMapper even if another asset has a missing import, regardless of iteration order (#78, #98).
- `restart()` clears the cookies of the browser context (#52).
- Cookies read from the jar return their decoded value from `getValue()`, as BrowserKit does; `getRawValue()` keeps the encoded form (#52).
- Multipart parsing keeps the trailing newlines of file and field values (#71).
- `PlaywrightTestCase` can apply the `playwright.browsers` configuration, through `test_browser`; a class whose kernel names another test browser gets its own browser instead of reusing the running one (#77).
- With `test_browser`, `PlaywrightTestCase` keeps a screenshot in `screenshot_dir` and the trace in `tracing.dir` of a failed test, and records videos in `videos_dir`; a passing test keeps no screenshot and drops its trace (#80).
- `request()` on the kernel client keeps the host and the parameters it is given, instead of navigating to the path on `base_url` (#94).

## [0.12.0] - 2026-11-06

### Changed

- Require Playwright PHP 1.5.1 or newer.
- **BC break:** register the kernel route when the client is created, so test routes run first, including before the first visit. Test routes must call `$route->fallback()` to reach the kernel; `$route->continue()` sends the request to the network (#59).
- External requests now use `fallback()` so context routes can handle them. Their debug log message is now `Falling back for external request` (#59).

### Fixed

- Honor Chromium channels in `BrowserRegistry` launch options and the `PLAYWRIGHT_CHANNEL` or `PW_CHANNEL` environment settings (#63).
- Preserve ports in `HTTP_HOST` and match `intercepted_hosts` entries containing a port (#60).
- Allow test routes registered before the first visit to override the kernel response (#59).

## [0.11.0] - 2026-09-20

### Changed

- Require Playwright PHP 1.5 or newer so intercepted binary assets are fulfilled correctly.

### Fixed

- Preserve query strings when converting browser requests into Symfony requests (#56).

## v0.10.0 

### Added

- `catchExceptions()` on the kernel client, so a test can let an application exception propagate instead of being converted to a response (#47).
- `enableProfiler()` on the kernel client, applying to the next request only, as `HttpKernelBrowser` does (#38).
- `getContainer()` on the kernel client, returning the test container when the kernel exposes one (#36).
- `BrowserRegistry::createSession()` and `closeSession()`, so several isolated contexts can share one browser process (#48, #49).
- Kernel redirects are handled natively: document navigations are routed through the browser, and `fetch()` redirects are replayed client-side so `redirected` and `url` stay correct (#33).
- `followRedirects(false)` now stops the browser on a redirect response instead of following it, leaving the status and `Location` on `getLastSymfonyResponse()`. `followRedirect()` follows a stopped redirect one hop at a time.
- Add `PlaywrightTestCase::loginUser()` with the same signature and firewall token semantics as Symfony's `KernelBrowser::loginUser()`.
- Make Symfony's `WebTestCase` response, route, session, and DomCrawler assertions available to Playwright tests.

### Changed

- **BC break:** `PlaywrightTestCase` now creates its primary client lazily through `getPlaywrightClient()`, while `createPlaywrightClient()` always returns a fresh client. The `$client`, `$browser`, `$baseUrl`, and magic `$page` instance properties have been removed.
- `BrowserRegistry` and `PlaywrightKernelClient` are now public API. `BrowserSessionInterface` is the public session abstraction; its concrete implementation remains internal.
- **BC break:** `PlaywrightTestCase` now extends `WebTestCase` instead of `KernelTestCase`. Subclasses that define members inherited from `WebTestCase`, such as `createClient()`, must use compatible signatures.
- **BC break:** `PlaywrightTestCase::logout()` now accepts an optional firewall context and returns `static` instead of `void`. Overrides must change their signature to `logout(string $firewallContext = 'main'): static`.
- **BC break:** `assertSelectorExists()`, `assertSelectorNotExists()`, `assertSelectorTextContains()`, and `assertResponseIsSuccessful()` now use the public static Symfony `WebTestCase` signatures. Overrides of the previous protected instance methods must be updated. Calls from tests remain compatible.
- **BC break:** exceptions thrown while handling an intercepted request are caught and converted to a response by default. Call `catchExceptions(false)` for the previous behaviour (#47).
- **BC break:** the `PLAYWRIGHT_E2E` environment flag is gone. Select Playwright tests with PHPUnit groups or suites instead (#29).
- **BC break:** following popups is opt-in through `setFollowPopups(true)`, and no longer waits for a popup on every click (#13).
- PHP 8.2 and Symfony 6.4 are supported (#39).
- One browser process is reused across contexts instead of being relaunched for each one (#31).
- `$kernel->terminate()` is called after each intercepted request, which is what writes a profile to storage (#37).
- Browser type, headless mode and launch options configured for the bundle are passed through to the browser (#15).
- `logout()` now clears the legacy `AUTH` cookie, Symfony token storage, the selected firewall token in the session, and the browser session cookie.

### Fixed

- `enableProfiler()` took effect for the first intercepted request of a test only, and a profiled request lost its token to the requests that followed it (#53).
- The Node process was left running when `stop()` could not close the context (#41).
- TypeScript assets were served with the wrong MIME type (#46).
- Repeated `name[]` fields in a multipart body were overwritten instead of appended (#25).
- `REMOTE_ADDR` was missing from synthetic requests (#24).
- Binary request bodies were corrupted in transit (#27).
- `postData()` returning null now falls back to `postDataBuffer()` (#4).
- Numeric cookie `expires` values from Playwright were rejected by BrowserKit (#10, #17).
- Multiple `Set-Cookie` headers were merged into one (#11).
- A `+html` structured MIME suffix is treated as text (#6).
- Checking a radio group selected the first input rather than the one matching the value (#12).
- `base_url` no longer requires `PLAYWRIGHT_BASE_URL` to be set (#9).
- Container compilation failed when the bundle was disabled (#8).
