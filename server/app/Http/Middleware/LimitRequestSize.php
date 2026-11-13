<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SettingsReader;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every request has a largest size (docs/design.md SEC-48, SEC-58): the setting
 * `requestSizeLimitBytes`, set below the front's own limit so that the refusal a person sees is the
 * system's. A larger request is refused as too large, by its stated length before its body is read, or
 * by the body itself when no length was stated.
 */
final readonly class LimitRequestSize
{
    /** The setting. */
    public const string SETTING = 'requestSizeLimitBytes';

    /** Its default: 25 MB. */
    public const int DEFAULT_BYTES = 25 * 1024 * 1024;

    /**
     * @param  SettingsReader  $settings  The settings.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * Refuse a request that is too large.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limit = $this->settings->integer(self::SETTING);
        $stated = $request->headers->get('Content-Length');
        $size = is_numeric($stated) ? (int) $stated : strlen($request->getContent());
        if ($size > $limit) {
            return new RefusalResponse(StandardRefusals::requestTooLarge($limit));
        }

        return $next($request);
    }
}
