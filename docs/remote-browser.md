# Run Chromium in a separate container

Keep PHP, Node.js and the Playwright PHP bridge in the test environment.
Run the browser in the Playwright container. This lets a PHP application on
Alpine Linux run browser tests without installing Chromium on Alpine.

## Run PHPUnit on the host

From the project directory, install the bridge dependencies and read the
installed JavaScript version. Use the same version for the image and server.

```sh
vendor/bin/playwright-install
version=$(cd vendor/playwright-php/playwright/bin && node -p "require('playwright/package.json').version")
docker run --rm --init --ipc=host --user pwuser \
    -p 127.0.0.1:3000:3000 "mcr.microsoft.com/playwright:v${version}-noble" \
    npx -y "playwright@${version}" run-server --host 0.0.0.0 --port 3000
```

Once the server is listening, run the tests in a second terminal.

```sh
PLAYWRIGHT_WS_ENDPOINT=ws://127.0.0.1:3000/ vendor/bin/phpunit
```

Stop the server with Ctrl+C. If you already have a Playwright server,
use its WebSocket URL for `PLAYWRIGHT_WS_ENDPOINT` or `ws_endpoint`.
Both settings require the Playwright protocol. For Chrome DevTools Protocol
(CDP) endpoints, use `chromium()->connectOverCDP()` in Playwright PHP.

## Run PHPUnit in a container

On a shared Compose network, use the browser service name instead of the
loopback address. For a service named `browser`, set
`PLAYWRIGHT_WS_ENDPOINT=ws://browser:3000/` in the PHP service. Keep the
browser port private to the network. The browser service runs the same
image and server command as above.

Alternatively, select a [configured test browser](configuration.md#test_browser).

```yaml
# config/packages/playwright.yaml
when@test:
    playwright:
        test_browser: remote
        browsers:
            remote:
                type: chromium
                ws_endpoint: 'ws://browser:3000/'
```

`PLAYWRIGHT_WS_ENDPOINT` overrides the configured endpoint. The registry
falls back to `PW_WS_ENDPOINT` when the first variable is empty or unset.
Configure launch arguments on the server, which starts Chromium.

## Which host answers a visit?

The bridge still routes requests for `intercepted_hosts` to the test kernel.
An intercepted visit to `http://localhost/hello` needs no HTTP server in
the browser container. For other hosts the browser makes a network request
from its own container. Use a hostname the container can reach for an
external application or asset server.
