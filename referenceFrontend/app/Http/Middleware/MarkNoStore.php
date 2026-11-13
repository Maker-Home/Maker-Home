<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SignInStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Cache-Control: no-store` on everything served to a signed-in person (docs/design.md SEC-62), so
 * neither the browser, nor the front, nor anything between keeps a copy. It is the outermost step of
 * the web group, so an answer the steps inside it make (the forgery check's 419) passes it too, and
 * every address no page has is answered inside that group (bootstrap/app.php). It asks after the page
 * is made, so the answer that signs a person in carries it, and asks whether the request served a
 * signed-in person at any moment, so a page made before the sign-in ended in the request carries it.
 */
final readonly class MarkNoStore
{
    /**
     * @param  SignInStore  $store  Whether the request served a signed-in person.
     */
    public function __construct(private SignInStore $store) {}

    /**
     * Mark the answer when the request served a signed-in person.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($this->store->servedSignedIn()) {
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }
}
