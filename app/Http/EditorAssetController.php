<?php

declare(strict_types=1);

namespace Pafish\Http;

use Pafish\Services\Editor;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class EditorAssetController
{
    public function serve(Request $request, Response $response, array $args): Response
    {
        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return $response->withStatus(405)->withHeader('Allow', 'GET, HEAD');
        }
        $plugin = (string) ($args['plugin'] ?? '');
        $path = (string) ($args['path'] ?? '');
        $file = Editor::assetFile($plugin, $path);
        if ($file === null) {
            $response->getBody()->write('404 Not Found');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        $types = [
            'js' => 'application/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8',
            'woff' => 'font/woff', 'woff2' => 'font/woff2', 'svg' => 'image/svg+xml', 'png' => 'image/png',
            'ttf' => 'font/ttf', 'eot' => 'application/vnd.ms-fontobject', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif', 'ico' => 'image/x-icon',
        ];
        $body = Editor::assetContent($plugin, $path, $file);
        $etag = '"' . hash('sha256', $body) . '"';
        $response = $response->withStatus(200)->withHeader('Content-Type', $types[strtolower(pathinfo($file, PATHINFO_EXTENSION))])
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'public, max-age=86400');
        $matches = array_map('trim', explode(',', $request->getHeaderLine('If-None-Match')));
        if (in_array($etag, $matches, true) || in_array('W/' . $etag, $matches, true) || in_array('*', $matches, true)) {
            return $response->withStatus(304);
        }
        $response = $response->withHeader('Content-Length', (string) strlen($body));
        if (strtoupper($request->getMethod()) !== 'HEAD') $response->getBody()->write($body);
        return $response;
    }
}
