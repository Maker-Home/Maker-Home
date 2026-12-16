<?php

declare(strict_types=1);

namespace App\Http\Requests\Hooks;

use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Support\Api\InputIdNames;
use App\Support\PublicId;
use Illuminate\Validation\Rule;

/**
 * The fields that say which incoming webhooks the log keeps (docs/design.md OPS-13, INT-9, ADM-1): one
 * plugin's calls, or the calls in one state, each if wanted, as the log and a call's place in it both read
 * them. A plugin id that names no plugin keeps nothing.
 */
trait IncomingWebhookListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'pluginId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(IncomingWebhookState::class)],
        ];
    }

    /**
     * Only calls to the plugin of this id; null for every plugin's.
     */
    public function pluginId(): ?string
    {
        $pluginId = $this->validated('pluginId');

        return is_string($pluginId) ? $pluginId : null;
    }

    /**
     * Only calls in this state; null for every state.
     */
    public function state(): ?IncomingWebhookState
    {
        $state = $this->validated('state');

        return is_string($state) ? IncomingWebhookState::from($state) : null;
    }

    /**
     * The record of the plugin the filter names, by its row key: null where no plugin is named, and 0, which
     * keys no record, where the id names no plugin on record.
     *
     * @param  array<int, PublicId>  $plugins  Every plugin on record: its public id by its record's row key.
     */
    public function pluginRecordId(array $plugins): ?int
    {
        $pluginId = $this->pluginId();
        if ($pluginId === null) {
            return null;
        }
        foreach ($plugins as $recordId => $publicId) {
            if ($publicId->value === $pluginId) {
                return $recordId;
            }
        }

        return 0;
    }

    /**
     * The records of the plugins whose calls the log keeps, by their row keys: every plugin on record, or
     * the one the filter names, or none where it names no plugin on record.
     *
     * @param  array<int, PublicId>  $plugins  Every plugin on record: its public id by its record's row key.
     * @return list<int>
     */
    public function listedPlugins(array $plugins): array
    {
        $recordId = $this->pluginRecordId($plugins);

        return $recordId === null ? array_keys($plugins) : [$recordId];
    }
}
