<?php

declare(strict_types=1);

namespace App\Http\Controllers\DevBar;

use App\Services\Api\ApiCallLog;
use App\Services\Api\KeptApiCalls;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /development/calls/{callId}`: one call the development bar lists, opened (docs/design.md D275,
 * R665): its request and its response, each with its headers and its body, as they were kept, masked.
 * With script off a line of the bar opens it as a page; with script public/assets/modal.js shows the
 * same page in the modal. It is served on a development site alone (routes/web/devBar.php). A call that
 * this browser's session does not keep, or whose time has run out, is not found, in a plain sentence.
 * It calls nothing of its own, and keeps nothing of the calls its page's shell makes (the organization,
 * for a signed-in person's Feedback button), so opening a call never pushes an older one out. The answer
 * is never stored.
 */
final readonly class ShowApiCall
{
    /**
     * @param  Factory  $views  Blade.
     * @param  KeptApiCalls  $kept  The calls kept for the session.
     * @param  ApiCallLog  $log  The request's calls, which keeps nothing for this page.
     */
    public function __construct(
        private Factory $views,
        private KeptApiCalls $kept,
        private ApiCallLog $log,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $callId  The call's id.
     */
    public function __invoke(Request $request, string $callId): Response
    {
        $this->log->stopKeeping();
        $call = $request->hasSession() ? $this->kept->read($request->session(), $callId) : null;
        $response = $call === null
            ? new Response($this->views->make('devBar.callNotFound')->render(), 404)
            : new Response($this->views->make('devBar.call', ['call' => $call])->render());
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
