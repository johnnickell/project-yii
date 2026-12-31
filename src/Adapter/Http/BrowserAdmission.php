<?php

declare(strict_types=1);

namespace App\Adapter\Http;

use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Class BrowserAdmission
 */
final class BrowserAdmission
{
    /**
     * Checks a bodyless browser read after origin admission
     */
    public static function assertRead(ServerRequestInterface $request): void
    {
        self::assertFetchMetadata($request);
        if ($request->getMethod() !== 'GET') {
            throw new PermissionDenied();
        }

        if (
            str_contains($request->getRequestTarget(), '?')
            || $request->hasHeader('Content-Type')
            || $request->getBody()->read(1) !== ''
        ) {
            throw new InvalidInput();
        }
    }

    /**
     * Checks optional browser provenance without treating missing metadata as proof
     */
    public static function assertFetchMetadata(ServerRequestInterface $request): void
    {
        $allowed = [
            'Sec-Fetch-Site' => ['same-origin'],
            'Sec-Fetch-Mode' => ['cors', 'same-origin'],
            'Sec-Fetch-Dest' => ['empty']
        ];
        foreach ($allowed as $name => $values) {
            $header = $request->getHeader($name);
            if ($header !== [] && (count($header) !== 1 || !in_array($header[0], $values, true))) {
                throw new PermissionDenied();
            }
        }

        if ($request->hasHeader('Sec-Fetch-User')) {
            throw new PermissionDenied();
        }
    }
}
