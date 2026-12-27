<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;
use App\Support\Integrations\PluginSectionInPath;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\GrantsEachKey;
use Tests\Support\Permissions\GrantsOneKey;

/**
 * The permission function for the integrations and incoming webhooks tests: the test says which permissions a person
 * holds, and which plugins and stored calls they reach, and anything not said is refused with no field of a person
 * shown.
 */
final class IntegrationsPermissions implements Authorizer, GrantsOneKey
{
    use GrantsEachKey;

    /** @var array<string, list<Permission>> A person's public id to what they hold. */
    private array $granted = [];

    /** @var array<string, list<string>> A person's public id to the ids of the records they reach. */
    private array $authorized = [];

    /**
     * Give a person a permission.
     *
     * @param  PublicId  $personId  The person.
     * @param  Permission  $permission  The permission.
     */
    public function grant(PublicId $personId, Permission $permission): void
    {
        $this->granted[$personId->value][] = $permission;
    }

    /**
     * Let a person reach a plugin or a stored call.
     *
     * @param  PublicId  $personId  The person.
     * @param  PublicId  $recordId  The record's id.
     */
    public function authorize(PublicId $personId, PublicId $recordId): void
    {
        $this->authorized[$personId->value][] = $recordId->value;
    }

    /**
     * Whether the caller holds the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->granted[$caller->personId->value ?? ''] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * The record question, as the permission function answers it: yes, or the refusal at the records.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->isAuthorized($caller, $permission, $record) ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Whether the caller reaches the record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    private function isAuthorized(Caller $caller, Permission $permission, object $record): bool
    {
        $id = match (true) {
            $record instanceof InstalledPlugin, $record instanceof MissingPlugin => $record->id->value,
            $record instanceof PluginSectionInPath => $record->plugin->id->value,
            $record instanceof IncomingWebhookRow => $record->publicId->value,
            $record instanceof AccountingPostingRow => $record->publicId,
            $record instanceof Person => $record->public_id,
            default => null,
        };

        return $id !== null && in_array($id, $this->authorized[$caller->personId->value ?? ''] ?? [], true);
    }

    /**
     * The every-record question, as the permission function answers it: yes, or the permission is missing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->isGrantedEverywhere($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller was given the permission, as this fake gives every permission it holds.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function isGrantedEverywhere(Caller $caller, Permission $permission): bool
    {
        return $this->checkOperation($caller, $permission) === true;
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
