<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginRecordReference;
use App\Contracts\Referable;
use App\Enums\Integrations\PluginReferenceType;
use App\Http\Resources\Reference;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipPlans;
use App\Services\Sessions\SessionRules;
use App\Support\Ledger\LedgerReferences;
use Illuminate\Database\Eloquent\Model;

/**
 * The records the cells of a plugin's tables and the lines of an import run name (INT-6, MIG-3): for each type,
 * the ids or row keys named are read in one statement of that type's model, and each record found is a reference
 * to it, named as it stands now: a session by its title, an invoice and a payment by their short reference, a
 * membership by the plan it is on today, and any other by its own name. An id of no record is left out. A
 * mention of a person is cut by the answer writer, as in every answer (SEC-10).
 */
final readonly class PluginCellReferences
{
    /**
     * @param  SessionRules  $sessions  A session's title.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     */
    public function __construct(private SessionRules $sessions, private MembershipPlans $plans) {}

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
            $found[$type] = [];
            foreach ($this->references($recordType, $records) as $reference) {
                $found[$type][$reference->id->value] = $reference;
            }
        }

        return $found;
    }

    /**
     * The references to the records of one type named by their row keys, read in one statement.
     *
     * @param  PluginReferenceType  $type  Their type.
     * @param  list<int>  $keys  Their row keys.
     * @return array<int, Reference> By row key; a key of no record is left out.
     */
    public function byKeys(PluginReferenceType $type, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $model = $type->model();
        $records = array_values($model::query()->whereKey(array_values(array_unique($keys)))->get()->all());
        $references = $this->references($type, $records);
        $byKey = [];
        foreach ($records as $index => $record) {
            if (isset($references[$index])) {
                $key = $record->getKey();
                $byKey[is_numeric($key) ? (int) $key : 0] = $references[$index];
            }
        }

        return $byKey;
    }

    /**
     * The references to records of one type, each named as its type is named.
     *
     * @param  list<Model>  $records  The records.
     * @return array<int, Reference> By the record's place in the list given; a record of another type is left out.
     */
    private function references(PluginReferenceType $type, array $records): array
    {
        return match ($type) {
            PluginReferenceType::Session => $this->sessionReferences($records),
            PluginReferenceType::Invoice, PluginReferenceType::Payment => self::ledgerReferences($records),
            PluginReferenceType::Membership => $this->membershipReferences($records),
            default => self::ownReferences($records),
        };
    }

    /**
     * References to records that name themselves.
     *
     * @param  list<object>  $records  The records.
     * @return array<int, Reference> By place.
     */
    private static function ownReferences(array $records): array
    {
        $references = [];
        foreach ($records as $index => $record) {
            if ($record instanceof Referable) {
                $references[$index] = Reference::of($record);
            }
        }

        return $references;
    }

    /**
     * References to invoices and payments, each by its short reference.
     *
     * @param  list<object>  $records  The invoices or payments.
     * @return array<int, Reference> By place.
     */
    private static function ledgerReferences(array $records): array
    {
        $references = [];
        foreach ($records as $index => $record) {
            if ($record instanceof Invoice || $record instanceof Payment) {
                $references[$index] = Reference::byId($record->publicId(), LedgerReferences::of($record->public_id));
            }
        }

        return $references;
    }

    /**
     * References to memberships, each by the name of the plan it is on today.
     *
     * @param  list<object>  $records  The memberships.
     * @return array<int, Reference> By place.
     */
    private function membershipReferences(array $records): array
    {
        $memberships = array_filter($records, static fn (object $record): bool => $record instanceof Membership);
        $plans = $this->plans->plansNow(array_values($memberships));
        $references = [];
        foreach ($memberships as $index => $membership) {
            if (isset($plans[$membership->id])) {
                $references[$index] = Reference::byId($membership->publicId(), $plans[$membership->id]->name);
            }
        }

        return $references;
    }

    /**
     * References to sessions, each by its title.
     *
     * @param  list<object>  $records  The sessions.
     * @return array<int, Reference> By place.
     */
    private function sessionReferences(array $records): array
    {
        $sessions = array_filter($records, static fn (object $record): bool => $record instanceof Session);
        $rules = $this->sessions->of(array_values($sessions));
        $references = [];
        foreach ($sessions as $index => $session) {
            $references[$index] = Reference::byId($session->publicId(), $rules[$session->id]->title);
        }

        return $references;
    }
}
