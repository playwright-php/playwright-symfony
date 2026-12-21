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

namespace Playwright\Symfony\Tests\Asset;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Playwright\Symfony\Asset\AssetMapperProxy;
use Playwright\Symfony\Client\Interception\AssetFile;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\AssetMapperRepository;
use Symfony\Component\AssetMapper\MappedAsset;

#[CoversClass(AssetMapperProxy::class)]
#[UsesClass(AssetFile::class)]
final class AssetMapperProxyTest extends TestCase
{
    public function testLocateReturnsNullWhenNoMapperProvided(): void
    {
        $proxy = new AssetMapperProxy(null);
        $this->assertNull($proxy->locate('/test.css'));
    }

    public function testLocateReturnsNullWhenAssetNotFound(): void
    {
        $mapper = new class {
            public function getAssetFromPublicPath()
            {
                return null;
            }

            public function allAssets()
            {
                return [];
            }
        };
        $proxy = new AssetMapperProxy($mapper);
        $this->assertNull($proxy->locate('/missing.css'));
    }

    public function testLocateUsesAssetIndexing(): void
    {
        $asset = (object) [
            'publicPath' => '/indexed.js',
            'sourcePath' => '/path/to/source.js',
            'content' => 'console.log("indexed");',
        ];

        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAssetFromPublicPath()
            {
                return null;
            }

            public function allAssets()
            {
                return [$this->asset];
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate('/indexed.js');

        $this->assertNotNull($result);
        $this->assertSame('console.log("indexed");', $result->getContent());
    }

    public function testCustomMapperKeepsItsOwnAssetListWhenARepositoryIsAvailable(): void
    {
        $mapper = $this->createMock(AssetMapperInterface::class);
        $mapper->expects(self::once())->method('allAssets')->willReturn([
            new MappedAsset('app.js', publicPath: '/custom/app.js', content: 'custom'),
        ]);
        $mapper->expects(self::never())->method('getAsset');

        $proxy = new AssetMapperProxy($mapper, new AssetMapperRepository([], __DIR__));
        self::assertSame('custom', $proxy->locate('/custom/app.js')?->getContent());
    }

    public function testLocateStopsAtTheMatchAndResumesForUncachedPaths(): void
    {
        $mapper = new class {
            public int $compiled = 0;

            public function allAssets(): iterable
            {
                foreach (['/app.js', '/style.css'] as $path) {
                    ++$this->compiled;
                    yield (object) ['publicPath' => $path, 'content' => $path];
                }

                throw new \RuntimeException('Missing font in unrelated CSS.');
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $this->assertSame('/app.js', $proxy->locate('/app.js')?->getContent());
        $this->assertSame(1, $mapper->compiled);
        $this->assertSame('/style.css', $proxy->locate('/style.css')?->getContent());
        $this->assertSame('/app.js', $proxy->locate('/app.js')?->getContent());
        $this->assertSame(2, $mapper->compiled);

        try {
            $proxy->locate('/broken.css');
            $this->fail('The requested asset should fail to compile.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Missing font in unrelated CSS.', $e->getMessage());
        }

        $this->assertSame('/app.js', $proxy->locate('/app.js')?->getContent());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing font in unrelated CSS.');
        $proxy->locate('/broken.css');
    }

    public function testExtractionFromMethods(): void
    {
        $asset = new class {
            public function getPublicPath()
            {
                return '/method.css';
            }

            public function getSourcePath()
            {
                return '/src/method.css';
            }

            public function getContent()
            {
                return 'body { color: blue; }';
            }

            public function getLastModified()
            {
                return 123456789;
            }
        };

        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAssetFromPublicPath($path)
            {
                return '/method.css' === $path ? $this->asset : null;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate('/method.css');

        $this->assertNotNull($result);
        $this->assertSame('body { color: blue; }', $result->getContent());
        $this->assertSame(123456789, $result->getLastModified());
    }

    public function testExtractionFromProperties(): void
    {
        $asset = (object) [
            'publicPath' => '/prop.js',
            'path' => '/src/prop.js',
            'content' => 'alert(1);',
            'lastModified' => 111222333,
        ];

        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAssetFromPublicPath($path)
            {
                return '/prop.js' === $path ? $this->asset : null;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate('/prop.js');

        $this->assertNotNull($result);
        $this->assertSame('alert(1);', $result->getContent());
        $this->assertSame(111222333, $result->getLastModified());
    }

    public function testFallbackToGetAsset(): void
    {
        $asset = (object) ['publicPath' => '/fallback.txt', 'content' => 'data'];
        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAsset($path)
            {
                return 'fallback.txt' === $path ? $this->asset : null;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate('/fallback.txt');
        $this->assertNotNull($result);
        $this->assertSame('data', $result->getContent());
    }

    public function testLocateReturnsNullWhenNoSourceOrContent(): void
    {
        $asset = (object) ['publicPath' => '/nothing.txt'];
        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAsset($path)
            {
                return $this->asset;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $this->assertNull($proxy->locate('/nothing.txt'));
    }

    public function testMimeTypeResolutionFallback(): void
    {
        $asset = (object) [
            'publicPath' => '/style.css',
            'sourcePath' => '/some/file.css',
            'content' => 'css',
        ];
        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAssetFromPublicPath($path)
            {
                return $this->asset;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate('/style.css');
        $this->assertSame('text/css', $result->getContentType());
    }

    public function testCompiledAssetUsesTheContentTypeOfItsPublicPath(): void
    {
        $asset = (object) [
            'publicPath' => '/assets/styles/app-a1b2c3.css',
            'sourcePath' => '/assets/styles/app.scss',
            'content' => 'body { color: blue; }',
        ];
        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAssetFromPublicPath($path)
            {
                return $this->asset;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate('/assets/styles/app-a1b2c3.css');

        $this->assertNotNull($result);
        $this->assertSame('text/css', $result->getContentType());
    }

    #[DataProvider('typeScriptExtensions')]
    public function testTypeScriptAssetsUseJavaScriptContentType(string $extension): void
    {
        $asset = (object) [
            'publicPath' => "/controller.$extension",
            'sourcePath' => "/assets/controller.$extension",
            'content' => 'export default {};',
        ];
        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAssetFromPublicPath($path)
            {
                return $this->asset;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate("/controller.$extension");

        $this->assertNotNull($result);
        $this->assertSame('text/javascript', $result->getContentType());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function typeScriptExtensions(): iterable
    {
        foreach (['ts', 'mts', 'cts', 'tsx'] as $extension) {
            yield $extension => [$extension];
        }
    }

    public function testOctetStreamForUnknownExtension(): void
    {
        $asset = (object) ['publicPath' => '/binary.dat', 'content' => '0101'];
        $mapper = new class($asset) {
            public function __construct(private $asset)
            {
            }

            public function getAssetFromPublicPath($path)
            {
                return $this->asset;
            }
        };

        $proxy = new AssetMapperProxy($mapper);
        $result = $proxy->locate('/binary.dat');
        $this->assertSame('application/octet-stream', $result->getContentType());
    }
}
