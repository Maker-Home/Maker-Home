<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\PathRecordResolver;
use App\Contracts\Permissions\PathPersonIds;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\ResolvePathRecords;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\ResolvedPath;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Contract\JudgedAsPath;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * The permission for one record a call names, asked of the one permission function as the operation declares
 * it (docs/design.md SEC-10, PRM-15): the one place that judges a record of the path ({@see ResolvePathRecords})
 * and a record an operation names by an id of its body, under the name the path parameter had, so both are
 * answered alike, and the one place that works out what a caller who is refused at the records is told.
 *
 * A caller who is not permitted is refused whether or not the record exists, with the one refusal at the
 * records ({@see StandardRefusals::recordRefused()}), whose key is worked out from what the operation declares
 * and what the caller holds, never from a record ({@see self::refusalKey()}): so a record not theirs and an id of
 * none are answered with bodies equal but for the request id. Not found is answered only to a caller permitted
 * to be told it ({@see self::missing()}). Each refusal but an audience's is counted as a security event against
 * the caller (SEC-28).
 *
 * A site that judges a record in its own code calls one of three methods. Where its condition asks the permission
 * function (a key, a visibility class, a relationship, a limit, an audience) or the shown state of a public record
 * that a key lifts, it answers {@see self::notPermitted()} with the key or the class it asked, or, for the record
 * of a path parameter the caller reached, {@see self::notPermittedAt()}, which answers as an id of none is
 * answered. Where its condition compares the caller itself (its person, key, client or hardware) with the
 * record's owner, it answers {@see self::asMissing()}, which is what an id of none is answered that caller. A
 * secret looked up by its value, and a condition that reads only the record, stay not found.
 */
final readonly class RecordPermissions
{
    /**
     * @param  Authorizer  $permissions  The permission function.
     * @param  OperationDeclarations  $operations  Reads the permission the operation declares.
     * @param  RefusedPermissions  $refusals  Counts each refusal as a security event.
     * @param  PathPersonIds  $persons  Whose a record is, and who teaches it.
     * @param  RecordAuthorization  $authorization  Through which relationship a record is reached, for an operation built in for a pair, and what the caller holds for every record.
     * @param  PathRecords  $resolvers  The resolver of each parameter, which resolves an id of the body as it would the path's.
     * @param  PersonReads  $people  Whether the caller may address a person: the one check of a person a call names.
     */
    public function __construct(
        private Authorizer $permissions,
        private OperationDeclarations $operations,
        private RefusedPermissions $refusals,
        private PathPersonIds $persons,
        private RecordAuthorization $authorization,
        private PathRecords $resolvers,
        private PersonReads $people,
    ) {}

    /**
     * Whether the caller may be given a record an id of the input names, which the step that resolves the
     * input's ids has found, for an operation that declares it judged as a record of its path is judged
     * ({@see JudgedAsPath}): asked as a record of the path is asked, under the name
     * of the parameter whose resolver found it. Where the operation is about the person the input names, the
     * caller must also reach that person, as a path that names a person asks. Null where they may; otherwise
     * the refusal, which the step answers as it answers an id of none, so the two are alike.
     *
     * @param  Request  $request  The call, past the step that resolved its path.
     * @param  string  $parameter  The name of the parameter whose resolver found it: `personId`.
     * @param  object  $record  The record.
     * @param  bool  $aboutPerson  Whether the operation is about the person the id names (R129).
     */
    public function refusalForInput(Request $request, string $parameter, object $record, bool $aboutPerson = false): ?Refusal
    {
        $route = $request->route();
        $declared = $route instanceof Route ? $this->operations->read($route) : null;
        if ($declared === null || $declared->permission === null) {
            return null;
        }
        if ($aboutPerson && ! $declared->namesPathPerson) {
            $declared = $declared->asAboutPerson();
        }

        return $this->judged($declared, Caller::of($request), $parameter, $record);
    }

    /**
     * Whether the caller may address a person the input names, which the step that resolves the input's ids has
     * found: as a path that names a person asks, by the one check of a person ({@see PersonReads}), a class's
     * instructor reaching each person on its roster by the operation's permission (EVT-11).
     *
     * @param  Request  $request  The call, past the step that resolved its path.
     * @param  Person  $person  The person.
     */
    public function isAuthorizedForInputPerson(Request $request, Person $person): bool
    {
        $caller = Caller::of($request);
        $route = $request->route();
        $permission = $route instanceof Route ? $this->operations->read($route)->permission : null;

        return $this->people->isAuthorized($caller, $person) || ($permission !== null && $this->persons->isInstructorOf($caller, $permission, $person));
    }

    /**
     * The refusal for one record of the path, counted at once, or null where the caller reaches it: the step that
     * resolves the path calls it before the operation's transaction begins.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations, which declare a permission.
     * @param  Caller  $caller  Who is calling.
     * @param  string  $parameter  The path parameter that named the record.
     * @param  object  $record  The record.
     */
    public function refusalFor(OperationDeclaration $declared, Caller $caller, string $parameter, object $record): ?Refusal
    {
        $refusal = $this->judged($declared, $caller, $parameter, $record);
        // A record for a set of people hides nothing: the refusal names its set (R168).
        if ($refusal !== null && $refusal->code !== RefusalCode::AudienceExcludes) {
            $this->refusals->countPermissionRefusal($caller->logName());
        }

        return $refusal;
    }

    /**
     * The refusal for one record a call names, not counted, or null where the caller reaches it.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations, which declare a permission.
     * @param  Caller  $caller  Who is calling.
     * @param  string  $parameter  The path parameter, or the body's field, that named the record.
     * @param  object  $record  The record.
     */
    private function judged(OperationDeclaration $declared, Caller $caller, string $parameter, object $record): ?Refusal
    {
        // A person named beside an operation whose own code asks each record is asked only for their name.
        $result = $declared->asksEachRecord && $record instanceof Person ? true : $this->checkRecordParameter($declared, $caller, $parameter, $record);
        if ($declared->namesPathPerson) {
            $result = $this->asAboutPerson($declared, $caller, $record, $result);
        }

        return $result === true ? null : $result;
    }

    /**
     * What an id that names nothing is answered, by the step that resolves the path and for an id of the body, in
     * this order. Not found where the operation is public or acts on the caller's own records alone, and where the
     * parameter is a part of a record before it ({@see PathRecordResolver::parentParameter()}), which was
     * judged as it was resolved: the caller reached the parent. Otherwise the caller is asked for every record,
     * stamping nothing as used: the every-record key, and, on an operation about its path's person, each class of
     * that person it needs, by the key that shows the class for every person. The first not held refuses: the
     * second factor where the caller's roles would give it, as {@see Authorizer::checkAllRecords()} words
     * it, otherwise the refusal at the records naming it. All held: not found. An operation built in alone has
     * no every-record key, and its mine key, which no caller holds for every record, is named. One whose own code
     * asks each record is asked its key as well, since a caller who does not hold it for every record is refused
     * by that code for a record that exists. A narrowed personal token whose choice gives nothing of the area of
     * the operation's key, which the step for scopes let through by the admin work its route declares, is refused
     * as the operation's own code refuses it for a record that exists, before any key is asked: a token holds for
     * every record only what its choice gives.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations.
     * @param  Caller  $caller  Who is calling.
     * @param  string  $parameter  The path parameter, or the body's field, whose id names nothing.
     * @param  array<string, object>  $recordsBefore  The records of the parameters before it, by name.
     */
    public function missing(OperationDeclaration $declared, Caller $caller, string $parameter, array $recordsBefore): Refusal
    {
        if ($declared->isPublic() || $declared->ownRecordsOnly) {
            return StandardRefusals::notFound();
        }
        $parent = $this->resolvers->has($parameter) ? $this->resolvers->resolverFor($parameter)->parentParameter() : null;
        if ($parent !== null && isset($recordsBefore[$parent])) {
            return StandardRefusals::notFound();
        }
        if ($declared->permission === null) {
            return StandardRefusals::recordRefused((string) $declared->permissionKey);
        }
        if (TokenChoice::areaRefusal($caller, $declared->permission) !== null) {
            return TokenChoice::refusal($caller, $declared->permission, $declared->method !== 'GET') ?? StandardRefusals::scopeExcludes();
        }

        // On an operation whose path names a person, an id of none in any of its path's parameters is answered
        // as a person the caller may not address, so no record before the person tells of them.
        $person = $declared->namesPathPerson && str_contains($declared->path, '{'.OperationDeclarations::PERSON_PARAMETER.'}');

        return $this->refusedAt($declared, $caller, $declared->namesPathPerson ? $declared->pathPersonClasses : [], $person) ?? StandardRefusals::notFound();
    }

    /**
     * The key the refusal at the records names for an operation and a caller, worked out from the declaration and
     * what the caller holds, never from a record, so a record not reached and an id of none name the same key. The
     * first not held for every record ({@see RecordAuthorization::checkAllRecordsUnstamped()}), the second factor
     * counting as not held: the key the operation asks (the mine key where it is built in alone, which no caller
     * holds for every record), then the key that shows each class of the given classes for every person, in their
     * order ({@see VisibilityClass::getVisibilityPermission()}). Where the caller holds them all, the key the operation asks,
     * which no refusal of its own then names, since the caller is not refused at the records.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations, which declare a permission.
     * @param  Caller  $caller  Who is calling.
     * @param  list<VisibilityClass>  $classes  The classes of a person needed: the operation's `pathPersonClasses`,
     *                                          or what a record tells of a person.
     * @param  bool  $person  Whether the call addresses a person, so the key that reads every person is asked after the classes.
     *
     * @throws \LogicException When the operation declares no permission of the catalogue.
     */
    public function refusalKey(OperationDeclaration $declared, Caller $caller, array $classes, bool $person = false): Permission
    {
        $permission = $declared->permission ?? throw new \LogicException("The operation {$declared->operationId} asks no permission of the catalogue, so nothing refuses at its records.");
        $first = self::findFirstNotGranted($declared->permissions(), $classes, fn (Permission $key): true|Refusal => $this->authorization->checkAllRecordsUnstamped($caller, $key), $person);

        return $first === null ? $permission : $first[0];
    }

    /**
     * The one refusal for a site's own judgement that the caller is not permitted, and for the answer writer,
     * counted as a security event once the operation's transaction has ended, so its rollback does not take the
     * count back ({@see ResponseWithheld}, SEC-28). The site passes the key its condition asked, or the class of a
     * person it asked, which names the key that shows it for every person: never left to be worked out, since the
     * operation's own key may be one the caller holds (PRM-8), and a public operation has none.
     *
     * @param  Request  $request  The call.
     * @param  Permission|VisibilityClass  $asked  The key or the class the site asked.
     */
    public static function notPermitted(Request $request, Permission|VisibilityClass $asked): Refusal
    {
        ResponseWithheld::mark($request);

        return StandardRefusals::recordRefused($asked instanceof VisibilityClass ? $asked->getVisibilityPermission() : $asked);
    }

    /**
     * What an id of none is answered the caller for a parameter ({@see self::missing()}), counted as the step that
     * resolves the path counts an id of none, once the operation's transaction has ended ({@see ResponseWithheld}):
     * for a site whose condition compares the caller itself (its person, key, client or hardware) with the
     * record's owner, so a record that is another caller's own is answered exactly as one that does not exist.
     *
     * @param  Request  $request  The call, past the step that resolved its path.
     * @param  string  $parameter  The path parameter that named the record.
     */
    public function asMissing(Request $request, string $parameter): Refusal
    {
        ResponseWithheld::mark($request);
        $route = $request->route();
        $declared = $route instanceof Route ? $this->operations->read($route) : null;

        return $declared === null ? StandardRefusals::notFound() : $this->missing($declared, Caller::of($request), $parameter, ResolvedPath::of($request)->records);
    }

    /**
     * The refusal for a site's own judgement that the caller may not do what it asks of the record a path
     * parameter names, where the caller reached that record: what an id of none is answered the caller for the
     * parameter ({@see self::asMissing()}), so a record and none are answered with one body, and for a caller told
     * not found for none, who may know the record is there, the refusal at the records naming the key the site
     * asked. Marked and counted as {@see self::asMissing()} is.
     *
     * @param  Request  $request  The call, past the step that resolved its path.
     * @param  string  $parameter  The path parameter that named the record.
     * @param  Permission  $asked  The key the site asked.
     */
    public function notPermittedAt(Request $request, string $parameter, Permission $asked): Refusal
    {
        $missing = $this->asMissing($request, $parameter);

        return $missing->code === RefusalCode::NotFound ? StandardRefusals::recordRefused($asked) : $missing;
    }

    /**
     * The refusal at the records for some keys and, beside them, some classes of a person, worked out from what
     * the caller holds for every record alone: the first of them not held, the keys first, then the key that
     * shows each class for every person. Where that one is not held only because the caller's roles' powers are
     * not live, the second factor, as given; otherwise the one refusal at the records naming it. Null where the
     * caller holds them all. The permission function makes its refusal for a record by it, and this class its
     * own, so the two name the same key.
     *
     * @param  list<Permission>  $keys  The keys asked, the every-record key first.
     * @param  list<VisibilityClass>  $classes  The classes of a person needed.
     * @param  Closure(Permission): (true|Refusal)  $grantedForEveryRecord  Whether the caller holds a key for every record, stamping nothing.
     */
    public static function refusedAtRecords(array $keys, array $classes, Closure $grantedForEveryRecord): ?Refusal
    {
        $first = self::findFirstNotGranted($keys, $classes, $grantedForEveryRecord);
        if ($first === null) {
            return null;
        }

        return $first[1]->code === RefusalCode::SecondFactorNeeded ? $first[1] : StandardRefusals::recordRefused($first[0]);
    }

    /**
     * The first of the keys, then of the keys that show the classes, that the caller does not hold for every
     * record, with the answer that said so; null where every one is held.
     *
     * @param  list<Permission>  $keys  The keys asked.
     * @param  list<VisibilityClass>  $classes  The classes of a person needed.
     * @param  Closure(Permission): (true|Refusal)  $grantedForEveryRecord  Whether the caller holds a key for every record.
     * @param  bool  $person  Whether the key that reads every person ({@see PersonReads::KEYS}) is asked after the classes.
     * @return ?array{0: Permission, 1: Refusal}
     */
    private static function findFirstNotGranted(array $keys, array $classes, Closure $grantedForEveryRecord, bool $person = false): ?array
    {
        $asked = array_slice($keys, 0, 1);
        foreach ([...$asked, ...array_map(static fn (VisibilityClass $class): Permission => $class->getVisibilityPermission(), $classes), ...($person ? [PersonReads::KEYS[0]] : [])] as $key) {
            $held = $grantedForEveryRecord($key);
            if ($held !== true) {
                return [$key, $held];
            }
        }

        return null;
    }

    /**
     * The refusal at the records for this operation and caller, with the classes of a person it needs; null where
     * the caller holds every key and class for every record.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations, which declare a permission.
     * @param  Caller  $caller  Who is calling.
     * @param  list<VisibilityClass>  $classes  The classes of a person needed.
     * @param  bool  $person  Whether the call addresses a person, whom the key that reads every person reaches.
     */
    private function refusedAt(OperationDeclaration $declared, Caller $caller, array $classes, bool $person = false): ?Refusal
    {
        $first = self::findFirstNotGranted($declared->permissions(), $classes, fn (Permission $key): true|Refusal => $this->authorization->checkAllRecordsUnstamped($caller, $key), $person);
        if ($first === null) {
            return null;
        }

        return $first[1]->code === RefusalCode::SecondFactorNeeded ? $first[1] : StandardRefusals::recordRefused($first[0]);
    }

    /**
     * The permission function's answer for one record, by the operation's every-record key and its mine twin,
     * either one answering. Where the operation is built in for a caller who stands in a relationship to each
     * path parameter's record at once (`forEach`), its mine key answers for this record only through the
     * relationship named for this parameter: a yes by any other is refused at the records, as an id of none is.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations.
     * @param  Caller  $caller  Who is calling.
     * @param  string  $parameter  The parameter that named the record.
     * @param  object  $record  The record.
     */
    private function checkRecordParameter(OperationDeclaration $declared, Caller $caller, string $parameter, object $record): true|Refusal
    {
        $result = $this->permissions->checkRecord($caller, $declared->permissions(), $record);
        $named = Relationship::tryFrom($declared->builtInForEach[$parameter] ?? '');
        if ($result !== true || $named === null) {
            return $result;
        }
        $mine = $declared->builtInAlone ? $declared->permission : $declared->minePermission();
        if ($mine === null || (! $declared->builtInAlone && $declared->permission !== null && $this->authorization->checkRecordUnstamped($caller, $declared->permission, $record) === true)) {
            return $result;
        }
        if (in_array($named, $this->authorization->listGrantingRelationships($caller, $mine, $record), true)) {
            return $result;
        }

        return $this->refusedAt($declared, $caller, []) ?? StandardRefusals::recordRefused($this->refusalKey($declared, $caller, []));
    }

    /**
     * The answer for a record of an operation about the person it names, where the record was reached. A person
     * its path names is addressed: the caller must reach them as the list of people does ({@see PersonReads}).
     * A record of a person is read by its own permission, limits and relationships alone, which have answered;
     * only a private class of its person that the operation declares ({@see VisibilityClass}) is asked of it
     * besides. Otherwise the caller is refused at the records, as an id of none is ({@see self::missing()}). A
     * refusal, the second factor among them, stands as given.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations.
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     * @param  true|Refusal  $result  The permission function's answer for the record.
     */
    private function asAboutPerson(OperationDeclaration $declared, Caller $caller, object $record, true|Refusal $result): true|Refusal
    {
        if ($result !== true || ($declared->pathPersonClasses === [] && ! $record instanceof Person)) {
            return $result;
        }
        // A session's roster names each person on it to its instructors (EVT-11), whom no role need show.
        if ($declared->permission !== null && $this->persons->isInstructorOf($caller, $declared->permission, $record)) {
            return $result;
        }
        if ($record instanceof Person && ! $this->people->isAuthorized($caller, $record)) {
            return $this->refusedAt($declared, $caller, $declared->pathPersonClasses, true) ?? StandardRefusals::recordRefused($this->refusalKey($declared, $caller, $declared->pathPersonClasses, true));
        }
        if ($declared->pathPersonClasses === []) {
            return $result;
        }
        $person = $this->persons->getPersonId($record);
        if ($person === null) {
            return $result;
        }
        // The person a record is billed to sees it as their own, whether or not they are related to its person.
        $payer = $this->persons->getPayerId($record);
        $seenAs = $payer !== null && $caller->personId !== null && $payer->equals($caller->personId) ? $payer : $person;
        $seen = $this->permissions->visibleClasses($caller, $seenAs);
        foreach ($declared->pathPersonClasses as $needed) {
            if (! in_array($needed, $seen, true)) {
                return $this->refusedAt($declared, $caller, $declared->pathPersonClasses) ?? StandardRefusals::recordRefused($this->refusalKey($declared, $caller, $declared->pathPersonClasses));
            }
        }

        return $result;
    }
}
