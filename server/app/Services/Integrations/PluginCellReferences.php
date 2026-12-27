<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginRecordReference;
use App\Contracts\Referable;
use App\Enums\Integrations\PluginReferenceType;
use App\Http\Resources\Reference;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRules;

/**
 * The records the cells of a plugin's tables name (INT-6): for each type, the ids named are read in one
 * statement of that type's model, and each record found is a reference to it. An id of no record is left
 * out. A mention of a person is cut by the answer writer, as in every answer (SEC-10).
 */
final readonly class PluginCellReferences
{
    /** @param  SessionRules  $sessions  A session's title. */
    public function __construct(private SessionRules $sessions) {}

    /**
     * The references to the records named, by type and id.
     *
     * @param  list<PluginRecordReference>  $named  The records the cells name.
     * @return array<string, array<string, Reference>> By the type's word, then by id.
     */
    public function read(array $named): array
    {
        $ids = [];
        foreach ($named as $reference) {
            $ids[$reference->recordType->value][$reference->id] = $reference->id;
        }
        $found = [];
        foreach ($ids as $type => $wanted) {
            $recordType = PluginReferenceType::from($type);
            $model = $recordType->model();
            $records = array_values($model::query()->whereIn('public_id', array_values($wanted))->get()->all());
            $found[$type] = $recordType === PluginReferenceType::Session ? $this->sessionReferences($records) : self::references($records);
        }

        return $found;
    }

    /**
     * References to records that name themselves.
     *
     * @param  list<object>  $records  The records.
     * @return array<string, Reference> By id.
     */
    private static function references(array $records): array
    {
        $references = [];
        foreach ($records as $record) {
            if ($record instanceof Referable) {
                $references[$record->referenceId()->value] = Reference::of($record);
            }
        }

        return $references;
    }

    /**
     * References to sessions, each by its title.
     *
     * @param  list<object>  $records  The sessions.
     * @return array<string, Reference> By id.
     */
    private function sessionReferences(array $records): array
    {
        $sessions = array_values(array_filter($records, static fn (object $record): bool => $record instanceof Session));
        $rules = $this->sessions->of($sessions);
        $references = [];
        foreach ($sessions as $session) {
            $references[$session->publicId()->value] = Reference::byId($session->publicId(), $rules[$session->id]->title);
        }

        return $references;
    }
}
