# Configuration Reference

Configure the bundle in `config/packages/playwright.yaml`. When the bundle is
registered only in `test`, wrap its configuration in `when@test` so Symfony
can load the same file in other environments.

To see the options supported by your installed version, run
`php bin/console config:dump-reference playwright --env=test`.

## Example configuration

```yaml
# config/packages/playwright.yaml
when@test:
    playwright:
        enabled: true
        debug: '%kernel.debug%'
        test_browser: default
        base_url: 'http://localhost'
        intercepted_hosts:
            - 'localhost'
            - '127.0.0.1'
            - 'testapp.local'

        browsers:
            default:
                type: 'chromium'
                headless: true
                timeout_ms: 30000
                slowmo_ms: 0
```

## Options

### `enabled`

**Type**: `bool` | **Default**: `true`

When set to `false`, the bundle registers no service and no parameter. Use this to keep the bundle
in `config/bundles.php` while deactivating it for a specific environment.

### `intercepted_hosts`

**Type**: `string[]` | **Default**: `['localhost', '127.0.0.1', 'testapp.local']`

List of hostnames that the browser should intercept and route into the Symfony Kernel. Any request to a host *not* in
this list will be handled as a standard external request by the browser.

A hostname such as `localhost` matches every port. Use an entry such as `localhost:82` to intercept only that port.

### `base_url`

**Type**: `string` | **Default**: `%env(default::PLAYWRIGHT_BASE_URL)%`

The base URL used when calling `$this->visit()`. By default the value comes from the
`PLAYWRIGHT_BASE_URL` environment variable when it is defined. When neither the option nor the
environment variable is set, `PlaywrightTestCase` falls back to `http://localhost`.

### `node_path`

**Type**: `string|null` | **Default**: `null`

Path to the Node.js executable running the Playwright server. When `null`, the executable is
auto-detected. Can be overridden per browser.

### `test_browser`

See [Remote browser](remote-browser.md) for a container example using `ws_endpoint`.

**Type**: `string|null` | **Default**: `null`

Name of a `browsers` entry that `PlaywrightTestCase` launches, with the environment variables below on top; when `null`, the test case reads the environment variables only. With it, a failed test keeps a screenshot in that entry's `screenshot_dir` and, when `tracing.enabled`, its trace in `tracing.dir` (or the screenshot directory); a passing test keeps neither, and `videos_dir` records every test.

### `browsers`

**Type**: `array`

Defines named browser configurations.

| Key              | Description                                                     | Default    |
|------------------|-----------------------------------------------------------------|------------|
| `type`           | `chromium`, `firefox`, or `webkit`                              | `chromium` |
| `headless`       | Run browser without UI                                          | `true`     |
| `timeout_ms`     | Timeout in milliseconds for Playwright operations               | `30000`    |
| `slowmo_ms`      | Slow down operations by X ms                                    | `0`        |
| `args`           | Array of browser launch arguments                               | `[]`       |
| `env`            | Environment variables for the Playwright Node.js server process | `[]`       |
| `node_path`      | Override the global `node_path` for this browser                | `null`     |
| `min_node_version` | Minimum Node.js version required to launch the server         | `20.0.0`   |
| `channel`        | Browser distribution channel, e.g. `chrome-beta` or `msedge`    | `null`     |
| `ws_endpoint`    | WebSocket endpoint for a remote browser, e.g. `ws://host:3000` | `null`     |
| `screenshot_dir` | Default directory where page screenshots are saved              | `null`     |
| `downloads_dir`  | Directory where downloads are stored                            | `null`     |
| `videos_dir`     | Directory where context videos are recorded                     | `null`     |
| `tracing`        | Trace recording, see below                                      | disabled   |
| `proxy`          | Proxy applied to the browser, see below                         | `null`     |

`tracing` keys: `enabled` (`false`), `dir` (`null`), `screenshots` (`false`),
`snapshots` (`false`). `proxy` keys: `server` (required), `username`, `password`,
`bypass`.

These options require `playwright-php/playwright:^1.6`.

### Browser context options in tests

Override `browserContextOptions()` on a `PlaywrightTestCase` to configure each isolated context that the class creates. Playwright applies these options before opening the page, including when using a remote browser.

```php
protected static function browserContextOptions(): array
{
    return [
        'locale' => 'nb-NO',
        'timezoneId' => 'Europe/Oslo',
        'viewport' => ['width' => 810, 'height' => 605],
    ];
}
```

### `assets`

**Type**: `array`

Configures how static assets are served during in-process tests.

```yaml
# config/packages/playwright.yaml
when@test:
    playwright:
        assets:
            public_roots:
                - '%kernel.project_dir%/public'
            prefixes:
                - '/assets'
                - '/build'
            disable_cache: true
```

| Key             | Description                                     |
|-----------------|-------------------------------------------------|
| `public_roots`  | Directories to search for static files.         |
| `prefixes`      | URL paths that should be treated as assets.     |
| `disable_cache` | If true, adds headers to prevent asset caching. |

## Environment Variables

Configuration can be overridden at runtime using environment variables:

- `PLAYWRIGHT_BROWSER`: `chromium`, `firefox`, or `webkit`.
- `PLAYWRIGHT_HEADLESS`: `true` or `false`.
- `PLAYWRIGHT_REUSE_BROWSER`: `false`, `0`, `off` or `no` stops the browser after each test class. Any other value keeps the default: one browser serves the whole PHP process and stops on PHP shutdown. Contexts are closed after every test either way.
- `PLAYWRIGHT_CHANNEL`: Chromium channel, such as `chrome` or `msedge`, for `PlaywrightTestCase` and `BrowserRegistry::fromEnvironment()`. Falls back to `PW_CHANNEL` when unset. The selected browser must be installed separately.
- `PLAYWRIGHT_WS_ENDPOINT`: WebSocket endpoint for remote browsers in `PlaywrightTestCase` and `BrowserRegistry::fromEnvironment()`. The registry prefers this variable and falls back to `PW_WS_ENDPOINT` when unset or empty; the Playwright library's `PlaywrightConfigBuilder::fromEnv()` gives `PW_WS_ENDPOINT` precedence.
- `PLAYWRIGHT_BASE_URL`: Override the default base URL.
