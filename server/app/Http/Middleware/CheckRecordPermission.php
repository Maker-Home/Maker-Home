<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CatalogueEntryInPath;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\ReadByOperationInPath;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PracticeCall;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step seven of an operation (docs/design.md SEC-10, PRM-15): the ask for a path that names no record. Each
 * record a path names was judged as it was resolved ({@see ResolvePathRecords}); a path that names none gives a
 * relationship nothing to reach, so where the operation is built in for someone, or a holding of its key may be
 * limited ({@see OperationDeclaration::asksForEveryRecord()}), the caller must hold its every-record key, and is
 * otherwise refused in the words of the step for the operation: the permission missing, naming the key, or the
 * second factor where the caller's roles would give it and their powers are not live (SEC-21). An entry of a fixed
 * catalogue that a path names ({@see CatalogueEntryInPath}), and an id the operation's own code reads for the
 * caller ({@see ReadByOperationInPath}), name no record here. An operation on the caller's own records alone
 * (`ownRecords`), and one whose own code asks the permission function of each record it lists or its body names
 * (`eachRecord`), are not asked, nor is a call on the practice class, which the step that resolved its path
 * judged ({@see PracticeCall}, docs/design.md EVT-48). A public operation asks nothing. A refusal is counted as a security event
 * against the caller, as the step for the operation counts its own (SEC-28).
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
     * Refuse a caller who does not hold the every-record key of an operation whose path names no record.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $declared = $route instanceof Route ? $this->operations->read($route) : null;
        $permission = $declared?->permission;
        if ($declared !== null && $permission !== null && $declared->asksForEveryRecord() && PracticeCall::find($request) === null) {
            $records = array_filter(ResolvedPath::of($request)->records, static fn (object $record): bool => ! $record instanceof CatalogueEntryInPath && ! $record instanceof ReadByOperationInPath);
            if ($records === []) {
                $caller = Caller::of($request);
                $everyRecord = $this->permissions->holdsForEveryRecord($caller, $permission);
                if ($everyRecord !== true) {
                    $this->refusals->refusedPermission($caller->logName());

                    return new RefusalResponse($everyRecord);
                }
            }
        }

        return $next($request);
    }
}
