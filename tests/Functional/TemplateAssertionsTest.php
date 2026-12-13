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

use PHPUnit\Framework\AssertionFailedError;
use Playwright\Symfony\Diagnostics\RequestJournal;
use Playwright\Symfony\Test\PlaywrightTestCase;

final class TemplateAssertionsTest extends PlaywrightTestCase
{
    public function testFrameAndSecondClientDoNotChangeThePrimaryTemplate(): void
    {
        $this->overrideTemplate('assetmapper/demo.html.twig', '<iframe src="/hello"></iframe>');
        $this->visit('/redirect?target=/twig');
        self::assertSame('/hello', $this->getLastRequest()?->getPathInfo());
        $other = static::createPlaywrightClient()->visit('/hello');
        $journal = static::getContainer()->get(RequestJournal::class);

        $this->assertTemplateRendered('assetmapper/demo.html.twig', 1);
        $this->assertTemplateRendered('assetmapper/demo.html.twig', 0, $journal->documentId($other));
    }

    public function testSelectAnOccurrenceAfterAnotherRequest(): void
    {
        $this->captureTemplateVariables();
        $this->overrideTemplate('assetmapper/demo.html.twig', <<<'TWIG'
            {% for value in [null, 'A', 'B'] %}
                {% include 'row.html.twig' with {label: value} only %}
            {% endfor %}
            TWIG);
        $this->overrideTemplate('row.html.twig', '{{ label }}');
        $this->visit('/twig');
        $journal = static::getContainer()->get(RequestJournal::class);
        $id = $journal->documentId();
        $this->visit('/hello');

        $this->assertTemplateRendered('row.html.twig', 0);
        $this->assertTemplateRendered('row.html.twig', 3, $id);
        $this->assertTemplateVariable('row.html.twig', 'label', null, $id, 0);
        $this->assertTemplateVariable('row.html.twig', 'label', 'A', $id, 1);
        $this->assertTemplateVariable('row.html.twig', 'label', 'B', $id, 2);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('zero-based occurrence');
        $this->assertTemplateVariable('row.html.twig', 'label', 'B', $id);
    }

    public function testLateCaptureDoesNotInventValues(): void
    {
        $this->visit('/twig');
        $this->assertTemplateRendered('assetmapper/demo.html.twig');
        $this->captureTemplateVariables();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('captureTemplateVariables() before');
        $this->assertTemplateVariable('assetmapper/demo.html.twig', 'title', null);
    }

    public function testFailureDoesNotDumpOtherVariablesOrValues(): void
    {
        $this->captureTemplateVariables();
        $this->visit('/twig');

        foreach (['missing', 'title', 'app'] as $name) {
            try {
                $this->assertTemplateVariable('assetmapper/demo.html.twig', $name, null);
            } catch (AssertionFailedError $error) {
                self::assertStringContainsString($name, $error->getMessage());
                self::assertStringNotContainsString('Twig Template Demo', $error->getMessage());
                self::assertStringNotContainsString('This page is rendered', $error->getMessage());
                continue;
            }
            self::fail('A missing or non-null variable matched null.');
        }
    }

    public function testUnknownRequestCannotProveAbsence(): void
    {
        $this->visit('/twig');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown kernel request ID');
        $this->assertTemplateRendered('row.html.twig', 0, 'unknown');
    }
}
