<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\Authorizer;
use App\Enums\AddressVoucher;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\SignIn\Client;
use App\Services\FirstParty\BrowserSessions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\SignIns;
use App\Support\Api\AddressDetails;
use App\Support\Api\ApiRouteFiles;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\FirstParty\FirstPartyRefusals;
use App\Support\FirstParty\FrontendOrigin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first-party step, and the declaration that an operation is first-party only (docs/design.md
 * API-13, API-16, API-17, SEC-54, SEC-21): the one door between an unknown caller and an operation that
 * passes on what a person typed. It comes after the limit by source and before scope and permission.
 *
 * It passes a call only where all of this holds, and refuses it before a session is opened, an address
 * is looked up, a secret is read or anything beyond the limit by source is counted:
 *
 * - the call came with a working integration key, which the first step checked;
 * - that key, asked alone, is a frontend's key and holds `system.signIn.pass`. The caller's own
 *   permissions are never read: the person a token names may hold the mark by a role, to give it to a key;
 * - the client the key names is registered and not removed, read at every call;
 * - the call states the caller's address, which only a frontend's key may, and the frontend's own
 *   address, which passes only where it is the origin of one of that client's return addresses.
 *
 * Any of the first three failing is `permissionMissing` naming the mark, so a key learns nothing of which.
 * A missing or wrong address is `invalidArgument` naming its header. An operation that takes the key alone
 * (its permission is public) is refused `invalidArgument` when a person's token came with it, so nothing is ever
 * done as the person that token names. The step then starts the browser's session the stated handle names
 * and holds it for the rest of the call ({@see BrowserSessions}), keeps the device and the frontend's
 * address on the request ({@see FirstPartyCall}), and, for an operation that takes the person's token
 * beside the key, refuses `signInNeeded` where the browser is not signed in to the sign-in session the
 * token names. No cookie a call carries is read.
 *
 * Declared on a route as `FirstPartyOnly::class`; a route file named `routes/api/frontend*.php` is loaded
 * under a group that applies it ({@see ApiRouteFiles}).
 */
final readonly class FirstPartyOnly
{
    /**
     * @param  Authorizer  $permissions  Whether the key, asked alone, holds the mark.
     * @param  IntegrationKeyService  $keys  The key's record, with the client it names.
     * @param  ClientService  $clients  Whether that client is registered.
     * @param  OperationDeclarations  $operations  Whether the operation takes the key alone.
     * @param  BrowserSessions  $browsers  Starts the browser's session.
     * @param  SignIns  $signIns  The sign-in session the browser is signed in to.
     */
    public function __construct(
        private Authorizer $permissions,
        private IntegrationKeyService $keys,
        private ClientService $clients,
        private OperationDeclarations $operations,
        private BrowserSessions $browsers,
        private SignIns $signIns,
    ) {}

    /**
     * Whether a route is declared first-party only, by the step itself or by its group.
     *
     * @param  Route  $route  The route.
     */
    public static function isDeclaredOn(Route $route): bool
    {
        return in_array(self::class, $route->middleware(), true);
    }

    /**
     * Pass a first-party call, or refuse it.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->cookies->replace([]);
        $caller = Caller::of($request);
        $client = $this->clientOfMarkedKey($caller);
        if ($client === null) {
            return new RefusalResponse(StandardRefusals::permissionMissing(Permission::SystemSignInPass));
        }
        if (AddressDetails::of($request)->vouchedBy !== AddressVoucher::FrontendKey) {
            return new RefusalResponse(FirstPartyRefusals::noStatedAddress(TrustedCallerAddress::STATED_ADDRESS_HEADER));
        }
        $origin = FrontendOrigin::ofStated((string) $request->headers->get(FirstPartyCall::ORIGIN_HEADER, ''));
        if ($origin === null || ! $origin->isOriginOfOneOf($client->redirect_uris)) {
            return new RefusalResponse(FirstPartyRefusals::originNotTheClients());
        }
        $route = $request->route();
        $keyAlone = $route instanceof Route && $this->operations->read($route)->isPublic();
        if ($keyAlone && $caller->hasToken()) {
            return new RefusalResponse(FirstPartyRefusals::tokenNotTaken());
        }
        $request->attributes->set(FirstPartyCall::ORIGIN_ATTRIBUTE, $origin->text());
        $device = trim((string) $request->headers->get(FirstPartyCall::DEVICE_HEADER, ''));
        if ($device !== '') {
            $request->attributes->set(FirstPartyCall::DEVICE_ATTRIBUTE, mb_substr($device, 0, FirstPartyCall::DEVICE_LENGTH));
        }

        return $this->browsers->run($request, $caller->integrationKeyId ?? throw new \LogicException('A marked key was found for a call that named none.'), function (Request $request) use ($caller, $next): Response {
            if ($caller->hasToken() && $this->signIns->current()?->public_id !== $caller->signInSessionId?->value) {
                return new RefusalResponse(FirstPartyRefusals::signInNeeded());
            }

            return $next($request);
        });
    }

    /**
     * The registered client the key the call came through serves, where that key is a working
     * frontend's key that holds the mark, asked alone, and the client is not removed; null otherwise, and
     * for a call with no key.
     *
     * @param  Caller  $caller  The caller the first step found.
     */
    private function clientOfMarkedKey(Caller $caller): ?Client
    {
        if ($caller->integrationKeyId === null) {
            return null;
        }
        $alone = new Caller(CredentialType::IntegrationKey, integrationKeyId: $caller->integrationKeyId);
        if ($this->permissions->checkOperation($alone, Permission::SystemSignInPass) !== true) {
            return null;
        }
        $key = $this->keys->find($caller->integrationKeyId->value);
        if ($key === null || $key->client_id === null || IntegrationKeyType::of($key->listGrantedPermissions()) !== IntegrationKeyType::Frontend) {
            return null;
        }

        return $this->clients->find($key->client_id);
    }
}
