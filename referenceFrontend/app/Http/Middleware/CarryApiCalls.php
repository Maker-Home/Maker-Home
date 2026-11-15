<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\EnvironmentName;
use App\Services\Api\ApiCallLog;
use App\Support\Api\ApiCallRecord;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Begins each request's list of calls to the API for the development bar (docs/design.md D236, R571),
 * on a development site alone. A request that answers with a redirect, as a form's post does, keeps the
 * calls it made in the session for the one page the browser lands on next, which shows them before its
 * own and takes them out, so they are shown once and kept no longer. On any other site it does nothing.
 */
final readonly class CarryApiCalls
{
    /** The session key the calls of a redirecting request are kept under. */
    public const string SESSION_KEY = 'mhApiCallsCarried';

    /**
     * @param  EnvironmentName  $environment  Where the frontend runs.
     * @param  ApiCallLog  $log  The request's calls.
     */
    public function __construct(
        private EnvironmentName $environment,
        private ApiCallLog $log,
    ) {}

    /**
     * Begin the list with what the request before kept, and keep this one's where it redirects.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->environment->servesDevelopmentPages() || ! $request->hasSession()) {
            return $next($request);
        }
        $session = $request->session();
        $kept = $session->pull(self::SESSION_KEY);
        $carried = [];
        foreach (is_array($kept) ? $kept : [] as $call) {
            $record = is_array($call) ? ApiCallRecord::carried($call) : null;
            if ($record !== null) {
                $carried[] = $record;
            }
        }
        $this->log->begin($carried);
        $response = $next($request);
        if ($response instanceof RedirectResponse && $this->log->made() !== []) {
            $session->put(self::SESSION_KEY, array_map(static fn (ApiCallRecord $call): array => $call->toArray(), $this->log->made()));
        }

        return $response;
    }
}
