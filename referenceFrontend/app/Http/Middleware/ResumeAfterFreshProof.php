<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Admin\FreshProofs;
use Closure;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PageResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second sending of a form that waited on the server's sign-in pages (docs/design.md SEC-59, SEC-21):
 * the form offered again carries only the state, and the fields the person typed are put back here, from
 * the session store on the frontend's own server, before the screen reads them ({@see FreshProofs::resume()}).
 * So what was typed, a secret among it, is never written into a page. A sending that names a state whose
 * form was already sent, a second press of Finish, is answered that it was sent, which says that a
 * secret it made and the person did not see must be replaced (API-22); one that names a state no form
 * was offered under is answered that nothing waits; a sending that names none passes as it came. It
 * stands in the web group after the forgery check. On every request through the browser's session it
 * first drops what has run out of the forms kept ({@see FreshProofs::prune()}).
 */
final readonly class ResumeAfterFreshProof
{
    /**
     * @param  FreshProofs  $proofs  The forms offered again.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private FreshProofs $proofs,
        private Factory $views,
    ) {}

    /**
     * Put the kept fields back into a sending that names a state.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession()) {
            $this->proofs->prune();
        }
        if ($request->isMethod('GET') || ! $request->request->has(FreshProofs::STATE_FIELD)) {
            return $next($request);
        }
        $state = $request->request->get(FreshProofs::STATE_FIELD);
        if (is_string($state) && $this->proofs->wasSent($state)) {
            return new PageResponse($this->views->make('freshProof.sent')->render(), 409);
        }
        if (! $this->proofs->resume($request)) {
            return new PageResponse($this->views->make('freshProof.nothing')->render(), 404);
        }

        return $next($request);
    }
}
