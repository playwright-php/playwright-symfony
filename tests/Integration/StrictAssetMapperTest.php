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

namespace Playwright\Symfony\Tests\Integration;

use Playwright\Symfony\Client\Interception\AssetServer;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Playwright\Symfony\Tests\Fixtures\App\TestKernel;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\KernelInterface;

final class StrictAssetMapperTest extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new StrictAssetKernel('strict_assets', false);
    }

    public function testBrokenStylesheetBeforeTheRequestedAsset(): void
    {
        $container = static::getContainer();
        $mapper = $container->get('asset_mapper');
        $server = $container->get(AssetServer::class);
        $path = $mapper->getPublicPath('styles/app.css');
        self::assertNotNull($path);
        $response = $server->handle($path);
        self::assertSame(200, $response['status']);
        self::assertSame(file_get_contents(__DIR__.'/../Fixtures/App/assets/styles/app.css'), $response['body']);

        try {
            $server->handle('/assets/broken.css');
            self::fail('A missing import must still fail in strict mode.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('missing.png', $e->getMessage());
        }

        self::assertSame($response['body'], $server->handle($path)['body']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing.png');
        $server->handle('/assets/broken.css');
    }
}

final class StrictAssetKernel extends TestKernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'asset_mapper' => [
                'paths' => [__DIR__.'/../Fixtures/strict-assets'],
                'missing_import_mode' => 'strict',
            ],
        ]);
        parent::configureContainer($container);
    }
}
