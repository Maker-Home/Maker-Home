<?php

declare(strict_types=1);

namespace Tests\Support\Documents;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The real permission function, noting each time it is asked about a document for a set of people:
 * for a test that a list of documents asks once for each audience among them and not once for each document.
 * Every answer is the real function's.
 */
final class CountingPermissionAnswer implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /** @var list<string> The audience of each document for a set of people it was asked about, as `set/record`, in turn. */
    public array $audiencesAsked = [];

    /**
     * @param  PermissionAnswer  $inner  The real permission function.
     */
    public function __construct(private readonly PermissionAnswer $inner) {}

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->forOperation($caller, $permission);
    }

    /**
     * The real answer, counted where the record is a document for a set of people.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        if ($record instanceof DocumentForAudience) {
            $this->audiencesAsked[] = $record->audience->key->value.'/'.$record->audience->recordId;
        }

        return $this->inner->forRecord($caller, $permission, $record);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->holdsForEveryRecord($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->inner->visibleClasses($caller, $personId);
    }
}
