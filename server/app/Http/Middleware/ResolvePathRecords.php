<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CatalogueEntryInPath;
use App\Contracts\Permissions\PathPersonIds;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\ReadByOperationInPath;
use App\Models\People\Person;
use App\Services\Permissions\RecordPermissions;
use App\Services\Sessions\Practice\PracticeAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\PracticeCall;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step six of an operation (docs/design.md SEC-10, PRM-15): each id in the path resolved to its record, in path
 * order, by the resolver its part registered, and each record judged as it is resolved, the parent first, so a
 * part is never looked for under a parent the caller does not reach. The record takes the parameter's place, so
 * the controller is given the record and never the id.
 *
 * A record that exists is judged by {@see RecordPermissions::refusalFor()}, by the operation's every-record key
 * and, where it is built in as well, its mine twin, either one answering; a caller it does not reach is refused
 * at the records, whether the record is not theirs or does not exist. An id that names nothing is answered as
 * {@see RecordPermissions::missing()} says: not found only to a caller permitted to be told it, as one who holds
 * the operation's every-record key, or who reached the record a part is under; any other caller is refused
 * exactly as for a record that is not theirs, so nobody tells the two apart by the answer. A public operation
 * asks nothing of a record, and answers an id of none not found, unless its route declares its own answer to a
 * missing record (Laravel's `missing()`), as the record's own read answers it.
 *
 * An operation about the person its path names ({@see OperationDeclaration::$namesPathPerson}) is given only to
 * a caller who may see what its answer needs of that person (R129), before the input, the reauthentication and
 * the operation's own refusals are reached, so nothing is written. An entry of a fixed catalogue that a path
 * names ({@see CatalogueEntryInPath}) is no record and is not judged, nor is an id the operation's own code reads
 * for the caller ({@see ReadByOperationInPath}). A record billed to a person of its own
 * ({@see PathPersonIds::getPayerId()}) is judged for that payer as their own record.
 *
 * Every refusal here but an audience's, and an id that names nothing, is counted as a security event against
 * the caller of an operation that is not public (SEC-28): a caller trying record after record is refused each
 * time, and the count is what shows it, whether the ids name records or not. A record for a set of people the
 * caller is not in names the set and hides nothing (R168), so it is not counted.
 *
 * An id of the practice session (docs/design.md EVT-48) is no record and is not looked for. A caller it is given
 * ({@see PracticeAuthorization}) is marked ({@see PracticeCall}), with the caller's own person beside it and no other
 * record, and refused only as a real session refuses its instructor whose second factor is not live; the step that
 * answers the practice session answers the call. Any other caller, and a practice id beside another record, is
 * answered exactly as an id that names nothing.
 */
final readonly class ResolvePathRecords
{
    /**
     * @param  PathRecords  $resolvers  The resolver of each path parameter.
     * @param  OperationDeclarations  $operations  Reads what the operation declares.
     * @param  RefusedPermissions  $refusals  Counts an id that names nothing as a security event.
     * @param  RecordPermissions  $records  Judges each record, and says what an id that names nothing is answered.
     * @param  PracticeAuthorization  $practice  Whether the caller is given the practice session.
     */
    public function __construct(
        private PathRecords $resolvers,
        private OperationDeclarations $operations,
        private RefusedPermissions $refusals,
        private RecordPermissions $records,
        private PracticeAuthorization $practice,
    ) {}

    /**
     * Resolve the path's records, judging each as it is resolved.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     *
     * @throws \LogicException When a path parameter has no resolver, or a route's answer to a missing record is
     *                         no response: the operation is not whole.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $records = [];
        $ids = [];
        $declared = null;
        $practice = null;
        if ($route instanceof Route) {
            $declared = $route->parameterNames() === [] ? null : $this->operations->read($route);
            $caller = Caller::of($request);
            foreach ($route->parameterNames() as $name) {
                $value = $route->parameter($name);
                // An id of the practice session is no record: a caller it is given is marked for the step that answers
                // it, the caller's own person beside it, and any other caller, or any other record beside it, is
                // answered as an id that names nothing (EVT-48).
                $own = is_string($value) && $caller->signedInPersonId()?->value === $value;
                if (PracticeCall::names($value) && ! $this->beside($records, $caller) && $this->practice->isAuthorized($caller)) {
                    $practice ??= $name;

                    continue;
                }
                if ($practice !== null && $own) {
                    continue;
                }
                $record = is_string($value) && ! PracticeCall::names($value) && $practice === null ? $this->resolvers->resolverFor($name)->resolve($value, $records) : null;
                if ($record === null) {
                    $missing = $declared !== null && $declared->isPublic() ? $route->getMissing() : null;
                    if ($missing !== null) {
                        $answer = $missing($request);
                        if (! $answer instanceof Response) {
                            throw new \LogicException('A route\'s answer to a missing record is not a response.');
                        }

                        return $answer;
                    }
                    if ($declared === null || ! $declared->isPublic()) {
                        $this->refusals->countPermissionRefusal($caller->logName());
                    }

                    return new RefusalResponse($declared === null ? StandardRefusals::notFound() : $this->records->missing($declared, $caller, $name, $records));
                }
                // An entry of a catalogue is the same for every caller and no record; an id the operation's own
                // code reads for the caller is judged there.
                if ($declared !== null && $declared->permission !== null && ! $record instanceof CatalogueEntryInPath && ! $record instanceof ReadByOperationInPath) {
                    $refusal = $this->records->refusalFor($declared, $caller, $name, $record);
                    if ($refusal !== null) {
                        return new RefusalResponse($refusal);
                    }
                }
                $records[$name] = $record;
                $ids[] = (string) $value;
                $route->setParameter($name, $record);
            }
        }
        (new ResolvedPath($records, $ids))->keepOn($request);
        if ($practice !== null) {
            $lapsed = $this->practice->lapsed(Caller::of($request), $declared?->permission);
            if ($lapsed !== null) {
                return new RefusalResponse($lapsed);
            }
            (new PracticeCall($practice))->keepOn($request);
        }

        return $next($request);
    }

    /**
     * Whether a path's records resolved so far hold one beside which no practice id is taken: any but the caller's
     * own person.
     *
     * @param  array<string, object>  $records  The records resolved so far, by parameter.
     * @param  Caller  $caller  Who is calling.
     */
    private function beside(array $records, Caller $caller): bool
    {
        foreach ($records as $record) {
            if (! $record instanceof Person || $caller->signedInPersonId()?->value !== $record->public_id) {
                return true;
            }
        }

        return false;
    }
}
