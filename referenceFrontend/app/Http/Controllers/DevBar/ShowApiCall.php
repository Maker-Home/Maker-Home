<?php

declare(strict_types=1);

namespace App\Http\Controllers\DevBar;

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
 * It calls nothing, and the answer is never stored.
 */
final readonly class ShowApiCall
{
    /**
     * @param  Factory  $views  Blade.
     * @param  KeptApiCalls  $kept  The calls kept for the session.
     */
    public function __construct(
        private Factory $views,
        private KeptApiCalls $kept,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $callId  The call's id.
     */
    public function __invoke(Request $request, string $callId): Response
    {
        $call = $request->hasSession() ? $this->kept->read($request->session(), $callId) : null;
        $response = $call === null
            ? new Response($this->views->make('devBar.callNotFound')->render(), 404)
            : new Response($this->views->make('devBar.call', ['call' => $call])->render());
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
