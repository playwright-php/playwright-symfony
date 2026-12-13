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

namespace Playwright\Symfony\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Playwright\Symfony\Tests\Fixtures\App\TestKernel;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * BrowserKit requests reach the kernel as they were sent.
 */
final class BrowserKitRequestTest extends PlaywrightTestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', false);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function testGetOnAnotherInterceptedHostKeepsThatHost(): void
    {
        $client = static::getPlaywrightClient();

        $client->request('GET', 'http://testapp.local/request/echo?probe=1&cookie=1');

        $echo = $this->echoed();
        self::assertSame('GET', $echo['method']);
        self::assertSame('http://testapp.local', $echo['host']);
        self::assertSame(['probe' => '1', 'cookie' => '1'], $echo['query']);
        self::assertSame('testapp.local', $client->getCookieJar()->get('echo_host', '/', 'testapp.local')?->getValue());
    }

    public function testPostSendsFlatAndNestedParameters(): void
    {
        $parameters = [
            '_username' => 'probe',
            'filters' => ['tags' => ['a', 'b'], 'range' => ['min' => '1']],
        ];

        static::getPlaywrightClient()->request('POST', 'http://testapp.local/request/echo', $parameters);

        $echo = $this->echoed();
        self::assertSame('POST', $echo['method']);
        self::assertSame('http://testapp.local', $echo['host']);
        self::assertSame($parameters, $echo['parameters']);
    }

    public function testFilesAreUploaded(): void
    {
        static::getPlaywrightClient()->request('POST', '/request/echo', ['title' => 'report'], [
            'report' => new UploadedFile($this->temporaryFile('a,b'), 'report.csv', 'text/csv'),
        ]);

        $echo = $this->echoed();
        self::assertSame(['title' => 'report'], $echo['parameters']);
        self::assertSame(
            ['report' => ['name' => 'report.csv', 'type' => 'text/csv', 'content' => 'a,b', 'movable' => true]],
            $echo['files'],
        );
    }

    #[DataProvider('methodsWithABody')]
    public function testJsonRequestSendsItsMethodAndBody(string $method): void
    {
        static::getPlaywrightClient()->jsonRequest($method, '/request/echo', ['name' => 'probe', 'nested' => ['a' => 1]]);

        $echo = $this->echoed();
        self::assertSame($method, $echo['method']);
        self::assertSame('{"name":"probe","nested":{"a":1}}', $echo['body']);
        self::assertSame('application/json', $echo['content_type']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodsWithABody(): iterable
    {
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method => [$method];
        }
    }

    public function testAFragmentOnTheCurrentUrlStillReachesTheKernel(): void
    {
        $client = static::getPlaywrightClient();

        $client->request('POST', '/request/echo', ['a' => '1']);
        $client->request('GET', '/request/echo#top');

        self::assertSame('GET', $this->echoed()['method']);
    }

    public function testHostThatIsNotInterceptedIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot visit "https://outside.example.test/login": its host is not one of the intercepted hosts.');

        static::getPlaywrightClient()->request('GET', 'https://outside.example.test/login');
    }

    public function testTheResponseCarriesTheKernelStatusAndHeaders(): void
    {
        $client = static::getPlaywrightClient();

        $client->request('GET', '/request/echo?status=201');

        $response = $client->getInternalResponse();
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('yes', $response->getHeader('X-Echo'));
    }

    public function testNoContentLeavesThePageWhereItWas(): void
    {
        $client = static::getPlaywrightClient();
        $this->visit('/hello');

        $client->request('DELETE', '/request/echo?status=204');

        self::assertSame(204, $client->getInternalResponse()->getStatusCode());
        self::assertSame($this->getBaseUrl().'/hello', $client->getPage()->url());
    }

    public function testDownloadLeavesThePageWhereItWas(): void
    {
        $client = static::getPlaywrightClient();
        $this->visit('/hello');

        $client->request('GET', '/request/echo?download=1');

        self::assertSame('attachment; filename="echo.json"', $client->getInternalResponse()->getHeader('Content-Disposition'));
        self::assertSame($this->getBaseUrl().'/hello', $client->getPage()->url());
    }

    /**
     * @return array<string, mixed>
     */
    private function echoed(): array
    {
        $echo = json_decode(static::getPlaywrightClient()->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($echo);

        return $echo;
    }

    private function temporaryFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pw_request_');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
