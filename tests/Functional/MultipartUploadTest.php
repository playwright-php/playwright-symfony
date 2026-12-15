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
use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Test\PlaywrightTestCase;
use Playwright\Symfony\Tests\Fixtures\App\TestKernel;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;

final class MultipartUploadTest extends PlaywrightTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', false);
    }

    /** @return iterable<string, array{string, int}> */
    public static function transports(): iterable
    {
        yield 'XHR' => ['xhr', 0];
        yield 'fetch' => ['fetch', 0];
        yield 'fetch with a Request' => ['request', 0];
        yield 'fetch after 307' => ['fetch', 307];
        yield 'request after 308' => ['request', 308];
    }

    #[DataProvider('transports')]
    public function testUploadedFilesReachTheKernel(string $transport, int $redirect): void
    {
        $client = static::getPlaywrightClient();
        $client->enableUploadBuffering();
        $page = $client->visit('/hello');
        $page->setContent('<input type="file">');

        $path = tempnam(sys_get_temp_dir(), 'upload-');
        self::assertIsString($path);
        $bytes = str_repeat("\0\xff\x80\r\n", 26215)."\n";
        try {
            file_put_contents($path, $bytes);
            $page->locator('input')->setInputFiles($path);
            $status = $page->evaluate(<<<'JS'
                async ([transport, redirect]) => {
                    const url = redirect ? '/redirect?target=/echo&status=' + redirect : '/echo';
                    const body = new FormData();
                    body.append('title', 'Report');
                    body.append('files[]', document.querySelector('input').files[0]);
                    body.append('files[]', new File([], 'empty.txt'));

                    if (transport === 'xhr') {
                        return new Promise((resolve, reject) => {
                            const xhr = new XMLHttpRequest();
                            xhr.open('POST', url);
                            xhr.onload = () => resolve(xhr.status);
                            xhr.onerror = () => reject(new Error('Upload failed'));
                            xhr.send(body);
                        });
                    }

                    const init = {method: 'POST', body};
                    const response = transport === 'request'
                        ? await fetch(new Request(url, init))
                        : await fetch(url, init);

                    return response.status;
                }
                JS, [$transport, $redirect]);

            self::assertSame(200, $status);
            $request = $this->getLastRequest();
            self::assertNotNull($request);
            self::assertSame('/echo', $request->getPathInfo());
            self::assertSame('Report', $request->request->get('title'));
            $files = $request->files->all('files');
            self::assertCount(2, $files);
            self::assertContainsOnlyInstancesOf(UploadedFile::class, $files);
            self::assertSame(basename($path), $files[0]->getClientOriginalName());
            self::assertSame(hash('sha256', $bytes), hash_file('sha256', $files[0]->getPathname()));
            self::assertSame('empty.txt', $files[1]->getClientOriginalName());
            self::assertSame(0, $files[1]->getSize());
        } finally {
            unlink($path);
        }
    }

    public function testAbortedAndReopenedRequestsDoNotSendStaleFiles(): void
    {
        $client = static::getPlaywrightClient();
        $client->enableUploadBuffering();
        $page = $client->visit('/hello');
        $journal = static::getContainer()->get(RequestJournal::class);
        $offset = $journal->count();

        $result = $page->evaluate(<<<'JS'
            async () => {
                const body = new FormData();
                body.append('file', new File(['secret'], 'first.txt'));
                const xhr = new XMLHttpRequest();
                let aborted = 0;
                xhr.onabort = () => ++aborted;
                xhr.open('POST', '/echo');
                xhr.send(body);
                xhr.abort();

                xhr.open('POST', '/echo');
                xhr.send(body);
                xhr.open('POST', '/echo');
                xhr.setRequestHeader('Content-Type', 'application/json');
                const reply = await new Promise((resolve, reject) => {
                    xhr.onload = () => resolve(JSON.parse(xhr.responseText));
                    xhr.onerror = () => reject(new Error('Replacement failed'));
                    xhr.send('{"replacement":true}');
                });
                return [aborted, reply.body];
            }
            JS);

        self::assertSame([1, ['replacement' => true]], $result);
        self::assertSame(['echo'], array_column($journal->since($offset), 'route'));
        self::assertSame([], $this->getLastRequest()?->files->all());
    }

    public function testFetchDoesNotReplayAFileToAnotherOrigin(): void
    {
        $client = static::getPlaywrightClient();
        $client->enableUploadBuffering();
        $page = $client->visit('/hello');

        $result = $page->evaluate(<<<'JS'
            async () => {
                const body = new FormData();
                body.append('file', new File(['secret'], 'private.txt'));
                try {
                    await fetch('/redirect?status=307&target=http://127.0.0.1/echo', {method: 'POST', body});
                } catch (error) {
                    return error.message;
                }
            }
            JS);

        self::assertSame('Cannot replay a buffered upload across origins', $result);
        self::assertSame('/redirect', $this->getLastRequest()?->getPathInfo());
    }

    public function testAbortedFetchDoesNotReachTheKernel(): void
    {
        $client = static::getPlaywrightClient();
        $client->enableUploadBuffering();
        $page = $client->visit('/hello');

        $error = $page->evaluate(<<<'JS'
            async () => {
                const controller = new AbortController();
                const body = new FormData();
                body.append('file', new File(['secret'], 'private.txt'));
                const pending = fetch('/echo', {method: 'POST', body, signal: controller.signal});
                controller.abort();
                return pending.catch(error => error.name);
            }
            JS);

        self::assertSame('AbortError', $error);
        self::assertSame('/hello', $this->getLastRequest()?->getPathInfo());
    }

    public function testBufferingRequiresAnInterceptedBaseUrl(): void
    {
        $client = static::getPlaywrightClient();
        $client->setInterceptedHosts([]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Upload buffering requires an intercepted base URL.');
        $client->enableUploadBuffering();
    }
}
