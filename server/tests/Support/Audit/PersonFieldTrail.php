<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\ActorContext;
use App\Contracts\AuditReadAllowance;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditReader;
use App\Support\Api\PageRequest;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The checks of a sensitive field of a person in the audit trail (docs/design.md AUD-7, AUD-8, AUD-9,
 * R159), for a test of the part that writes the record: the value of each field the record was made with
 * is kept apart from its entry and is not in it, it is read by a caller who may see the field's
 * visibility class on that person and by nobody else, and removing the record's kept-apart values
 * removes it, the entry staying.
 *
 * @phpstan-require-extends TestCase
 */
trait PersonFieldTrail
{
    /**
     * Check the fields of the entry that made a record.
     *
     * @param  string  $recordType  The type of record, as the trail names it.
     * @param  string  $recordId  The record's public id.
     * @param  string  $personId  The public id of the person the fields are of.
     * @param  array<string, array{0: string|int, 1: ?VisibilityClass}>  $fields  Each field, as the trail names it, with the value the record was made with and the class whoever may see it holds; null for a field shown to nobody.
     */
    protected function assertPersonFieldsKeptApart(string $recordType, string $recordId, string $personId, array $fields): void
    {
        $values = array_map(static fn (array $field): string|int => $field[0], $fields);
        $made = DB::table('audit_entries')->where('record_type', $recordType)->where('record_public_id', $recordId)->where('action', 'created')->sole();
        /** @var list<array<string, mixed>> $changes */
        $changes = json_decode((string) $made->changes, true, flags: JSON_THROW_ON_ERROR);
        $byField = array_column($changes, null, 'field');
        foreach (array_keys($values) as $field) {
            $this->assertArrayHasKey($field, $byField, "The entry that made the record names {$field}.");
            $this->assertSame('sensitive', $byField[$field]['auditClass'] ?? null, $field);
            $this->assertArrayNotHasKey('after', $byField[$field], "{$field}'s value is not in the entry.");
            $this->assertArrayNotHasKey('before', $byField[$field], $field);
            $this->assertIsString($byField[$field]['valueId'] ?? null, "{$field}'s value is kept apart under a key of its own.");
            $this->assertSame($field, DB::table('audit_sensitive_values')->where('public_id', $byField[$field]['valueId'])->value('field'));
        }

        foreach ($fields as $field => [$value, $class]) {
            $seen = $this->madeFields($recordType, $recordId, $this->allowing($personId, $class));
            $unseen = $this->madeFields($recordType, $recordId, $this->allowingAllBut($class));
            if ($class === null) {
                $this->assertFalse($seen[$field]->shown, "{$field} is shown to nobody.");
            } else {
                $this->assertTrue($seen[$field]->shown, "{$field} is read by whoever may see it on the person.");
                $this->assertSame($value, $seen[$field]->after, $field);
            }
            $this->assertFalse($unseen[$field]->shown, "{$field} is not read by a caller who may not see it.");
            $this->assertNull($unseen[$field]->after, $field);
        }

        $kept = DB::table('audit_sensitive_values')->where('record_type', $recordType)->where('record_public_id', $recordId)->count();
        $removed = $this->app->make(ActorContext::class)->actingAs(
            FakeActorContext::person(),
            fn (): int => DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues($recordType, $recordId)),
        );

        $this->assertGreaterThanOrEqual(count($values), $removed);
        $this->assertSame($kept, $removed);
        $this->assertSame(0, DB::table('audit_sensitive_values')->where('record_type', $recordType)->where('record_public_id', $recordId)->count());
        $after = $this->madeFields($recordType, $recordId, new FixedAuditReadAllowance(true));
        foreach (array_keys($values) as $field) {
            $this->assertFalse($after[$field]->shown, "{$field} is gone once removed, and its entry stays.");
        }
    }

    /**
     * The changes of the entry that made a record, as a caller reads them, by field.
     *
     * @param  string  $recordType  The type of record.
     * @param  string  $recordId  The record's public id.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @return array<string, AuditFieldChange>
     */
    private function madeFields(string $recordType, string $recordId, AuditReadAllowance $allowance): array
    {
        $page = $this->app->make(AuditReader::class)->read(AuditFilter::forRecord($recordType, $recordId), $allowance, new PageRequest(null, 200));
        $this->assertInstanceOf(AuditPage::class, $page);
        $entries = $page->entries;
        $made = end($entries);
        $this->assertNotFalse($made);
        $fields = [];
        foreach ($made->changes as $change) {
            $fields[$change->field] = $change;
        }

        return $fields;
    }

    /**
     * A caller who may see one class on one person and nothing else; nothing at all for no class.
     *
     * @param  string  $personId  The person.
     * @param  ?VisibilityClass  $class  The class; null for a caller who may see every class on everyone.
     */
    private function allowing(string $personId, ?VisibilityClass $class): AuditReadAllowance
    {
        if ($class === null) {
            return new FixedAuditReadAllowance(true);
        }

        return new readonly class($personId, $class) implements AuditReadAllowance
        {
            /**
             * @param  string  $personId  The one person.
             * @param  VisibilityClass  $class  The one class.
             */
            public function __construct(private string $personId, private VisibilityClass $class) {}

            /**
             * Only that class on that person.
             *
             * @param  string  $personId  The person.
             * @param  VisibilityClass  $class  The class.
             */
            #[\Override]
            public function canSee(string $personId, VisibilityClass $class): bool
            {
                return $personId === $this->personId && $class === $this->class;
            }
        };
    }

    /**
     * A caller who may see every class on everyone but one; nothing at all where no class reads the fields.
     *
     * @param  ?VisibilityClass  $class  The class held back.
     */
    private function allowingAllBut(?VisibilityClass $class): AuditReadAllowance
    {
        if ($class === null) {
            return new FixedAuditReadAllowance(false);
        }

        return new readonly class($class) implements AuditReadAllowance
        {
            /**
             * @param  VisibilityClass  $class  The class held back.
             */
            public function __construct(private VisibilityClass $class) {}

            /**
             * Every class but that one.
             *
             * @param  string  $personId  The person.
             * @param  VisibilityClass  $class  The class.
             */
            #[\Override]
            public function canSee(string $personId, VisibilityClass $class): bool
            {
                return $class !== $this->class;
            }
        };
    }
}
