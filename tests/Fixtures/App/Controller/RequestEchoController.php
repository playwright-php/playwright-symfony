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

namespace Playwright\Symfony\Tests\Fixtures\App\Controller;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Echoes the request the kernel received, so tests can compare it with the one they sent.
 */
final class RequestEchoController
{
    public function echo(Request $request): Response
    {
        $status = $request->query->getInt('status', 200);

        if (204 === $status) {
            return new Response('', 204);
        }

        $response = new JsonResponse([
            'method' => $request->getMethod(),
            'host' => $request->getSchemeAndHttpHost(),
            'query' => $request->query->all(),
            'parameters' => $request->request->all(),
            'files' => self::describeFiles($request->files->all()),
            'body' => $request->getContent(),
            'content_type' => $request->headers->get('content-type'),
        ], $status, ['X-Echo' => 'yes']);

        if ($request->query->getBoolean('cookie')) {
            $response->headers->setCookie(Cookie::create('echo_host', $request->getHost()));
        }

        if ($request->query->getBoolean('download')) {
            $response->headers->set('Content-Disposition', 'attachment; filename="echo.json"');
        }

        return $response;
    }

    /**
     * @param array<mixed> $files
     *
     * @return array<mixed>
     */
    private static function describeFiles(array $files): array
    {
        return array_map(static fn (mixed $file): mixed => match (true) {
            is_array($file) => self::describeFiles($file),
            $file instanceof UploadedFile => [
                'name' => $file->getClientOriginalName(),
                'type' => $file->getClientMimeType(),
                'content' => file_get_contents($file->getPathname()),
                'movable' => $file->isValid(),
            ],
            default => null,
        }, $files);
    }
}
