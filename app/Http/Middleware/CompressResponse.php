<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CompressResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // Skip if already encoded, or for file/binary downloads (PDF, images, etc.)
        if ($response->headers->has('Content-Encoding')) {
            return $response;
        }
        $contentType = (string) $response->headers->get('Content-Type', '');
        $isCompressible = str_contains($contentType, 'json')
            || str_contains($contentType, 'text/')
            || str_contains($contentType, 'javascript')
            || str_contains($contentType, 'xml')
            || str_contains($contentType, 'svg');

        if (!$isCompressible) {
            return $response;
        }

        $accept = (string) $request->header('Accept-Encoding', '');
        $content = $response->getContent();
        if ($content === false || strlen($content) < 1024) {
            return $response;
        }

        if (str_contains($accept, 'gzip') && function_exists('gzencode')) {
            $compressed = gzencode($content, 6);
            if ($compressed !== false && strlen($compressed) < strlen($content)) {
                $response->setContent($compressed);
                $response->headers->set('Content-Encoding', 'gzip');
                $response->headers->set('Vary', 'Accept-Encoding');
                $response->headers->remove('Content-Length');
            }
        }

        return $response;
    }
}
