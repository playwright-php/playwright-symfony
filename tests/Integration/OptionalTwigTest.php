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

use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Diagnostics\Twig\RenderExtension;
use Playwright\Symfony\PlaywrightSymfonyBundle;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Playwright\Symfony\Tests\Fixtures\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class OptionalTwigTest extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new WithoutTwigKernel('test', false);
    }

    public function testKernelWithoutTwigRestartsWithAnEmptyJournal(): void
    {
        $kernel = static::bootKernel();
        $container = $kernel->getContainer();
        self::assertFalse($container->has(RenderExtension::class));
        self::assertFalse($container->has('playwright.template_overrides'));
        $journal = $container->get(RequestJournal::class);
        $response = $kernel->handle(Request::create('/hello'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $journal->count());

        $next = static::bootKernel()->getContainer()->get(RequestJournal::class);
        self::assertNotSame($journal, $next);
        self::assertSame(0, $next->count());
    }
}

final class WithoutTwigKernel extends TestKernel
{
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'/without-twig';
    }

    public function getBuildDir(): string
    {
        return parent::getBuildDir().'/without-twig';
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new PlaywrightSymfonyBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $framework = ['secret' => 'test', 'test' => true];
        if (self::VERSION_ID < 70000) {
            $framework += ['http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => true]];
        }
        $container->extension('framework', $framework);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('hello', '/hello')->controller([self::class, 'hello']);
    }

    public static function hello(): \Symfony\Component\HttpFoundation\Response
    {
        return new \Symfony\Component\HttpFoundation\Response('Hello');
    }
}
