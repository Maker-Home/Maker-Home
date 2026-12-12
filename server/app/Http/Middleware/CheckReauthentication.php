<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CatalogueEntryInPath;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Reauthentication;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step ten, and one of the four declarations (docs/design.md SEC-59, API-10, R64): whether the operation
 * asks for a reauthentication, `none`, `each` time or `recent`. The sign-in part's records answer whether a
 * reauthentication that counts is there. It comes after the input step and after a repeat with a kept answer has
 * been answered, so a repeat is answered and not refused, and a reauthentication given for `each` is named only for
 * a call that is otherwise good; that call claims it at the start of its transaction
 * ({@see WrapInTransaction}).
 *
 * A key that calls alone stands for a reauthentication of either type, as a personal token does, since
 * neither can answer a prompt (API-22, PRM-14); the verifier answers so.
 *
 * `recentForOthers` is a recent reauthentication asked only of a caller who reaches none of the path's records
 * through a relationship the permission's catalogue row names, so one who passes by a role: a member acting on
 * their own record, or the payer on the record of a person they pay for, is asked none, and an admin acting
 * for them is asked a recent one, as the permission function says how each record was reached.
 *
 * Declared on a route as `CheckReauthentication::using(Reauthentication::Each)`.
 */
final readonly class CheckReauthentication
{
    /**
     * @param  ReauthenticationVerifier  $reauthentications  The records of reauthentications.
     * @param  OperationDeclarations  $operations  Names the operation, and reads the permission it declares.
     * @param  RecordAuthorization  $authorization  Through which relationships the caller reaches each record of the path.
     */
    public function __construct(
        private ReauthenticationVerifier $reauthentications,
        private OperationDeclarations $operations,
        private RecordAuthorization $authorization,
    ) {}

    /**
     * The declaration of the reauthentication a route asks for.
     *
     * @param  Reauthentication  $reauthentication  What it asks for.
     */
    public static function using(Reauthentication $reauthentication): string
    {
        return self::class.':'.$reauthentication->value;
    }

    /**
     * Refuse a call that lacks the reauthentication asked for.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $reauthentication  The declared value.
     */
    public function handle(Request $request, Closure $next, string $reauthentication): Response
    {
        $asked = Reauthentication::from($reauthentication);
        $route = $request->route();
        if ($asked === Reauthentication::RecentForOthers && $route instanceof Route) {
            $asked = $this->isAuthorizedAsOwn($request, $route) ? Reauthentication::None : Reauthentication::Recent;
        }
        if ($asked !== Reauthentication::None && $route instanceof Route
            && ! $this->reauthentications->hasReauthentication(Caller::of($request), $asked, (string) $this->operations->operationId($route), ResolvedPath::of($request)->ids)) {
            return new RefusalResponse(StandardRefusals::reauthenticationNeeded());
        }

        return $next($request);
    }

    /**
     * Whether the caller reaches a record of the path through a relationship, as its holder or the person who
     * pays for them, and not only by a role. A path that names no record, and an operation that declares no
     * permission, give no relationship anything to reach.
     *
     * @param  Request  $request  The request, its path resolved.
     * @param  Route  $route  Its route.
     */
    private function isAuthorizedAsOwn(Request $request, Route $route): bool
    {
        // A relationship gives the mine key the operation is open to beside its every-record key, or the mine key it
        // asks alone: the two are asked together, as the step for records asks them.
        $permissions = $this->operations->read($route)->permissions();
        if ($permissions === []) {
            return false;
        }
        $caller = Caller::of($request);
        foreach (ResolvedPath::of($request)->records as $record) {
            if (! $record instanceof CatalogueEntryInPath && $this->authorization->listGrantingRelationships($caller, $permissions, $record) !== []) {
                return true;
            }
        }

        return false;
    }
}
