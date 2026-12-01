<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Permissions\BuiltInHolder;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Permissions\RoutePermission;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step five, and one of the four declarations (docs/design.md SEC-1, API-10, PRM-11): the permission the
 * operation requires, or that it is public. A call with no credential to an operation that is not
 * public is refused for its missing credential; any other caller is asked of the one permission
 * function, before any record is looked at, and a refusal is counted as a security event (SEC-28).
 *
 * A route declares its permission by rule, in one of the forms that name no key ({@see PermissionRoute}):
 * `CheckPermission::byPath()`, `byPath(resource: 'eventRoster')`, `byPath(action: 'edit')`, `partOf('event')`,
 * `preview('retireArea')` and `allPermissions()`, or `CheckPermission::public()`. Each is one call that returns the route's string,
 * with who it is built in for and its marks beside it as named arguments: `byPath(alsoFor: [Relationship::Own])`,
 * `partOf('event', onlyFor: [Relationship::Instructor])`, `byPath(onlyFor: [BuiltInHolder::GoodStanding])`,
 * `byPath(inGoodStanding: true, eachRecord: true)`. The key is worked out from the route ({@see RoutePermission}).
 * A worked-out key that is no case of the permissions' catalogue is a permission nobody holds: the caller is
 * refused it, named.
 *
 * An operation built in as well (`alsoFor`, `alsoForEach`) is open to its every-record key and to its mine
 * twin, either one answering, in the order of the permission function; one built in alone (`onlyFor`,
 * `onlyForEach`) asks its mine key and nothing a role is given.
 *
 * An operation whose path names no record asks the every-record key alone once the path is resolved
 * ({@see CheckRecordPermission}), which a relationship never gives, unless it says that it acts only on the
 * caller's own records (`ownRecords`), such as the token in use, or that its own code asks the permission
 * function of each record it lists or its body names (`eachRecord`), such as a broadcast naming its lists.
 * Such an operation's path may name a person, as granting a person a certification does: it is then about
 * that person, whom the caller must reach as reading a person asks (PRM-15).
 *
 * An operation whose answer is one person's record is about the person its path names by its answer's
 * type, and declares nothing more. One that is about that person and answers with no such record, such as
 * a list of the roles a person holds, says so with `addressesPerson`, naming the classes of that person's fields
 * it lists or acts on where their name is not enough. Either way the step for records refuses a caller who
 * may not see the person exactly as it refuses one for an id that names nobody, before the input or a
 * reauthentication is looked at (R129, SEC-10).
 */
final readonly class CheckPermission
{
    /** The declaration's value for a public operation. */
    public const string PUBLIC = 'public';

    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  RefusedPermissions  $refusals  Counts each refusal as a security event.
     * @param  RoutePermission  $routes  Works out the key a form of the route asks.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private RoutePermission $routes,
    ) {}

    /**
     * The declaration of the permission the rule gives the route: the path's last resource, or the one named
     * where it has another name than the path's word; the method's action, or the verb the path ends in; the
     * area of the tag the controller is filed under; every record. A small custom method that shares a permission
     * of the record it acts on names that permission's action, as sending a test of a notification asks its edit:
     * `CheckPermission::byPath(action: 'edit')`. Who it is built in for, and today's marks beside it, are named:
     * `CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer])`,
     * `CheckPermission::byPath(resource: 'timeEntry', onlyForEach: ['eventId' => Relationship::Instructor, 'personId' => Relationship::Own])`,
     * `CheckPermission::byPath(onlyFor: [BuiltInHolder::GoodStanding])`.
     *
     * @param  ?string  $resource  The resource's name, where it is not the path's word.
     * @param  ?string  $action  The action, where it is not the method's or the path's verb's: one another operation
     *                           of the resource asks by its method or its verb, as the route walk holds it.
     * @param  ?list<Relationship|BuiltInHolder>  $alsoFor  Built in as well: beside the every-record key, the
     *                                                      operation is open by the mine key to any one of these.
     * @param  ?list<Relationship|BuiltInHolder>  $onlyFor  Built in alone: the operation asks the mine key, open to
     *                                                      any one of these, and nothing a role is given; for good
     *                                                      standing alone, the every-record key.
     * @param  ?array<string, Relationship>  $alsoForEach  Built in as well, for a caller who stands in every
     *                                                     relationship named, each to the record of its path parameter.
     * @param  ?array<string, Relationship>  $onlyForEach  Built in alone, as {@see $alsoForEach} names them.
     * @param  bool  $inGoodStanding  Whether good standing gives the every-record key, beside a role.
     * @param  bool  $ownRecords  Today's mark: the operation acts only on the caller's own records ({@see self::ownRecords()}).
     * @param  bool  $eachRecord  Today's mark: its own code asks each record its body names ({@see self::eachRecord()}).
     * @param  ?list<VisibilityClass>  $addressesPerson  Today's mark: it is about the person its path names
     *                                                   ({@see self::addressesPerson()}), with what the caller must see of
     *                                                   them; their name when empty.
     * @param  bool  $fewerFor  That it is built in for fewer of the people its mine key names than the other operations
     *                          of that key are, `alsoFor` naming exactly those, as the private photo's read is for the
     *                          person and their instructor alone of the people who read a person.
     */
    public static function byPath(
        ?string $resource = null,
        ?string $action = null,
        ?array $alsoFor = null,
        ?array $onlyFor = null,
        ?array $alsoForEach = null,
        ?array $onlyForEach = null,
        bool $inGoodStanding = false,
        bool $ownRecords = false,
        bool $eachRecord = false,
        ?array $addressesPerson = null,
        bool $fewerFor = false,
    ): string {
        $parts = [
            ...($resource === null ? [] : [PermissionRoute::RESOURCE => [$resource]]),
            ...($action === null ? [] : [PermissionRoute::ACTION => [$action]]),
        ];

        return PermissionRoute::declare(PermissionRoute::BY_PATH, $parts,
            $alsoFor, $onlyFor, $alsoForEach, $onlyForEach, $inGoodStanding, $ownRecords, $eachRecord, $addressesPerson, $fewerFor)->middleware();
    }

    /**
     * The declaration of a part of a record: the record's view for a GET, its edit otherwise, in the area of
     * the route's tag. Never on a path that ends in a verb. The rest is named as {@see self::byPath()} names it:
     * `CheckPermission::partOf('event', alsoFor: [Relationship::Instructor])`.
     *
     * @param  string  $record  The record's resource, such as `event`.
     * @param  ?list<Relationship|BuiltInHolder>  $alsoFor  Built in as well, for any one of these.
     * @param  ?list<Relationship|BuiltInHolder>  $onlyFor  Built in alone, for any one of these.
     * @param  ?array<string, Relationship>  $alsoForEach  Built in as well, for the relationship to each path parameter's record.
     * @param  ?array<string, Relationship>  $onlyForEach  Built in alone, for the relationship to each path parameter's record.
     * @param  bool  $inGoodStanding  Whether good standing gives the every-record key, beside a role.
     * @param  bool  $ownRecords  Today's mark of an operation on the caller's own records alone.
     * @param  bool  $eachRecord  Today's mark of an operation whose own code asks each record.
     * @param  ?list<VisibilityClass>  $addressesPerson  Today's mark of an operation about its path's person.
     */
    public static function partOf(
        string $record,
        ?array $alsoFor = null,
        ?array $onlyFor = null,
        ?array $alsoForEach = null,
        ?array $onlyForEach = null,
        bool $inGoodStanding = false,
        bool $ownRecords = false,
        bool $eachRecord = false,
        ?array $addressesPerson = null,
    ): string {
        return PermissionRoute::declare(PermissionRoute::PART_OF, [PermissionRoute::RECORD => [$record]],
            $alsoFor, $onlyFor, $alsoForEach, $onlyForEach, $inGoodStanding, $ownRecords, $eachRecord, $addressesPerson)->middleware();
    }

    /**
     * The declaration of a preview: whatever the operation it names asks. Where that operation is built in as
     * well, the preview may name its holders beside it and no others, which the route walk holds it to; today's marks beside
     * it are named: `CheckPermission::preview('changeMembershipPlan', alsoFor: [Relationship::Own])`.
     *
     * @param  string  $operationId  The id of the operation previewed, such as `retireArea`.
     * @param  ?list<Relationship|BuiltInHolder>  $alsoFor  Built in as well, for any one of these, as the operation previewed is.
     * @param  ?array<string, Relationship>  $alsoForEach  Built in as well, for the relationship to each path parameter's record.
     * @param  bool  $inGoodStanding  Whether good standing gives the every-record key, as it does the operation previewed.
     * @param  bool  $ownRecords  Today's mark of an operation on the caller's own records alone.
     * @param  bool  $eachRecord  Today's mark of an operation whose own code asks each record.
     * @param  ?list<VisibilityClass>  $addressesPerson  Today's mark of an operation about its path's person.
     */
    public static function preview(
        string $operationId,
        ?array $alsoFor = null,
        ?array $alsoForEach = null,
        bool $inGoodStanding = false,
        bool $ownRecords = false,
        bool $eachRecord = false,
        ?array $addressesPerson = null,
    ): string {
        return PermissionRoute::declare(PermissionRoute::PREVIEW, [PermissionRoute::OPERATION => [$operationId]], alsoFor: $alsoFor, alsoForEach: $alsoForEach,
            inGoodStanding: $inGoodStanding, ownRecords: $ownRecords, eachRecord: $eachRecord, addressesPerson: $addressesPerson)->middleware();
    }

    /**
     * The declaration of an operation that asks All permissions, with today's marks beside it, named.
     *
     * @param  bool  $ownRecords  Today's mark of an operation on the caller's own records alone.
     * @param  bool  $eachRecord  Today's mark of an operation whose own code asks each record.
     * @param  ?list<VisibilityClass>  $addressesPerson  Today's mark of an operation about its path's person.
     */
    public static function allPermissions(bool $ownRecords = false, bool $eachRecord = false, ?array $addressesPerson = null): string
    {
        return PermissionRoute::declare(PermissionRoute::ALL_PERMISSIONS, ownRecords: $ownRecords, eachRecord: $eachRecord, addressesPerson: $addressesPerson)->middleware();
    }

    /**
     * The declaration of a public operation.
     */
    public static function public(): string
    {
        return self::class.':'.self::PUBLIC;
    }

    /**
     * Refuse a caller who may not use the operation.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $permission  `public`, or the word of a form that names no key.
     * @param  string  ...$rest  The form's parts.
     *
     * @throws \LogicException When the route declares its permission in no form of the rule.
     */
    public function handle(Request $request, Closure $next, string $permission, string ...$rest): Response
    {
        if ($permission === self::PUBLIC) {
            return $next($request);
        }
        $caller = Caller::of($request);
        if ($caller->isNobody()) {
            return new RefusalResponse(StandardRefusals::noCredential());
        }
        if (! in_array($permission, PermissionRoute::FORMS, true)) {
            throw new \LogicException("A route declares its permission in no form of the rule: {$permission}.");
        }
        $answer = $this->byForm($request, $caller, PermissionRoute::parse([$permission, ...array_values($rest)]));
        if ($answer instanceof Refusal) {
            $this->refusals->refusedPermission($caller->logName());

            return new RefusalResponse($answer);
        }

        return $next($request);
    }

    /**
     * Ask the key a form works out of the permission function, as a key named on the route is asked; a key
     * that is no case of the catalogue is held by nobody.
     *
     * @param  Request  $request  The request, whose route is worked out.
     * @param  Caller  $caller  The caller.
     * @param  PermissionRoute  $form  The form.
     *
     * @throws \LogicException When the request has no route.
     */
    private function byForm(Request $request, Caller $caller, PermissionRoute $form): true|Refusal
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            throw new \LogicException('A permission declared by its route is asked of a request with no route.');
        }
        $key = $this->routes->keyOf($route->methods()[0], $route->uri(), (string) $route->getControllerClass(), $form);
        $case = Permission::tryFrom($key);
        if ($case === null) {
            return StandardRefusals::permissionMissing($key);
        }
        // An operation built in as well is open to the mine key beside its every-record key, either one answering.
        $mine = $form->has(PermissionRoute::ALSO_FOR) || $form->has(PermissionRoute::ALSO_FOR_EACH) ? Permission::tryFrom(RoutePermission::mineKeyOf($key)) : null;

        return $this->permissions->forOperation($caller, ...array_filter([$case, $mine]));
    }
}
