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

namespace Playwright\Symfony\Diagnostics\Twig;

use Playwright\Symfony\Diagnostics\RequestJournal;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Node\BodyNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

/** @internal */
final class RenderExtension extends AbstractExtension implements NodeVisitorInterface
{
    /** @var array<string, array<string, int>> */
    private array $counts = [];

    /** @var array<string, array<string, list<array<string, mixed>>>>|null */
    private ?array $variables = null;

    public function captureVariables(): void
    {
        $this->variables ??= [];
    }

    public function clear(): void
    {
        $this->counts = [];
        $this->variables = null;
    }

    public function __construct(private readonly ?RequestStack $requests = null)
    {
    }

    public function getNodeVisitors(): array
    {
        return [$this];
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            $node->setNode('display_start', new BodyNode([new RenderNode(), $node->getNode('display_start')]));
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }

    /** @param array<string, mixed> $context */
    public function record(string $template, array $context): void
    {
        $request = $this->requests?->getMainRequest();
        if (null === $request || null === $id = RequestJournal::requestId($request)) {
            return;
        }

        $this->counts[$id][$template] = 1 + ($this->counts[$id][$template] ?? 0);
        if (null !== $this->variables) {
            unset($context['app'], $context['this'], $context['computed'], $context['outerScope'], $context['outerBlocks']);
            $this->variables[$id][$template][] = $context;
        }
    }

    public function count(string $id, string $template): int
    {
        return $this->counts[$id][$template] ?? 0;
    }

    /** @return array<string, mixed> */
    public function context(string $id, string $template, ?int $occurrence): array
    {
        $contexts = $this->variables[$id][$template] ?? [];
        $count = $this->count($id, $template);
        if (null === $this->variables || count($contexts) !== $count) {
            throw new \LogicException('Call captureTemplateVariables() before visiting the page or triggering the request.');
        }
        if (null === $occurrence && $count > 1) {
            throw new \InvalidArgumentException(sprintf('Template "%s" rendered %d times. Specify a zero-based occurrence.', $template, $count));
        }

        return $contexts[$occurrence ?? 0] ?? throw new \OutOfBoundsException(sprintf('Template "%s" has no render at index %d.', $template, $occurrence ?? 0));
    }
}
