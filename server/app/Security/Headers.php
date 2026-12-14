<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Req;

final class Headers
{
    public static function send(string $profile): void
    {
        $common = ["object-src 'none'", "base-uri 'none'", "form-action 'self'", "frame-ancestors 'none'"];

        $csp = $profile === 'hq'
            ? array_merge([
                "default-src 'none'", "script-src 'self'", "style-src 'self'",
                "img-src 'self' data:", "font-src 'self'", "connect-src 'self'",
            ], $common)
            : array_merge([
                "default-src 'self'", "script-src 'self'", "style-src 'self'",
                "img-src 'self' data: blob:", "font-src 'self'", "connect-src 'self'",
                "media-src 'self' blob:", "worker-src 'self' blob:", "manifest-src 'self'",
            ], $common);

        if (Req::isHttps()) {
            $csp[] = 'upgrade-insecure-requests';
            header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
        }

        header_remove('X-Powered-By');
        header('Content-Security-Policy: ' . implode('; ', $csp));
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');

        if ($profile === 'hq') {
            header('Referrer-Policy: no-referrer');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
            header('Cache-Control: no-store, max-age=0');
        } else {
            header('Referrer-Policy: strict-origin-when-cross-origin');
        }
    }
}
