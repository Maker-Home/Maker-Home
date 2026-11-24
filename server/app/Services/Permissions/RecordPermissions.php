<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\PathPersons;
use App\Contracts\Permissions\RecordReach;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Http\Middleware\CheckRecordPermission;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * The permission for one record a call names, asked of the one permission function as the operation declares
 * it (docs/design.md SEC-10, PRM-15): the one place that judges a record of the path
 * ({@see CheckRecordPermission}) and a record an operation that adds to a collection
 * names by an id of its body, under the name the path parameter had, so both are answered alike. A record that
 * is not the caller's is answered exactly as one that does not exist, and each refusal but an audience's is
 * counted as a security event against the caller (SEC-28).
 */
final readonly class RecordPermissions
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  OperationDeclarations  $operations  Reads the permission the operation declares.
     * @param  RefusedPermissions  $refusals  Counts each refusal as a security event.
     * @param  PathPersons  $persons  Whose a record is, and what powers not live would show.
     * @param  RecordReach  $reach  Through which relationship a record is reached, for an operation built in for a pair.
     * @param  PathRecords  $resolvers  The resolver of each parameter, which resolves an id of the body as it would the path's.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private OperationDeclarations $operations,
        private RefusedPermissions $refusals,
        private PathPersons $persons,
        private RecordReach $reach,
        private PathRecords $resolvers,
    ) {}

    /**
     * The record an id of the body names, resolved under the name the path parameter had and given the path's
     * records, as the path would resolve it, and asked as a record of the path is asked. An id that names
     * nothing, and a record the caller may not reach, are both answered not found. Where the operation is about
     * the person the body names, the caller must also see that person's name, as a path that names a person asks.
     *
     * @param  Request  $request  The call, past the step that resolved its path.
     * @param  string  $parameter  The field's name, which is the name the path parameter had: `guardianPersonId`.
     * @param  string  $id  The id the body sent.
     * @param  bool  $aboutPerson  Whether the operation is about the person the id names, who is given only to a caller who may see their name (R129).
     * @return object The record, or the {@see Refusal} to answer, which the caller tells apart by its class.
     */
    public function fromBody(Request $request, string $parameter, string $id, bool $aboutPerson = false): object
    {
        $caller = Caller::of($request);
        $record = $this->resolvers->resolverFor($parameter)->resolve($id, ResolvedPath::of($request)->records);
        if ($record === null) {
            $this->refusals->refusedPermission($caller->logName());

            return StandardRefusals::notFound();
        }
        $route = $request->route();
        $declared = $route instanceof Route ? $this->operations->read($route) : null;
        if ($declared === null || $declared->permission === null) {
            return $record;
        }

        if ($aboutPerson && ! $declared->namesPathPerson) {
            $declared = $declared->asAboutPerson();
        }

        return $this->refusalFor($declared, $caller, $parameter, $record) ?? $record;
    }

    /**
     * The refusal for one record the call names, counted, or null where the caller reaches it.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations, which declare a permission.
     * @param  Caller  $caller  Who is calling.
     * @param  string  $parameter  The path parameter, or the body's field, that named the record.
     * @param  object  $record  The record.
     */
    public function refusalFor(OperationDeclaration $declared, Caller $caller, string $parameter, object $record): ?Refusal
    {
        // A person named beside an operation whose own code asks each record is asked only for their name.
        $answer = $declared->asksEachRecord && $record instanceof Person ? true : $this->answerFor($declared, $caller, $parameter, $record);
        if ($declared->namesPathPerson) {
            $answer = $this->asAboutPerson($declared, $caller, $record, $answer);
        }
        if ($answer === true) {
            return null;
        }
        // A record for a set of people hides nothing: the refusal names its set (R168).
        if ($answer->code !== RefusalCode::AudienceExcludes) {
            $this->refusals->refusedPermission($caller->logName());
        }

        return $answer;
    }

    /**
     * The permission function's answer for one record, by the operation's every-record key and its mine twin,
     * either one answering. Where the operation is built in for a caller who stands in a relationship to each
     * path parameter's record at once (`forEach`), its mine key answers for this record only through the
     * relationship named for this parameter: a yes by any other is answered as a record that is not there.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations.
     * @param  Caller  $caller  Who is calling.
     * @param  string  $parameter  The parameter that named the record.
     * @param  object  $record  The record.
     */
    private function answerFor(OperationDeclaration $declared, Caller $caller, string $parameter, object $record): true|Refusal
    {
        $answer = $this->permissions->forRecord($caller, $declared->permissions(), $record);
        $named = Relationship::tryFrom($declared->builtInForEach[$parameter] ?? '');
        if ($answer !== true || $named === null) {
            return $answer;
        }
        $mine = $declared->builtInAlone ? $declared->permission : $declared->minePermission();
        if ($mine === null || (! $declared->builtInAlone && $declared->permission !== null && $this->reach->forRecordUnstamped($caller, $declared->permission, $record) === true)) {
            return $answer;
        }

        return in_array($named, $this->reach->reachedThrough($caller, $mine, $record), true) ? $answer : StandardRefusals::notFound();
    }

    /**
     * The answer for a record of an operation about the person it names: not found where the caller could not
     * be given what the answer needs of the record's person, whether the record was reached or the second
     * factor is needed.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations.
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     * @param  true|Refusal  $answer  The permission function's answer for the record.
     */
    private function asAboutPerson(OperationDeclaration $declared, Caller $caller, object $record, true|Refusal $answer): true|Refusal
    {
        $lapsed = $answer instanceof Refusal && $answer->code === RefusalCode::SecondFactorNeeded;
        if ($answer !== true && ! $lapsed) {
            return $answer;
        }
        $person = $this->persons->personOf($record);
        // A class's roster names each person on it to its instructors (EVT-11), whose names no role need show.
        if ($person === null || ($declared->permission !== null && $this->persons->teachesClassOf($caller, $declared->permission, $record))) {
            return $answer;
        }
        // The person a record is billed to sees it as their own, whether or not they are related to its person.
        $payer = $this->persons->payerOf($record);
        $seenAs = $payer !== null && $caller->personId !== null && $payer->equals($caller->personId) ? $payer : $person;
        $seen = $lapsed ? $this->persons->visibleClassesWithPowersLive($caller, $seenAs) : $this->permissions->visibleClasses($caller, $seenAs);
        foreach ($declared->pathPersonClasses as $needed) {
            if (! in_array($needed, $seen, true)) {
                return StandardRefusals::notFound();
            }
        }

        return $answer;
    }
}
