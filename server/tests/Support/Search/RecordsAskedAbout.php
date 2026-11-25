<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * A permission function that lets any caller use any operation, keeps the class of each record it is
 * asked about, and answers each such record as it was told: for the test that an entry of a catalogue a
 * path names is passed over, and a record beside it is not.
 */
final class RecordsAskedAbout implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /** @var list<class-string> The class of each record asked about, in order. */
    public array $asked = [];

    /**
     * @param  bool  $reaches  Whether a record asked about is reached, or refused at the records.
     */
    public function __construct(private readonly bool $reaches) {}

    /**
     * Yes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * As told, keeping the record's class.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        $this->asked[] = $record::class;

        return $this->reaches ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Yes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * None.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return [];
    }
}
