<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\StatementTally;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every answer says where its time went, in the standard `Server-Timing` header
 * (https://www.w3.org/TR/server-timing/), which browsers show in their network tools and the development
 * bar reads (docs/design.md section 5.4). Four metrics and nothing else (LOG-3): `boot`, from the
 * request's start to this step; `app`, from this step's entry to its exit; `db`, the time of every
 * statement run in between on any connection, with their count; and `mem`, the process's peak memory in
 * whole megabytes. It is the outermost step, so `app` holds every other step. It holds no secret and is
 * sent to every caller.
 */
final readonly class AddServerTiming
{
    /** The header the metrics leave in. */
    public const string HEADER = 'Server-Timing';

    /**
     * @param  StatementTally  $tally  The statements run so far.
     */
    public function __construct(
        private StatementTally $tally,
    ) {}

    /**
     * Time one request.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $entered = microtime(true);
        $statements = $this->tally->statements();
        $milliseconds = $this->tally->milliseconds();

        $response = $next($request);

        $exited = microtime(true);
        $started = defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT');
        $boot = is_float($started) && $started <= $entered ? ($entered - $started) * 1000 : 0.0;
        $response->headers->set(self::HEADER, implode(', ', [
            sprintf('boot;dur=%.1f', $boot),
            sprintf('app;dur=%.1f', ($exited - $entered) * 1000),
            sprintf('db;dur=%.1f;desc="%d statements"', $this->tally->milliseconds() - $milliseconds, $this->tally->statements() - $statements),
            sprintf('mem;desc="%d MB"', intdiv(memory_get_peak_usage(true), 1024 * 1024)),
        ]));

        return $response;
    }
}
