<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\OperationDeclarations;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * The origin rule (docs/design.md SEC-49, EVT-16, API-16): a courtesy to browsers, which says whether a
 * page from another site may read an answer, and never a control. It stops no request.
 *
 * An answer of a public operation, a refusal included, says that any origin may read it, so another
 * site's page can show what the public operations give without the reference frontend. An answer of an
 * operation that takes a credential says nothing, so no other site's page can read it: one is answered
 * only to an origin that has been registered, and none is. Nothing else answers about origins, and no
 * header that allows credentials is ever sent. A public operation takes no header a browser would ask
 * about first, so no preflight is answered. An operation is public by its own declaration on its route
 * ({@see CheckPermission::public()}), the one the permission step reads. An operation that only a
 * first-party frontend may call is never answered as readable by any origin, whatever its permission: its
 * answers carry a browser's handle and a sign-in code, and are for that frontend's server alone (API-13).
 */
final readonly class RespondToOrigins
{
    /** The header that names who may read an answer. */
    public const string HEADER = 'Access-Control-Allow-Origin';

    /** Any origin. */
    private const string ANY = '*';

    /**
     * @param  OperationDeclarations  $operations  What each operation declares.
     */
    public function __construct(private OperationDeclarations $operations) {}

    /**
     * Say who may read the answer.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $route = $request->route();
        if ($route instanceof Route && $this->operations->isOperation($route) && in_array(CheckPermission::public(), $route->middleware(), true)
            && ! $this->operations->declaresFirstParty($route)) {
            $response->headers->set(self::HEADER, self::ANY);
        } else {
            $response->headers->remove(self::HEADER);
        }

        return $response;
    }
}
