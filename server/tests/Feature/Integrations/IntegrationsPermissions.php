<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The permission function for the integrations and incoming webhooks tests: the test says which
 * permissions a person holds, and which plugins and stored calls they reach. Anything not said is
 * refused, and no field of a person is shown.
 */
final class IntegrationsPermissions implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /** @var array<string, list<Permission>> A person's public id to what they hold. */
    private array $held = [];

    /** @var array<string, list<string>> A person's public id to the ids of the records they reach. */
    private array $reached = [];

    /**
     * Give a person a permission.
     *
     * @param  PublicId  $personId  The person.
     * @param  Permission  $permission  The permission.
     */
    public function hold(PublicId $personId, Permission $permission): void
    {
        $this->held[$personId->value][] = $permission;
    }

    /**
     * Let a person reach a plugin or a stored call.
     *
     * @param  PublicId  $personId  The person.
     * @param  PublicId  $recordId  The record's id.
     */
    public function reach(PublicId $personId, PublicId $recordId): void
    {
        $this->reached[$personId->value][] = $recordId->value;
    }

    /**
     * Whether the caller holds the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->held[$caller->personId->value ?? ''] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * The record question, as the permission function answers it: yes, or the refusal at the records.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->reaches($caller, $permission, $record) ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Whether the caller reaches the record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    private function reaches(Caller $caller, Permission $permission, object $record): bool
    {
        $id = match (true) {
            $record instanceof InstalledPlugin, $record instanceof MissingPlugin => $record->id->value,
            $record instanceof IncomingWebhookRow => $record->publicId->value,
            $record instanceof AccountingPostingRow => $record->publicId,
            $record instanceof Person => $record->public_id,
            default => null,
        };

        return $id !== null && in_array($id, $this->reached[$caller->personId->value ?? ''] ?? [], true);
    }

    /**
     * The every-record question, as the permission function answers it: yes, or the permission is missing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->holdsEverywhere($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller was given the permission, as this fake gives every permission it holds.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function holdsEverywhere(Caller $caller, Permission $permission): bool
    {
        return $this->forOperation($caller, $permission) === true;
    }

    /**
     * No field of a person is shown.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return [];
    }
}
