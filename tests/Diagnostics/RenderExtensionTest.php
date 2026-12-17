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

use PHPUnit\Framework\TestCase;
use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Diagnostics\Twig\RenderExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class RenderExtensionTest extends TestCase
{
    public function testVariablesAreOptInAndClearedWithTheJournal(): void
    {
        $stack = new RequestStack();
        $extension = new RenderExtension($stack);
        $journal = new RequestJournal($extension);
        $request = Request::create('/profile');
        $stack->push($request);
        $journal->start(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        $id = RequestJournal::requestId($request);

        $object = new \stdClass();
        $ref = \WeakReference::create($object);
        $extension->record('profile', ['user' => $object]);
        unset($object);
        self::assertNull($ref->get());
        self::assertSame(1, $extension->count($id, 'profile'));

        $extension->captureVariables();
        $object = (object) ['name' => 'A'];
        $ref = \WeakReference::create($object);
        $context = array_fill_keys(['app', 'this', 'computed', 'outerScope', 'outerBlocks'], 'framework');
        $extension->record('account', $context + ['user' => $object, 'name' => $object->name]);
        $object->name = 'B';
        self::assertSame(['user' => $object, 'name' => 'A'], $extension->context($id, 'account', null));
        self::assertSame('B', $extension->context($id, 'account', null)['user']->name);
        unset($object);

        $journal->clear();
        self::assertNull($ref->get());
        self::assertSame(0, $extension->count($id, 'account'));
        $this->expectException(\LogicException::class);
        $extension->context($id, 'account', null);
    }
}
