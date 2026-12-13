<?php

declare(strict_types=1);

/*
 * This file is part of the community-maintained Playwright PHP project.
 * It is not affiliated with or endorsed by Microsoft.
 *
 * (c) 2025-Present - Playwright PHP - https://github.com/playwright-php
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Playwright\Symfony\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Configuration for the PlaywrightSymfonyBundle.
 *
 * @author Simon André <smn.andre@gmail.com>
 */
final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('playwright');

        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('enabled')
                    ->defaultTrue()
                    ->info('Enable Playwright Symfony integration')
                ->end()
                ->arrayNode('intercepted_hosts')
                    ->info('List of hosts to intercept for in-process handling')
                    ->defaultValue(['localhost', '127.0.0.1', 'testapp.local'])
                    ->scalarPrototype()->end()
                ->end()
                ->booleanNode('debug')
                    ->defaultValue('%kernel.debug%')
                    ->info('Enable debug mode for Playwright integration')
                ->end()
                ->scalarNode('node_path')
                    ->defaultNull()
                    ->info('Path to the Node.js executable running the Playwright server (auto-detected when null, can be overridden per browser)')
                ->end()
                ->scalarNode('default_browser')
                    ->defaultValue('default')
                    ->info('Name of the default Playwright browser to autowire')
                ->end()
                ->scalarNode('test_browser')
                    ->defaultNull()
                    ->info('Name of the browsers entry PlaywrightTestCase launches, with the PLAYWRIGHT_* environment variables on top (environment variables only when null)')
                ->end()
                ->scalarNode('base_url')
                    ->defaultValue('%env(default::PLAYWRIGHT_BASE_URL)%')
                    ->info('Base URL used when Playwright builds absolute URLs during tests (defaults to the PLAYWRIGHT_BASE_URL env var when defined, http://localhost otherwise)')
                ->end()
                ->booleanNode('debug_logging')
                    ->defaultFalse()
                    ->info('Enable verbose Playwright logging without requiring environment variables')
                ->end()
                ->arrayNode('browsers')
                    ->info('Named Playwright browsers with per-browser configuration')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->enumNode('type')->values(['chromium', 'firefox', 'webkit'])->defaultValue('chromium')->info('Browser engine type')->end()
                            ->booleanNode('headless')->defaultTrue()->end()
                            ->integerNode('timeout_ms')->defaultValue(30000)->min(0)->info('Timeout in milliseconds for Playwright operations')->end()
                            ->integerNode('slowmo_ms')->defaultValue(0)->min(0)->info('Slow down every operation by the given milliseconds')->end()
                            ->arrayNode('args')->scalarPrototype()->end()->defaultValue([])->info('Browser launch arguments')->end()
                            ->arrayNode('env')->useAttributeAsKey('name')->scalarPrototype()->end()->defaultValue([])->info('Environment variables for the Playwright Node.js server process')->end()
                            ->scalarNode('node_path')->defaultNull()->info('Override global node_path for this browser')->end()
                            ->scalarNode('min_node_version')->defaultValue('20.0.0')->info('Minimum Node.js version required to launch the server')->end()
                            ->scalarNode('channel')->defaultNull()->info('Browser distribution channel, e.g. chrome-beta or msedge')->end()
                            ->scalarNode('screenshot_dir')->defaultNull()->info('Default directory where page screenshots are saved')->end()
                            ->scalarNode('downloads_dir')->defaultNull()->info('Directory where downloads are stored')->end()
                            ->scalarNode('videos_dir')->defaultNull()->info('Directory where context videos are recorded')->end()
                            ->arrayNode('tracing')
                                ->info('Record a Playwright trace for contexts created from this configuration')
                                ->children()
                                    ->booleanNode('enabled')->defaultFalse()->end()
                                    ->scalarNode('dir')->defaultNull()->end()
                                    ->booleanNode('screenshots')->defaultFalse()->end()
                                    ->booleanNode('snapshots')->defaultFalse()->end()
                                ->end()
                            ->end()
                            ->arrayNode('proxy')
                                ->info('Proxy applied to the browser')
                                ->children()
                                    ->scalarNode('server')->isRequired()->cannotBeEmpty()->info('Proxy server, e.g. http://host:port')->end()
                                    ->scalarNode('username')->defaultNull()->end()
                                    ->scalarNode('password')->defaultNull()->end()
                                    ->scalarNode('bypass')->defaultNull()->info('Comma-separated hosts to bypass')->end()
                                ->end()
                            ->end()
                            ->scalarNode('ws_endpoint')
                                ->defaultNull()
                                ->info('WebSocket endpoint for a remote browser connection')
                            ->end()
                        ->end()
                    ->end()
                    ->defaultValue([
                        'default' => [
                            'type' => 'chromium',
                            'headless' => true,
                            'timeout_ms' => 30000,
                            'slowmo_ms' => 0,
                            'args' => [],
                            'env' => [],
                        ],
                    ])
                ->end()
                ->arrayNode('assets')
                    ->addDefaultsIfNotSet()
                    ->info('Asset handling configuration used by the in-process dev server bridge')
                    ->children()
                        ->arrayNode('public_roots')
                            ->info('Filesystem roots that expose publicly accessible assets')
                            ->scalarPrototype()->end()
                            ->defaultValue(['%kernel.project_dir%/public'])
                        ->end()
                        ->arrayNode('prefixes')
                            ->info('URL prefixes that should be served directly by the asset bridge')
                            ->scalarPrototype()->end()
                            ->defaultValue(['/assets', '/build', '/_framework/ux'])
                        ->end()
                        ->booleanNode('disable_cache')
                            ->info('Disable HTTP caching of assets served via the bridge (useful for tests)')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => null !== self::unknownTestBrowser($config))
                ->then(static function (array $config): never {
                    throw new \InvalidArgumentException(sprintf('The "playwright.test_browser" option names the browser "%s", which is not configured under "playwright.browsers". Configured browsers: "%s".', self::unknownTestBrowser($config), implode('", "', array_keys(is_array($config['browsers'] ?? null) ? $config['browsers'] : []))));
                })
            ->end();

        return $treeBuilder;
    }

    /**
     * The test_browser value when it names no configured browser, null otherwise.
     *
     * @param array<mixed> $config
     */
    private static function unknownTestBrowser(array $config): ?string
    {
        $name = $config['test_browser'] ?? null;
        if (null === $name) {
            return null;
        }

        $name = is_scalar($name) ? (string) $name : get_debug_type($name);
        $browsers = $config['browsers'] ?? [];

        return is_array($browsers) && array_key_exists($name, $browsers) ? null : $name;
    }
}
