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

use Playwright\Symfony\Asset\AssetMapperProxy;
use Playwright\Symfony\Asset\FilesystemProxy;
use Playwright\Symfony\Client\Interception\AssetServer;
use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Diagnostics\Twig\RenderExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services()
        ->defaults()
            ->autowire()
            ->autoconfigure();

    $services->set(FilesystemProxy::class)
        ->arg('$publicRoots', param('playwright.asset_public_roots'));

    $services->set(AssetMapperProxy::class)
        ->arg('$assetMapper', service('asset_mapper')->nullOnInvalid())
        ->arg('$repository', service('asset_mapper.repository')->nullOnInvalid());

    $services->set(AssetServer::class)
        ->public()  // Make public so tests can retrieve it
        ->args([
            [
                service(AssetMapperProxy::class),
                service(FilesystemProxy::class),
            ],
            param('playwright.asset_prefixes'),
            param('playwright.asset_dev_no_cache'),
        ]);

    if ($builder->hasParameter('kernel.environment') && 'test' !== $builder->getParameter('kernel.environment')) {
        return;
    }

    $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];
    if (isset($bundles['TwigBundle'])) {
        $services->set(RenderExtension::class)
            ->autoconfigure(false)
            ->public()
            ->tag('twig.extension');

        $services->set('playwright.template_overrides', Twig\Loader\ArrayLoader::class)
            ->autoconfigure(false)
            ->public()
            ->tag('twig.loader', ['priority' => 100]);
    }

    $services->set(RequestJournal::class)
        ->arg('$templates', service(RenderExtension::class)->nullOnInvalid())
        ->public();
};
