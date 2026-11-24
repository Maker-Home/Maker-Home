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
 * Declared on a route as `CheckPermission::using(Permission::MembersPersonView)`, or
 * `CheckPermission::public()`.
 *
 * An operation whose path names no record, and whose permission a relationship could give (the
 * permission's catalogue row names one), is asked once more after the path is resolved
 * ({@see CheckRecordPermission}): whether the caller holds the permission for every record, which a
 * relationship never gives. An operation that acts only on the caller's own records, such as the token
 * in use, says so instead, in the one way there is: `CheckPermission::ownRecords(Permission::MembersSignInOwn)`.
 * Only a permission one of five relationships gives may be declared so ({@see self::OWN_RECORD_RELATIONSHIPS}):
 * `own`, `queueRole` for a list of the records given to the caller's roles, `audience` for a list of the
 * pages written for the caller, `scopeSubject` for what a link's token was issued for, and `student` for
 * the list of people, which gives an instructor their students. The operation's
 * own code then asks the permission function of each record it lists or its body names.
 *
 * A permission a holding may be limited for (PRM-5), such as sending a broadcast, is held by a limited holder
 * only on records under the limit, so an operation whose path names no record is asked for every record
 * as well, and a limited holder is refused it. One whose own code asks the permission function of each
 * record its body names, such as a broadcast naming its lists, says so instead:
 * `CheckPermission::eachRecord(Permission::MessagesBroadcastSend)`, and only for such a permission. Such an
 * operation's path may name a person, as granting a person a certification does: it is then about that
 * person, who is asked only that the caller sees their name (R129).
 *
 * An operation whose answer is one person's record is about the person its path names by its answer's
 * type, and declares nothing more. One that is about that person and answers with no such record, such as
 * a list of the roles a person holds or an end of one of them, says so:
 * `CheckPermission::namingPerson(Permission::SystemRoleView)`, and names the classes of that person's fields
 * it lists or acts on where their name is not enough, as a person's sign-in sessions:
 * `CheckPermission::namingPerson(Permission::MembersSignInRevoke, VisibilityClass::SignIn)`. Either way the step for records answers a
 * person the caller may not see exactly as one that does not exist, before the input or a reauthentication is
 * looked at (R129, SEC-10).
 *
 * An operation where only a role gives a permission that a relationship gives on other operations says
 * so: `CheckPermission::byRoleAlone($permission)`. Its caller is asked here whether
 * they hold the permission for every record, so a caller whose role does not give it is refused for the
 * missing permission, named (PRM-8), ahead of the path, and nothing tells which records exist.
 *
 * A route may instead declare its permission by rule, in one of the forms that name no key
 * ({@see PermissionRoute}): `CheckPermission::byPath()`, `byPath(resource: 'eventRoster')`, `partOf('event')`,
 * `preview('retireArea')` and `allPermissions()`. Each is one call that returns the route's string, with who it
 * is built in for and today's marks beside it as named arguments: `byPath(alsoFor: [Relationship::Own])`,
 * `partOf('event', onlyFor: [Relationship::Instructor])`, `byPath(onlyFor: [BuiltInHolder::GoodStanding])`,
 * `byPath(inGoodStanding: true, eachRecord: true)`. The key is worked out from the route ({@see RoutePermission}) and asked of the permission function as
 * a key named on the route is. A worked-out key that is no case of the permissions' catalogue is a permission
 * nobody holds: the caller is refused it, named.
 */
final readonly class CheckPermission
{
    /** The declaration's value for a public operation. */
    public const string PUBLIC = 'public';

    /** The declaration's second value for an operation that acts only on the caller's own records. */
    public const string OWN_RECORDS = 'ownRecords';

    /** The relationships whose permission an operation may declare for the caller's own records alone. */
    public const array OWN_RECORD_RELATIONSHIPS = [Relationship::Own, Relationship::QueueRole, Relationship::Audience, Relationship::ScopeSubject, Relationship::Student];

    /** The declaration's second value for an operation about the person its path names. */
    public const string NAMES_PERSON = 'namesPerson';

    /** The declaration's second value for an operation whose own code asks each record its body names. */
    public const string EACH_RECORD = 'eachRecord';

    /** The declaration's second value for an operation where only a role gives the permission. */
    public const string BY_ROLE_ALONE = 'byRoleAlone';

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
     * area of the tag the controller is filed under; every record. Who it is built in for, and today's marks
     * beside it, are named: `CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer])`,
     * `CheckPermission::byPath(resource: 'timeEntry', onlyForEach: ['eventId' => Relationship::Instructor, 'personId' => Relationship::Own])`,
     * `CheckPermission::byPath(onlyFor: [BuiltInHolder::GoodStanding])`.
     *
     * @param  ?string  $resource  The resource's name, where it is not the path's word.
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
     * @param  ?list<VisibilityClass>  $namingPerson  Today's mark: it is about the person its path names
     *                                                ({@see self::namingPerson()}), with what the caller must see of
     *                                                them; their name when empty.
     */
    public static function byPath(
        ?string $resource = null,
        ?array $alsoFor = null,
        ?array $onlyFor = null,
        ?array $alsoForEach = null,
        ?array $onlyForEach = null,
        bool $inGoodStanding = false,
        bool $ownRecords = false,
        bool $eachRecord = false,
        ?array $namingPerson = null,
    ): string {
        return PermissionRoute::declare(PermissionRoute::BY_PATH, $resource === null ? [] : [PermissionRoute::RESOURCE => [$resource]],
            $alsoFor, $onlyFor, $alsoForEach, $onlyForEach, $inGoodStanding, $ownRecords, $eachRecord, $namingPerson)->middleware();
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
     * @param  ?list<VisibilityClass>  $namingPerson  Today's mark of an operation about its path's person.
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
        ?array $namingPerson = null,
    ): string {
        return PermissionRoute::declare(PermissionRoute::PART_OF, [PermissionRoute::RECORD => [$record]],
            $alsoFor, $onlyFor, $alsoForEach, $onlyForEach, $inGoodStanding, $ownRecords, $eachRecord, $namingPerson)->middleware();
    }

    /**
     * The declaration of a preview that is a read: whatever the operation it names asks. The rest is named as
     * {@see self::byPath()} names it.
     *
     * @param  string  $operationId  The id of the operation previewed, such as `retireArea`.
     * @param  ?list<Relationship|BuiltInHolder>  $alsoFor  Built in as well, for any one of these.
     * @param  ?list<Relationship|BuiltInHolder>  $onlyFor  Built in alone, for any one of these.
     * @param  ?array<string, Relationship>  $alsoForEach  Built in as well, for the relationship to each path parameter's record.
     * @param  ?array<string, Relationship>  $onlyForEach  Built in alone, for the relationship to each path parameter's record.
     * @param  bool  $inGoodStanding  Whether good standing gives the every-record key, beside a role.
     * @param  bool  $ownRecords  Today's mark of an operation on the caller's own records alone.
     * @param  bool  $eachRecord  Today's mark of an operation whose own code asks each record.
     * @param  ?list<VisibilityClass>  $namingPerson  Today's mark of an operation about its path's person.
     */
    public static function preview(
        string $operationId,
        ?array $alsoFor = null,
        ?array $onlyFor = null,
        ?array $alsoForEach = null,
        ?array $onlyForEach = null,
        bool $inGoodStanding = false,
        bool $ownRecords = false,
        bool $eachRecord = false,
        ?array $namingPerson = null,
    ): string {
        return PermissionRoute::declare(PermissionRoute::PREVIEW, [PermissionRoute::OPERATION => [$operationId]],
            $alsoFor, $onlyFor, $alsoForEach, $onlyForEach, $inGoodStanding, $ownRecords, $eachRecord, $namingPerson)->middleware();
    }

    /**
     * The declaration of an operation that asks All permissions, with today's marks beside it, named.
     *
     * @param  bool  $ownRecords  Today's mark of an operation on the caller's own records alone.
     * @param  bool  $eachRecord  Today's mark of an operation whose own code asks each record.
     * @param  ?list<VisibilityClass>  $namingPerson  Today's mark of an operation about its path's person.
     */
    public static function allPermissions(bool $ownRecords = false, bool $eachRecord = false, ?array $namingPerson = null): string
    {
        return PermissionRoute::declare(PermissionRoute::ALL_PERMISSIONS, ownRecords: $ownRecords, eachRecord: $eachRecord, namingPerson: $namingPerson)->middleware();
    }

    /**
     * The declaration of the permission a route requires.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function using(Permission $permission): string
    {
        return self::class.':'.$permission->value;
    }

    /**
     * The declaration of the permission a route requires, for an operation whose path names no record
     * because it acts only on the caller's own: the token in use, the caller's own sign-in session.
     *
     * @param  Permission  $permission  The permission, one a relationship of {@see self::OWN_RECORD_RELATIONSHIPS} gives.
     */
    public static function ownRecords(Permission $permission): string
    {
        return self::class.':'.$permission->value.','.self::OWN_RECORDS;
    }

    /**
     * The declaration of the permission a route requires, for an operation about the person its path
     * names whose answer is not that person's record, given only to a caller who may see that person's
     * name (R129), or, where it names them, the classes of that person's fields the operation lists or
     * acts on, so that its list and its act reach the same people.
     *
     * @param  Permission  $permission  The permission.
     * @param  VisibilityClass  ...$classes  What the caller must see of the person; their name when none.
     */
    public static function namingPerson(Permission $permission, VisibilityClass ...$classes): string
    {
        return self::class.':'.implode(',', [$permission->value, self::NAMES_PERSON, ...array_map(static fn (VisibilityClass $class): string => $class->value, $classes)]);
    }

    /**
     * The declaration of the permission a route requires, for an operation whose path names no record and
     * whose own code asks the permission function of each record its body names, for a permission a
     * holding may be limited for (PRM-5).
     *
     * @param  Permission  $permission  The permission, one {@see Permission::mayBeLimitedTo()} names a type for.
     */
    public static function eachRecord(Permission $permission): string
    {
        return self::class.':'.$permission->value.','.self::EACH_RECORD;
    }

    /**
     * The declaration of the permission a route requires, for an operation where only a role, or a key's
     * grant, gives it, though a relationship gives it on other operations.
     *
     * @param  Permission  $permission  The permission, one a relationship gives elsewhere.
     */
    public static function byRoleAlone(Permission $permission): string
    {
        return self::class.':'.$permission->value.','.self::BY_ROLE_ALONE;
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
     * @param  string  $permission  The permission's key, `public`, or the word of a form that names no key.
     * @param  string  ...$rest  After a key: `ownRecords` for an operation on the caller's own records alone,
     *                           `namesPerson` and the classes of the person's fields it needs for one about the
     *                           person its path names, or `eachRecord` for one whose own code asks each record,
     *                           each read by the step for records; `byRoleAlone` for one where only a role gives
     *                           the permission, read here. After a form's word: its parts.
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
        $answer = match (true) {
            in_array($permission, PermissionRoute::FORMS, true) => $this->byForm($request, $caller, PermissionRoute::parse([$permission, ...array_values($rest)])),
            ($rest[0] ?? '') === self::BY_ROLE_ALONE => $this->permissions->holdsForEveryRecord($caller, Permission::from($permission)),
            default => $this->permissions->forOperation($caller, Permission::from($permission)),
        };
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

        return $case === null ? StandardRefusals::permissionMissing($key) : $this->permissions->forOperation($caller, $case);
    }
}
