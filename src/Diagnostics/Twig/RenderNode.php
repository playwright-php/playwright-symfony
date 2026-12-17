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

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Node;

/** @internal */
#[YieldReady]
final class RenderNode extends Node
{
    public function compile(Compiler $compiler): void
    {
        $compiler->write('$this->extensions[')
            ->repr(RenderExtension::class)
            ->raw(']->record($this->getTemplateName(), $context);'."\n");
    }
}
