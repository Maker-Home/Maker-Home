<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Api\ApiCallLog;
use App\Services\Api\KeptApiCalls;
use App\Services\DevBar\DevBarChoice;
use App\Support\Api\ApiCallRecord;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Begins the list of calls to the API of each request that runs in a browser's session, for the
 * development bar (D236, R571), which a signed-in person may have drawn on any site
 * (`docs/reference/architecture.md`, {@see DevBarChoice}). A request that answers with a redirect, as a form's post does, keeps
 * the calls it made in the session for the one page the browser lands on next, where the person has the
 * bar drawn: that page shows them before its own and takes them out, so they are shown once and kept no
 * longer. Beside them it keeps how long the redirecting request took, so that page places them on that
 * request's own timeline; and it gives the log when this request started, from which every call of it
 * is placed.
 *
 * Where the person has the bar drawn, on any site, it also keeps what the bar opens of each call the
 * request made, for the browser's session alone ({@see KeptApiCalls}), so a line of the bar, carried or
 * not, opens its call. A request that signed the browser out has emptied the session: the calls the session kept before
 * it are forgotten then, and only the request's own are kept, for the session that follows.
 */
final readonly class CarryApiCalls
{
    /** The session key the calls of a redirecting request are kept under. */
    public const string SESSION_KEY = 'mhApiCallsCarried';

    /** The key, in what is kept, of the calls. */
    public const string CALLS = 'calls';

    /** The key, in what is kept, of how long the request that made them took, in milliseconds. */
    public const string MILLISECONDS = 'milliseconds';

    /**
     * @param  ApiCallLog  $log  The request's calls.
     * @param  KeptApiCalls  $kept  The calls kept for the session to be opened.
     * @param  Container  $container  Makes the person's choice of the bar, which is the request's own.
     */
    public function __construct(
        private ApiCallLog $log,
        private KeptApiCalls $kept,
        private Container $container,
    ) {}

    /**
     * Begin the list with what the request before kept, keep this one's where it redirects, and keep
     * what the bar opens of each of its calls for the session.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }
        $session = $request->session();
        $kept = $session->pull(self::SESSION_KEY);
        $calls = is_array($kept) ? ($kept[self::CALLS] ?? null) : null;
        $length = is_array($kept) ? ($kept[self::MILLISECONDS] ?? null) : null;
        $carried = [];
        foreach (is_array($calls) ? $calls : [] as $call) {
            $record = is_array($call) ? ApiCallRecord::carried($call) : null;
            if ($record !== null) {
                $carried[] = $record;
            }
        }
        $keptBefore = array_keys($this->kept->listed($session));
        $this->log->begin($carried, true, self::startedAt($request), is_float($length) || is_int($length) ? (float) $length : null);
        $response = $next($request);
        $shown = $this->container->make(DevBarChoice::class)->shown();
        if ($keptBefore !== [] && ! $session->has(KeptApiCalls::SESSION_KEY)) {
            $this->kept->forget($keptBefore);
        }
        if ($shown) {
            $this->kept->keep($session, $this->log->kept());
        }
        if ($response instanceof RedirectResponse && $shown && $this->log->made() !== []) {
            $session->put(self::SESSION_KEY, [
                self::CALLS => array_map(static fn (ApiCallRecord $call): array => $call->toArray(), $this->log->made()),
                self::MILLISECONDS => $this->log->pageMilliseconds(),
            ]);
        }

        return $response;
    }

    /**
     * When the request started: as the front script noted it, or else as PHP did.
     *
     * @param  Request  $request  The request.
     * @return ?float Seconds since the Unix epoch; null where neither said.
     */
    private static function startedAt(Request $request): ?float
    {
        if (defined('LARAVEL_START')) {
            return LARAVEL_START;
        }
        $started = $request->server('REQUEST_TIME_FLOAT');

        return is_float($started) ? $started : null;
    }
}
