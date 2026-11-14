<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\RequestTimeLimit;
use App\Contracts\SettingsReader;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every request has a time limit (docs/design.md SEC-48): the setting `requestTimeLimitSeconds`. A
 * request that runs past it is stopped and answered as an unexpected failure. The setting stays below the
 * web server's limit on a request, at which PHP itself ends one (dev/phpFpm.conf), so the limit here is
 * the one that answers; a greater value is refused when it is set, and one stored before is read as the
 * greatest.
 */
final readonly class LimitRequestTime
{
    /** The setting. */
    public const string SETTING = 'requestTimeLimitSeconds';

    /** Its default. */
    public const int DEFAULT_SECONDS = 30;

    /**
     * Its greatest value: below the web server's limit of sixty seconds, which ends a request at PHP, and
     * below the time the reference frontend waits for the token address (`token_address_wait_seconds` in
     * its config/frontend.php, held above this by the tests of the production files), so a renewal is not
     * still running here, on the time PHP counts, after a frontend gave up on it.
     */
    public const int GREATEST_SECONDS = 30;

    /**
     * @param  RequestTimeLimit  $limit  Sets the limit.
     * @param  SettingsReader  $settings  The settings.
     */
    public function __construct(
        private RequestTimeLimit $limit,
        private SettingsReader $settings,
    ) {}

    /**
     * Limit the request's time.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->limit->limitTo(max(1, min(self::GREATEST_SECONDS, $this->settings->integer(self::SETTING))));

        return $next($request);
    }
}
