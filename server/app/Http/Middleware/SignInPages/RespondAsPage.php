<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use Closure;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PageResponse;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every refusal or failure on the sign-in pages answered as a plain page of the pages' own (docs/design.md
 * SEC-7, SEC-18): over a limit, a forged request, a page that does not exist, anything unexpected. The
 * status and the time to wait are kept; the body is replaced, so no answer of the framework's or the
 * limiter's, with its own styles or its JSON, reaches a person here. A page the pages drew themselves
 * is left as it is.
 */
final readonly class RespondAsPage
{
    /**
     * @param  Factory  $views  Draws the page.
     */
    public function __construct(private Factory $views) {}

    /**
     * Answer a refusal or a failure as a page.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the pages' layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();
        if ($status < 400 || ($response instanceof PageResponse && $response->getOriginalContent() instanceof View)) {
            return $response;
        }
        // A refusal from before the browser session is opened, a source over its limit, comes before the
        // form errors are shared with the views, and the pages' layout reads them: it is given none.
        $page = new PageResponse($this->views->make('signIn.problem', ['status' => $status, 'retryAfter' => $response->headers->get('Retry-After'), 'errors' => new ViewErrorBag]), $status);
        foreach (['Retry-After', 'MH-Request-Id', 'Cache-Control'] as $kept) {
            if ($response->headers->has($kept)) {
                $page->headers->set($kept, (string) $response->headers->get($kept));
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $page->headers->setCookie($cookie);
        }

        return $page;
    }
}
