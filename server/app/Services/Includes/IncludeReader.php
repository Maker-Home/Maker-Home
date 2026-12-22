<?php

declare(strict_types=1);

namespace App\Services\Includes;

use App\Contracts\Authorizer;
use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\RequestMemo;
use App\Support\Api\TokenChoice;
use App\Support\Includes\Included;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The one class that gives a record's includes (docs/design.md API-25, R578, R579, PRM-11): a read's
 * controller hands it the caller, the record and the names asked for, and asks no include's permission,
 * scope or reauthentication itself.
 *
 * For every include of the read, in the order of its enum: the one permission function is asked for its
 * permission on the record, by the question that stamps no use of a role (PRM-8): building the answer is no use, and the
 * read's own check stamped the use that matters. Held, it goes on. Held by a role whose powers are not live, it may be given
 * and waits on the second factor. Otherwise it is left out of everything. One held that names a private class
 * of the person ({@see RecordInclude::getVisibilityClass()}) is left out of everything too where the caller is not shown
 * that class, as its list refuses that caller the person; the classes are asked once a call. A person's token that holds
 * none of its scopes, or a narrowed token whose choice does not include reading its permission's area, leaves
 * it out too ({@see TokenChoice}); a key alone consults no scope. It may then be given, and one not
 * named stops there. One that asks a recent reauthentication waits for it where the caller has not given one for
 * the read and the record, which is asked once a call. The rest are given. One that is not for every caller its
 * permission reaches ({@see GrantedToSome}) and answers that this caller is not given it is left out of everything
 * before that, with no fault logged. One whose list is public declares no permission and no scope: the read's own
 * gate decides, and {@see GrantedToSome} where its list refuses some callers in its own code.
 *
 * An include reads and never writes, and that is held: each is asked under a savepoint inside the
 * caller's transaction, which is rolled back whatever it answers. One that throws, or answers a refusal,
 * is left out, logged at error with its name and the class of what went wrong and never its message
 * (LOG-3), while the others answer; it may still be given, so a caller may ask for it again.
 */
final readonly class IncludeReader
{
    /**
     * @param  RecordIncludes  $includes  Every read's includes.
     * @param  Authorizer  $permissions  Whether the caller holds an include's permission for the record.
     * @param  ReauthenticationVerifier  $reauthentications  Whether the caller has given a recent reauthentication.
     * @param  ConnectionResolverInterface  $connections  The connection each include is asked under a savepoint of. Its default connection is asked at each call.
     * @param  LoggerInterface  $log  Where an include's fault is written.
     * @param  RequestMemo  $memo  What the request read before an include, kept through the include's rollback.
     */
    public function __construct(
        private RecordIncludes $includes,
        private Authorizer $permissions,
        private ReauthenticationVerifier $reauthentications,
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
        private RequestMemo $memo,
    ) {}

    /**
     * The includes of a record for a caller.
     *
     * @param  Caller  $caller  Who is calling, already let read the record.
     * @param  object  $record  The record the read answers.
     * @param  PublicId  $recordId  The record's id, as the read's path names it.
     * @param  list<RecordIncludeName>  $named  The includes asked for, each once, all of one read's enum.
     *
     * @throws \LogicException When a name is of no read an include is added for, or an include that names a class
     *                         of a person is of a record that is no person.
     */
    public function read(Caller $caller, object $record, PublicId $recordId, array $named): Included
    {
        $read = $named === [] ? null : $named[0]::read();
        $values = [];
        $includable = [];
        $waiting = [];
        $proven = null;
        $seen = null;
        foreach ($read === null ? [] : $this->includes->of($read) as $include) {
            $name = $include->name();
            // An include whose list is public declares no permission: its read's own gate decides, and no scope is asked.
            $public = $include->permissions() === [];
            $held = $public ? true : $this->held($caller, $include, $record);
            if ($held instanceof Refusal) {
                if ($held->code === RefusalCode::SecondFactorNeeded && TokenChoice::admits($caller, $include->permissions()[0], false, ...$include->scopes())) {
                    $includable[] = $name;
                    if (in_array($name, $named, true)) {
                        $waiting[] = $name;
                    }
                }

                continue;
            }
            if (! $public && ! TokenChoice::admits($caller, $include->permissions()[0], false, ...$include->scopes())) {
                continue;
            }
            $class = $include->getVisibilityClass();
            if ($class !== null) {
                if (! $record instanceof Person) {
                    throw new \LogicException("The include {$name->value} of {$read} names a class of a person, and its record is no person.");
                }
                $seen ??= $this->permissions->visibleClasses($caller, $record->publicId());
                if (! in_array($class, $seen, true)) {
                    continue;
                }
            }
            if ($include instanceof GrantedToSome && ! $include->isGrantedTo($record, $caller)) {
                continue;
            }
            $includable[] = $name;
            if (! in_array($name, $named, true)) {
                continue;
            }
            if ($include->reauthentication() === Reauthentication::Recent) {
                $proven ??= $this->reauthentications->hasReauthentication($caller, Reauthentication::Recent, $read, [$recordId->value]);
                if (! $proven) {
                    $waiting[] = $name;

                    continue;
                }
            }
            $given = $this->given($include, $record, $caller);
            if ($given !== null) {
                $values[(string) $name->value] = $given;
            }
        }

        return new Included($values, $includable, $waiting);
    }

    /**
     * Whether the caller holds an include's permission for the record, asked without stamping a role's use where the
     * permission function can answer so (PRM-8).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  RecordInclude  $include  The include, which declares a permission.
     * @param  object  $record  The record.
     */
    private function held(Caller $caller, RecordInclude $include, object $record): true|Refusal
    {
        return $this->permissions instanceof RecordAuthorization
            ? $this->permissions->checkRecordUnstamped($caller, $include->permissions(), $record)
            : $this->permissions->checkRecord($caller, $include->permissions(), $record);
    }

    /**
     * What an include gives, asked under a savepoint that is rolled back whatever it answers; null where
     * it threw or refused, its fault logged.
     *
     * @param  RecordInclude  $include  The include.
     * @param  object  $record  The record.
     * @param  Caller  $caller  Who is calling.
     */
    private function given(RecordInclude $include, object $record, Caller $caller): ?object
    {
        // The rollback undoes nothing the request read before it, so the facts it kept stand.
        $given = $this->memo->keepingWhatCameBefore(function () use ($include, $record, $caller): object|false {
            $before = $this->connections->connection()->transactionLevel();
            $this->connections->connection()->beginTransaction();
            try {
                $given = $include->resolve($record, $caller);
            } catch (\Throwable $fault) {
                $this->rollBackTo($before);
                $this->log->error('An include failed and is left out', ['include' => $include->name()->value, 'fault' => $fault::class]);

                return false;
            }
            $this->rollBackTo($before);

            return $given;
        });
        if ($given === false) {
            return null;
        }
        if ($given instanceof Refusal) {
            $this->log->error('An include failed and is left out', ['include' => $include->name()->value, 'fault' => Refusal::class.':'.$given->code->value]);

            return null;
        }

        return $given;
    }

    /**
     * Roll back every level above the one the call found, so nothing an include wrote is kept.
     *
     * @param  int  $level  The level of transactions the call found.
     */
    private function rollBackTo(int $level): void
    {
        while ($this->connections->connection()->transactionLevel() > $level) {
            $this->connections->connection()->rollBack();
        }
    }
}
