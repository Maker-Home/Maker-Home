<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CatalogueEntryInPath;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\PathPersons;
use App\Contracts\Permissions\RecordReach;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\ReadByOperationInPath;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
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
     * @param  PathPersons  $persons  Whose a path's record is, and what powers not live would show.
     * @param  RecordReach  $reach  Through which relationship a record is reached, for an operation built in for a pair.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private OperationDeclarations $operations,
        private RefusedPermissions $refusals,
        private PathPersons $persons,
        private RecordReach $reach,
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

                    return new RefusalResponse($everyRecord);
                }
            }
            foreach ($records as $parameter => $record) {
                // A person named beside an operation whose own code asks each record is asked only for their name.
                $answer = $declared->asksEachRecord && $record instanceof Person ? true : $this->answerFor($declared, $caller, (string) $parameter, $record);
                if ($declared->namesPathPerson) {
                    $answer = $this->asAboutPerson($declared, $caller, $record, $answer);
                }
                if ($answer !== true) {
                    // A record for a set of people hides nothing: the refusal names its set (R168).
                    if ($answer->code !== RefusalCode::AudienceExcludes) {
                        $this->refusals->refusedPermission($caller->logName());
                    }

                    return new RefusalResponse($answer);
                }
            }
        }

        return $next($request);
    }

    /**
     * The permission function's answer for one record of the path, by the operation's every-record key and its
     * mine twin, either one answering. Where the operation is built in for a caller who stands in a relationship
     * to each path parameter's record at once (`forEach`), its mine key answers for this record only through the
     * relationship named for this parameter: a yes by any other is answered as a record that is not there.
     *
     * @param  OperationDeclaration  $declared  The operation's declarations.
     * @param  Caller  $caller  Who is calling.
     * @param  string  $parameter  The path parameter that named the record.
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
     * The answer for a record of an operation about the person its path names: not found where the
     * caller could not be given what the answer needs of the record's person, whether the record was
     * reached or the second factor is needed.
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
