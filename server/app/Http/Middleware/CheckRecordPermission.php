<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CatalogueEntryInPath;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\PathPersons;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\ReadByOperationInPath;
use App\Enums\Catalogue\RefusalCode;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step seven of an operation (docs/design.md SEC-10, PRM-15): the permission for each record the path
 * named, asked of the one permission function. A record that is not the caller's is answered exactly as
 * one that does not exist, so nobody can count records by the answers. A public operation asks nothing.
 *
 * Each record is asked by the operation's every-record key and, where it is built in as well, by its mine
 * twin, either one answering, in the order of the permission function. Where it is built in for a caller who
 * stands in a relationship to each path parameter's record at once (`forEach`), the mine key answers for each
 * record only through the relationship named for its parameter, so the caller must stand in each. A path that names no record gives a
 * relationship nothing to reach, so where the operation is built in for someone, the caller must hold its
 * every-record key, and is otherwise refused as
 * not permitted, as the step for the operation refuses. Where the caller's roles would give it and their
 * powers are not live, the answer, for a list and for a record alike, is that the second factor is needed
 * (SEC-21). An entry of a fixed catalogue that a path names ({@see CatalogueEntryInPath}) is no record and is
 * not asked about. An operation on the caller's own records alone declares so
 * (`ownRecords`) and is not asked. An id the operation's own code reads for the
 * caller ({@see ReadByOperationInPath}), as a search's result is read through its group's source, is not
 * asked about either. Each refusal is counted as a security event
 * against the caller, as the step for the operation counts its own (SEC-28): a caller trying record after
 * record that is not theirs is answered not found each time, and the count is what shows it. The one
 * refusal left uncounted is that a record is for a set of people the caller is not in: it names the set
 * and hides nothing (R168), so a lapsed member following links to members' pages is no security event,
 * and the call is still counted by its rate limit class.
 *
 * An operation about the person its path names ({@see OperationDeclaration::$namesPathPerson}: one whose
 * answer is that person's record, read from its answer's type, or one that says so with
 * `namingPerson`) is given only to a caller who may see what its answer needs of
 * that person (R129): for each record in the path that is about one person, any other caller is answered
 * not found here, exactly as for an id that names nobody, before the input, the reauthentication and the
 * operation's own refusals are reached, so no answer tells them the id is a person's and nothing is
 * written. A record of a class is given with its person to an instructor of the class, by a permission the
 * relationship `instructor` gives, as the class's roster names each person on it to its instructors
 * (EVT-11), and a second factor not live is still asked of them. A record billed to a person of its own ({@see PathPersons::payerOf()}) is judged for that payer
 * as their own record, whether or not they are related to its person now. Where the answer is that the second factor is needed, it stands only for a caller whose roles
 * would show what the answer needs were their powers live; any other is answered not found.
 *
 * An operation whose own code asks the permission function of each record it lists or its body names
 * (`eachRecord`), and whose path names a person, is about that person: the
 * permission is not asked of the person, since a limited holding reaches the records under its limit and
 * never a person, and the person is asked only that the caller may see their name, as above. Granting a
 * certification to a person is such an operation: what the caller reaches is the certification.
 */
final readonly class CheckRecordPermission
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  OperationDeclarations  $operations  Reads the permission the operation declares.
     * @param  RefusedPermissions  $refusals  Counts each refusal as a security event.
     * @param  RecordPermissions  $records  Asks each record, as it asks a record an operation's body names.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private OperationDeclarations $operations,
        private RefusedPermissions $refusals,
        private RecordPermissions $records,
    ) {}

    /**
     * Refuse a record the caller may not reach, as not found.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $declared = $route instanceof Route ? $this->operations->read($route) : null;
        $permission = $declared?->permission;
        if ($declared !== null && $permission !== null) {
            $caller = Caller::of($request);
            // An entry of a catalogue is the same for every caller and no record: the path names no record by it.
            // An id the operation's own code reads for the caller is asked about there.
            $records = array_filter(ResolvedPath::of($request)->records, static fn (object $record): bool => ! $record instanceof CatalogueEntryInPath && ! $record instanceof ReadByOperationInPath);
            if ($records === [] && $declared->asksForEveryRecord()) {
                $everyRecord = $this->permissions->holdsForEveryRecord($caller, $permission);
                if ($everyRecord !== true) {
                    $this->refusals->refusedPermission($caller->logName());

                    // A caller the operation answers not found to, let on by the step for the operation, is
                    // answered as for a record that does not exist (R129).
                    return new RefusalResponse($everyRecord->code === RefusalCode::PermissionMissing && self::answersNotFound($route) ? StandardRefusals::notFound() : $everyRecord);
                }
            }
            foreach ($records as $parameter => $record) {
                $refusal = $this->records->refusalFor($declared, $caller, (string) $parameter, $record);
                if ($refusal !== null) {
                    return new RefusalResponse($refusal);
                }
            }
        }

        return $next($request);
    }

    /**
     * Whether a route's declaration of its permission answers not found to some relationships (`notFoundTo`).
     *
     * @param  Route  $route  The route.
     */
    private static function answersNotFound(Route $route): bool
    {
        foreach ($route->middleware() as $middleware) {
            if (str_starts_with($middleware, CheckPermission::class.':')) {
                return PermissionRoute::of($middleware)->notFoundTo() !== [];
            }
        }

        return false;
    }
}
