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

namespace Playwright\Symfony\Tests\Client;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Playwright\Symfony\Client\RequestConverter;
use Playwright\Symfony\Tests\Fixtures\MockRequest;
use Symfony\Component\BrowserKit\Request as BrowserKitRequest;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[CoversClass(RequestConverter::class)]
class RequestConverterTest extends TestCase
{
    public function testConvertsCookies(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/',
            method: 'GET',
            headers: ['cookie' => 'a=1; b=hello%20world'],
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('1', $symfony->cookies->get('a'));
        self::assertSame('hello world', $symfony->cookies->get('b'));
    }

    public function testMultipartFileUploadCreatesUploadedFile(): void
    {
        $boundary = 'XyZ123456';
        $body = "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"field\"\r\n\r\nvalue\r\n".
            "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"file\"; filename=\"test.txt\"\r\n".
            "Content-Type: text/plain\r\n\r\nHello file!\r\n".
            "--$boundary--\r\n";

        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/upload',
            method: 'POST',
            headers: ['content-type' => 'multipart/form-data; boundary='.$boundary],
            postData: $body,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('value', $symfony->request->get('field'));
        $file = $symfony->files->get('file');
        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertSame('test.txt', $file->getClientOriginalName());
        self::assertSame('text/plain', $file->getClientMimeType());
    }

    public function testMultipartFormDataFallsBackToPostDataBufferWhenPostDataIsNull(): void
    {
        $boundary = 'XyZ123456';
        $body = "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"field\"\r\n\r\nvalue\r\n".
            "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"file\"; filename=\"test.txt\"\r\n".
            "Content-Type: text/plain\r\n\r\nHello file!\r\n".
            "--$boundary--\r\n";

        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/upload',
            method: 'POST',
            headers: ['content-type' => 'multipart/form-data; boundary='.$boundary],
            postData: null,
            postDataBuffer: $body,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('value', $symfony->request->get('field'));
        self::assertSame($body, $symfony->getContent());
        $file = $symfony->files->get('file');
        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertSame('test.txt', $file->getClientOriginalName());
    }

    public function testMultipartSupportsArrayFieldsAndUtf8Filenames(): void
    {
        $boundary = 'Boundary123';
        $binary = "Hello\0World\n";
        $body = "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"items[details][name]\"\r\n\r\nWidget\r\n".
            "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"attachments[]\"; filename*=UTF-8''caf%C3%A9.txt\r\n".
            "Content-Type: text/plain\r\n\r\n$binary\r\n".
            "--$boundary--\r\n";

        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/upload',
            method: 'POST',
            headers: ['content-type' => 'multipart/form-data; boundary='.$boundary],
            postData: $body,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        $items = $symfony->request->all('items');
        self::assertSame('Widget', $items['details']['name']);

        $attachments = $symfony->files->get('attachments');
        self::assertIsArray($attachments);
        self::assertCount(1, $attachments);
        $file = $attachments[0];
        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertSame('café.txt', $file->getClientOriginalName());
        self::assertSame('text/plain', $file->getClientMimeType());
        self::assertSame($binary, file_get_contents($file->getRealPath()));
    }

    #[DataProvider('fileContents')]
    public function testMultipartKeepsFileContentIntact(string $content): void
    {
        $boundary = 'Boundary123';
        $body = "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"file\"; filename=\"data.bin\"\r\n".
            "Content-Type: application/octet-stream\r\n\r\n$content\r\n".
            "--$boundary--\r\n";

        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/upload',
            method: 'POST',
            headers: ['content-type' => 'multipart/form-data; boundary='.$boundary],
            postData: $body,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        $file = $symfony->files->get('file');
        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertSame(\strlen($content), $file->getSize());
        self::assertSame($content, file_get_contents($file->getRealPath()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fileContents(): iterable
    {
        yield 'text ending in a newline' => ["hello upload\n"];
        yield 'text ending in blank lines' => ["hello upload\r\n\r\n"];
        yield 'binary ending in CR and LF bytes' => ["\x89PNG\x0D\x0A"];
        yield 'text without trailing newline' => ['hello upload'];
    }

    public function testMultipartKeepsTrailingNewlinesOfFieldValues(): void
    {
        $boundary = 'Boundary123';
        $body = "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"message\"\r\n\r\nfirst line\nsecond line\n\r\n".
            "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"title\"\r\n\r\nHello\r\n".
            "--$boundary--\r\n";

        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/submit',
            method: 'POST',
            headers: ['content-type' => 'multipart/form-data; boundary='.$boundary],
            postData: $body,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame("first line\nsecond line\n", $symfony->request->get('message'));
        self::assertSame('Hello', $symfony->request->get('title'));
    }

    public function testMultipartAppendsRepeatedArrayFields(): void
    {
        $boundary = 'Boundary123';
        $body = "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"choices[]\"\r\n\r\none\r\n".
            "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"choices[]\"\r\n\r\nthree\r\n".
            "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"uploads[]\"; filename=\"a.txt\"\r\n".
            "Content-Type: text/plain\r\n\r\naaa\r\n".
            "--$boundary\r\n".
            "Content-Disposition: form-data; name=\"uploads[]\"; filename=\"b.txt\"\r\n".
            "Content-Type: text/plain\r\n\r\nbbb\r\n".
            "--$boundary--\r\n";

        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/submit',
            method: 'POST',
            headers: ['content-type' => 'multipart/form-data; boundary='.$boundary],
            postData: $body,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame(['one', 'three'], $symfony->request->all('choices'));

        $uploads = $symfony->files->get('uploads');
        self::assertIsArray($uploads);
        self::assertCount(2, $uploads);
        self::assertSame('a.txt', $uploads[0]->getClientOriginalName());
        self::assertSame('b.txt', $uploads[1]->getClientOriginalName());
    }

    public function testConvertsHttpMethods(): void
    {
        $converter = new RequestConverter();

        $methods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'];
        foreach ($methods as $method) {
            $request = new MockRequest(
                url: 'http://localhost/api/users',
                method: $method,
            );

            $symfony = $converter->convertToSymfonyRequest($request);

            self::assertSame($method, $symfony->getMethod());
            self::assertSame($method, $symfony->server->get('REQUEST_METHOD'));
        }
    }

    public function testExtractsQueryParameters(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/search?q=test&page=2&filter[]=active&filter[]=new',
            method: 'GET',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('test', $symfony->query->get('q'));
        self::assertSame('2', $symfony->query->get('page'));
        self::assertSame(['active', 'new'], $symfony->query->all('filter'));
    }

    public function testHandlesEmptyQueryString(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/api/users',
            method: 'GET',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertEmpty($symfony->query->all());
    }

    public function testConvertsFormUrlencodedBody(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/submit',
            method: 'POST',
            headers: ['content-type' => 'application/x-www-form-urlencoded'],
            postData: 'name=John&email=john%40example.com&age=30',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('John', $symfony->request->get('name'));
        self::assertSame('john@example.com', $symfony->request->get('email'));
        self::assertSame('30', $symfony->request->get('age'));
    }

    public function testConvertsJsonBody(): void
    {
        $converter = new RequestConverter();
        $json = json_encode(['name' => 'John', 'age' => 30], JSON_THROW_ON_ERROR);
        $request = new MockRequest(
            url: 'http://localhost/api/users',
            method: 'POST',
            headers: ['content-type' => 'application/json'],
            postData: $json,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame($json, $symfony->getContent());
        self::assertSame('application/json', $symfony->headers->get('content-type'));
    }

    public function testMapsHeaders(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/',
            method: 'GET',
            headers: [
                'user-agent' => 'Mozilla/5.0',
                'accept' => 'application/json',
                'x-custom-header' => 'custom-value',
                'authorization' => 'Bearer token123',
            ],
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('Mozilla/5.0', $symfony->headers->get('user-agent'));
        self::assertSame('application/json', $symfony->headers->get('accept'));
        self::assertSame('custom-value', $symfony->headers->get('x-custom-header'));
        self::assertSame('Bearer token123', $symfony->headers->get('authorization'));
    }

    public function testHandlesContentTypeAndContentLengthHeaders(): void
    {
        $converter = new RequestConverter();
        $content = 'test body content';
        $request = new MockRequest(
            url: 'http://localhost/',
            method: 'POST',
            headers: [
                'content-type' => 'text/plain',
                'content-length' => (string) strlen($content),
            ],
            postData: $content,
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('text/plain', $symfony->server->get('CONTENT_TYPE'));
        self::assertSame((string) strlen($content), $symfony->server->get('CONTENT_LENGTH'));
    }

    public function testParsesUrlComponents(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'https://example.com:8443/path/to/resource?key=value#fragment',
            method: 'GET',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('example.com', $symfony->server->get('SERVER_NAME'));
        self::assertSame('example.com:8443', $symfony->server->get('HTTP_HOST'));
        self::assertSame(8443, $symfony->server->get('SERVER_PORT'));
        self::assertSame('on', $symfony->server->get('HTTPS'));
        self::assertSame('/path/to/resource?key=value', $symfony->server->get('REQUEST_URI'));
    }

    #[DataProvider('requestPorts')]
    public function testPreservesPortsInGeneratedRequestUrls(string $url, string $host, int $port): void
    {
        $converter = new RequestConverter();
        $request = $converter->convertToSymfonyRequest(new MockRequest(url: $url.'/hello'));

        self::assertSame($host, $request->headers->get('host'));
        self::assertSame($port, $request->getPort());
        self::assertSame($url, $request->getSchemeAndHttpHost());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function requestPorts(): iterable
    {
        yield 'HTTP' => ['http://localhost:82', 'localhost:82', 82];
        yield 'HTTPS' => ['https://example.com:8443', 'example.com:8443', 8443];
        yield 'IPv6' => ['http://[::1]:8080', '[::1]:8080', 8080];
    }

    public function testHandlesHttpScheme(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/',
            method: 'GET',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('off', $symfony->server->get('HTTPS'));
    }

    public function testHandlesHttpsScheme(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'https://localhost/',
            method: 'GET',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('on', $symfony->server->get('HTTPS'));
    }

    public function testUsesDefaultPortWhenNotSpecified(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'http://localhost/path',
            method: 'GET',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame(80, $symfony->server->get('SERVER_PORT'));
    }

    public function testHandlesInvalidUrl(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(
            url: 'not-a-valid-url',
            method: 'GET',
        );

        $symfony = $converter->convertToSymfonyRequest($request);

        // When parse_url fails, we fallback to defaults
        self::assertSame('localhost', $symfony->server->get('SERVER_NAME'));
        self::assertSame('not-a-valid-url', $symfony->server->get('REQUEST_URI'));
    }

    public function testPopulatesRemoteAddr(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(url: 'http://localhost/', method: 'GET');

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('127.0.0.1', $symfony->getClientIp());
    }

    public function testPopulatesQueryString(): void
    {
        $converter = new RequestConverter();
        $request = new MockRequest(url: 'https://example.test/list?page=2&sort=name', method: 'GET');

        $symfony = $converter->convertToSymfonyRequest($request);

        self::assertSame('page=2&sort=name', $symfony->getQueryString());
        self::assertSame('https://example.test/list?page=2&sort=name', $symfony->getUri());
        self::assertSame('2', $symfony->query->get('page'));
    }

    public function testBrowserKitRequestIsBuiltOnTopOfTheNavigation(): void
    {
        $converter = new RequestConverter();
        $navigation = new MockRequest(
            url: 'https://second.example.test/items?page=2',
            headers: ['cookie' => 'sid=abc', 'accept' => 'text/html', 'accept-language' => 'fr'],
        );
        $request = new BrowserKitRequest(
            'https://second.example.test/items?page=2',
            'POST',
            ['item' => ['name' => 'probe', 'tags' => ['a', 'b']]],
            server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CUSTOM' => 'one'],
        );

        $symfony = $converter->convertBrowserKitRequest($request, $navigation);

        self::assertSame('POST', $symfony->getMethod());
        self::assertSame('https://second.example.test/items?page=2', $symfony->getUri());
        self::assertSame(['item' => ['name' => 'probe', 'tags' => ['a', 'b']]], $symfony->request->all());
        self::assertSame(['sid' => 'abc'], $symfony->cookies->all());
        // the server parameters of the BrowserKit request win over the browser's headers
        self::assertSame('application/json', $symfony->headers->get('accept'));
        self::assertSame('one', $symfony->headers->get('x-custom'));
        self::assertSame('fr', $symfony->headers->get('accept-language'));
    }

    public function testBrowserKitUploadsBecomeTestFiles(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pw_upload_');
        self::assertIsString($path);
        file_put_contents($path, 'a,b');

        try {
            $converter = new RequestConverter();
            $request = new BrowserKitRequest('http://localhost/upload', 'POST', files: [
                'report' => new UploadedFile($path, 'report.csv', 'text/csv'),
            ]);

            $symfony = $converter->convertBrowserKitRequest($request, new MockRequest(url: 'http://localhost/upload'));

            $report = $symfony->files->get('report');
            self::assertInstanceOf(UploadedFile::class, $report);
            self::assertSame('report.csv', $report->getClientOriginalName());
            self::assertSame('text/csv', $report->getClientMimeType());
            // valid only as a test file: it was not uploaded through PHP
            self::assertTrue($report->isValid());
        } finally {
            @unlink($path);
        }
    }
}
