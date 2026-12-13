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

namespace Playwright\Symfony\Diagnostics;

use Playwright\Network\ResponseInterface;
use Playwright\Page\PageInterface;
use Playwright\Symfony\Diagnostics\Twig\RenderExtension;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Records main-request metadata without collecting request bodies. */
final class RequestJournal implements EventSubscriberInterface
{
    public const RESPONSE_HEADER = 'X-Playwright-Symfony-Request';

    private const ATTRIBUTE_PREFIX = '_playwright_symfony_journal_';

    /** @var list<KernelRequest> */
    private array $requests = [];

    /** @var array<string, int> */
    private array $positions = [];

    /** @var \WeakMap<PageInterface, string|null> */
    private \WeakMap $documents;

    public function __construct(private readonly ?RenderExtension $templates = null)
    {
        $this->documents = new \WeakMap();
    }

    /** @internal Only a navigation response identifies the main document unambiguously. */
    public function selectDocument(PageInterface $page, ?ResponseInterface $response): void
    {
        $id = array_change_key_case($response?->headers() ?? [])[strtolower(self::RESPONSE_HEADER)] ?? null;
        $position = null === $id ? null : ($this->positions[$id] ?? null);
        $this->documents[$page] = null !== $position && $response?->status() === $this->requests[$position]->status ? $id : null;
    }

    public function documentId(?PageInterface $page = null): string
    {
        foreach ($this->documents as $candidate => $id) {
            if (null !== $id && ($candidate === $page || (null === $page && 1 === count($this->documents)))) {
                return $id;
            }
        }

        throw new \LogicException('Visit a document in-process or pass an explicit request ID when the page is ambiguous.');
    }

    /** Match a browser response to a completed kernel request in this observation. */
    public function match(string $id, int $status, int $since = 0): KernelRequest
    {
        $request = $this->completed($id);
        if ($since < 0 || $this->positions[$id] < $since || $request->status !== $status) {
            throw new \InvalidArgumentException('Response status or observation window does not match the in-process kernel request.');
        }

        return $request;
    }

    public function renderRequestId(?string $requestId = null): string
    {
        return null === $requestId ? $this->documentId() : $this->completed($requestId)->id;
    }

    private function completed(string $id): KernelRequest
    {
        $position = $this->positions[$id] ?? throw new \InvalidArgumentException('Unknown kernel request ID. Use a completed request from this in-process kernel.');

        return $this->requests[$position];
    }

    public static function requestId(\Symfony\Component\HttpFoundation\Request $request): ?string
    {
        $id = $request->attributes->get(self::ATTRIBUTE_PREFIX.'id');

        return is_string($id) ? $id : null;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['start', \PHP_INT_MAX],
            KernelEvents::EXCEPTION => ['captureException', 4096],
            KernelEvents::RESPONSE => ['finish', -1024],
        ];
    }

    public function start(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $event->getRequest()->attributes->set(self::ATTRIBUTE_PREFIX.'started', hrtime(true));
        $event->getRequest()->attributes->set(self::ATTRIBUTE_PREFIX.'id', bin2hex(random_bytes(16)));
    }

    public function captureException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest() || $event->getRequest()->attributes->has(self::ATTRIBUTE_PREFIX.'exception')) {
            return;
        }

        $error = $event->getThrowable();
        $event->getRequest()->attributes->set(
            self::ATTRIBUTE_PREFIX.'exception',
            new ServerException($error::class, $error->getMessage(), $error->getFile().':'.$error->getLine()."\n".$error->getTraceAsString()),
        );
    }

    public function finish(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();
        $started = $request->attributes->get(self::ATTRIBUTE_PREFIX.'started');
        $id = $request->attributes->get(self::ATTRIBUTE_PREFIX.'id');
        // An earlier listener at the same priority can answer before start() runs.
        if (null === $started && null === $id) {
            return;
        }

        if (!is_string($id)) {
            throw new \LogicException('The kernel request lost its journal ID.');
        }

        if (isset($this->positions[$id])) {
            throw new \LogicException('The kernel request was already recorded.');
        }

        $exception = $request->attributes->get(self::ATTRIBUTE_PREFIX.'exception');
        $response->headers->set(self::RESPONSE_HEADER, $id);
        $this->positions[$id] = count($this->requests);
        $this->requests[] = new KernelRequest(
            $id,
            $request->getMethod(),
            $request->attributes->getString('_route'),
            $request->getUri(),
            $response->getStatusCode(),
            is_int($started) ? (hrtime(true) - $started) / 1e6 : 0.0,
            $response->headers->get('Location'),
            $exception instanceof ServerException ? $exception : null,
            $response->headers->get('X-Debug-Token'),
            $response->headers->get('Content-Type'),
        );
    }

    /** @return list<KernelRequest> */
    public function since(int $offset = 0): array
    {
        return array_slice($this->requests, $offset);
    }

    public function count(): int
    {
        return count($this->requests);
    }

    public function clear(): void
    {
        $this->requests = [];
        $this->positions = [];
        $this->templates?->clear();
        $this->documents = new \WeakMap();
    }
}
