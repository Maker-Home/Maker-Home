<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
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
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
    ) {}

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
     * @param  string  $permission  The permission's key, or `public`.
     * @param  string  $reach  `ownRecords` for an operation on the caller's own records alone,
     *                         `namesPerson` for one about the person its path names, or `eachRecord` for
     *                         one whose own code asks each record, each read by the step for records;
     *                         `byRoleAlone` for one where only a role gives the permission, read here.
     * @param  string  ...$classes  For `namesPerson`, the classes of the person's fields it needs, which the
     *                              step for records reads.
     */
    public function handle(Request $request, Closure $next, string $permission, string $reach = '', string ...$classes): Response
    {
        if ($permission === self::PUBLIC) {
            return $next($request);
        }
        $caller = Caller::of($request);
        if ($caller->isNobody()) {
            return new RefusalResponse(StandardRefusals::noCredential());
        }
        $answer = $reach === self::BY_ROLE_ALONE
            ? $this->permissions->holdsForEveryRecord($caller, Permission::from($permission))
            : $this->permissions->forOperation($caller, Permission::from($permission));
        if ($answer instanceof Refusal) {
            $this->refusals->refusedPermission($caller->logName());

            return new RefusalResponse($answer);
        }

        return $next($request);
    }
}
