<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Http\Middleware\ContentSecurityHeaders;
use Illuminate\Http\Request;

/**
 * The content security policy of the admin's API documentation page (docs/design.md API-9, SEC-18): the
 * strict policy every page carries, with one change, for this one path alone. Its viewer, the committed
 * Redoc file, writes `<style>` elements as it draws and takes no nonce for them, so `style-src` allows
 * inline styles here. Nothing else is opened: no other host, no inline script, no evaluated string. The
 * one middleware that writes the policy ({@see ContentSecurityHeaders}) asks for it here, and every other
 * page, the address of the contract itself included, keeps the strict policy.
 */
final class ApiDocumentationPage
{
    /** The page's path, the one path whose answer carries this policy. */
    public const string PATH = 'admin/api-documentation';

    /** The strict policy, but for the styles the viewer writes. */
    public const string POLICY = "default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        ."connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    /**
     * The policy for the answer to a request: this page's for its own path, and null for every other,
     * which keeps the policy it would have had.
     *
     * @param  Request  $request  The request answered.
     */
    public static function for(Request $request): ?string
    {
        return $request->path() === self::PATH ? self::POLICY : null;
    }
}
