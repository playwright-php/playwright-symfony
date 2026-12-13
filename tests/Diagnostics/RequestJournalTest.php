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

namespace Playwright\Symfony\Tests\Diagnostics;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Playwright\Symfony\Diagnostics\RequestJournal;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class RequestJournalTest extends TestCase
{
    public function testItRecordsAndCorrelatesAMainRequest(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://example.test/editor?revision=2', 'POST');
        $request->attributes->set('_route', 'editor_save');
        $response = new Response('', 303, ['Location' => '/editor/2', 'X-Debug-Token' => 'abc', 'Content-Type' => 'text/html']);
        $journal = new RequestJournal();

        $journal->start(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $journal->finish(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame(1, $journal->count());
        $record = $journal->since()[0];
        self::assertSame($record->id, $response->headers->get(RequestJournal::RESPONSE_HEADER));
        self::assertSame($record->id, $journal->renderRequestId($record->id));
        self::assertSame('POST', $record->method);
        self::assertSame('editor_save', $record->route);
        self::assertSame('https://example.test/editor?revision=2', $record->uri);
        self::assertSame('abc', $record->profiler);
        self::assertSame('text/html', $record->contentType);
        self::assertSame(303, $record->status);
        self::assertSame('/editor/2', $record->redirectTo);
        self::assertGreaterThanOrEqual(0.0, $record->durationMs);
        self::assertNull($record->exception);
    }

    #[TestWith([1500, true])]
    #[TestWith([\PHP_INT_MAX, false])]
    public function testEarlyResponseIsRecordedOnlyIfTheJournalStarted(int $priority, bool $observed): void
    {
        $dispatcher = new EventDispatcher();
        $response = new Response('Accepted', 202);
        $dispatcher->addListener(KernelEvents::REQUEST, static fn (RequestEvent $event) => $event->setResponse($response), $priority);
        $journal = new RequestJournal();
        $dispatcher->addSubscriber($journal);
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = Request::create('/early');

        self::assertSame($response, $kernel->handle($request));
        self::assertSame(202, $response->getStatusCode());
        $id = $response->headers->get(RequestJournal::RESPONSE_HEADER);
        if ($observed) {
            self::assertNotNull($id);
            self::assertSame(RequestJournal::requestId($request), $journal->match($id, 202)->id);
        } else {
            self::assertNull($id);
            self::assertSame([], $journal->since());
        }
    }

    public function testLosingTheRequestIdAfterStartIsRejected(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/save');
        $journal = new RequestJournal();
        $journal->start(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $request->attributes->remove('_playwright_symfony_journal_id');

        $this->expectException(\LogicException::class);
        $journal->finish(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
    }

    public function testConcurrentRequestsMatchByIdentityAndStatusWithinTheirWindow(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $journal = new RequestJournal();
        $first = Request::create('https://example.test/save', 'POST');
        $second = Request::create('https://example.test/save', 'POST');
        foreach ([$first, $second] as $request) {
            $journal->start(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        }
        $firstId = RequestJournal::requestId($first);
        $secondId = RequestJournal::requestId($second);
        $journal->finish(new ResponseEvent($kernel, $second, HttpKernelInterface::MAIN_REQUEST, new Response('', 422)));
        $offset = $journal->count();
        $journal->finish(new ResponseEvent($kernel, $first, HttpKernelInterface::MAIN_REQUEST, new Response('', 201)));

        self::assertSame($journal->since($offset)[0], $journal->match($firstId, 201, $offset));
        self::assertSame($journal->since()[0], $journal->match($secondId, 422));
        self::assertNull($journal->match($secondId, 422)->exception);
        foreach ([[$firstId, 422, 0], [$secondId, 422, $offset], ['unknown', 201, 0]] as $args) {
            try {
                $journal->match(...$args);
                self::fail('Mismatched response accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('in-process', $e->getMessage());
            }
        }

        $journal->clear();
        $this->expectException(\InvalidArgumentException::class);
        $journal->renderRequestId($firstId);
    }

    public function testDuplicateCompletionIsRejected(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $journal = new RequestJournal();
        $request = Request::create('/save');
        $journal->start(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response());
        $journal->finish($event);

        $this->expectException(\LogicException::class);
        $journal->finish($event);
    }

    public function testItKeepsTheOriginalExceptionSnapshot(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://example.test/editor');
        $response = new Response('Error', 500);
        $journal = new RequestJournal();
        $journal->start(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('Original failure'));

        $journal->captureException($event);
        $event->setThrowable(new \LogicException('Rendered wrapper'));
        $journal->captureException($event);
        $journal->finish(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        $exception = $journal->since()[0]->exception;
        self::assertNotNull($exception);
        self::assertSame(\RuntimeException::class, $exception->class);
        self::assertSame('Original failure', $exception->message);
        self::assertStringContainsString(__FUNCTION__, $exception->trace);
    }

    public function testItIgnoresSubrequestsAndCanBeCleared(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('https://example.test/fragment');
        $journal = new RequestJournal();

        $journal->start(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
        $journal->finish(new ResponseEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new Response()));
        self::assertSame([], $journal->since());

        $journal->start(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $journal->finish(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $journal->clear();
        self::assertSame([], $journal->since());
    }
}
