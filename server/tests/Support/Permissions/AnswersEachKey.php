<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Enums\Catalogue\Permission;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The two questions of a test's permission function that an operation asks with one key or with an every-record
 * key and its mine twin (docs/design.md PRM-1): each key is answered in turn, as the test's function answers one,
 * the first yes stands and no key after it is asked, and where none is yes the first key's refusal stands. The
 * class answers one key by {@see AnswersOneKey}.
 *
 * @phpstan-require-implements AnswersOneKey
 */
trait AnswersEachKey
{
    /**
     * Whether the caller may use an operation that asks these keys: the first yes, or the first key's refusal.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  ...$permissions  One key, or the every-record key first and its mine twin.
     *
     * @throws \LogicException When no key is asked, which no operation does.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission ...$permissions): true|Refusal
    {
        return $this->firstYes($caller, array_values($permissions), null);
    }

    /**
     * Whether the caller holds these keys for one record: the first yes, or the first key's refusal.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  One key, or the every-record key first and its mine twin.
     * @param  object  $record  The record the path named.
     *
     * @throws \LogicException When no key is asked, which no operation does.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        return $this->firstYes($caller, is_array($permission) ? $permission : [$permission], $record);
    }

    /**
     * The first yes among the keys' answers, each asked in turn and none after a yes; else the first refusal.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Permission>  $permissions  The keys, in the order asked.
     * @param  ?object  $record  The record the path named; null for the operation's question.
     *
     * @throws \LogicException When no key is asked.
     */
    private function firstYes(Caller $caller, array $permissions, ?object $record): true|Refusal
    {
        $refused = null;
        foreach ($permissions as $permission) {
            $given = $record === null ? $this->operationAnswer($caller, $permission) : $this->recordAnswer($caller, $permission, $record);
            if ($given === true) {
                return true;
            }
            $refused ??= $given;
        }

        return $refused ?? throw new \LogicException('An operation asks at least one permission.');
    }
}
