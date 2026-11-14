<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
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
 * Step seven of an operation (docs/design.md SEC-10, PRM-15): the permission for each record the path
 * named, asked of the one permission function. A record that is not the caller's is answered exactly as
 * one that does not exist, so nobody can count records by the answers. A public operation asks nothing.
 *
 * A path that names no record gives a relationship nothing to reach, so where the operation's permission
 * is one a relationship could give, the caller must hold it for every record, and is otherwise refused as
 * not permitted, as the step for the operation refuses. Where the caller's roles would give it and their
 * powers are not live, the answer, for a list and for a record alike, is that the second factor is needed
 * (SEC-21). An operation on the caller's own records alone declares so
 * ({@see CheckPermission::ownRecords()}) and is not asked. Each refusal is counted as a security event
 * against the caller, as the step for the operation counts its own (SEC-28): a caller trying record after
 * record that is not theirs is answered not found each time, and the count is what shows it.
 *
 * An operation about the person its path names ({@see CheckPermission::namingPerson()}) is given only to
 * a caller who may see that person's name (R129): any other caller is answered not found here, exactly
 * as for an id that names nobody, before the input and the fresh proof are looked at, so no answer tells
 * them the id is a person's.
 */
final readonly class CheckRecordPermission
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  OperationDeclarations  $operations  Reads the permission the operation declares.
     * @param  RefusedPermissions  $refusals  Counts each refusal as a security event.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private OperationDeclarations $operations,
        private RefusedPermissions $refusals,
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
            $records = ResolvedPath::of($request)->records;
            if ($records === [] && $declared->asksForEveryRecord()) {
                $everyRecord = $this->permissions->holdsForEveryRecord($caller, $permission);
                if ($everyRecord !== true) {
                    $this->refusals->refusedPermission($caller->logName());

                    return new RefusalResponse($everyRecord);
                }
            }
            foreach ($records as $name => $record) {
                $answer = $this->permissions->forRecord($caller, $permission, $record);
                if ($answer === true && $declared->namesPathPerson && $name === OperationDeclarations::PERSON_PARAMETER && $record instanceof Person
                    && ! in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $record->publicId()), true)) {
                    $answer = StandardRefusals::notFound();
                }
                if ($answer !== true) {
                    $this->refusals->refusedPermission($caller->logName());

                    return new RefusalResponse($answer);
                }
            }
        }

        return $next($request);
    }
}
