<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntryType;
use App\Http\Resources\Audit\AuditEntry;
use App\Services\Audit\AuditPath;
use App\Support\Audit\AuditEntryView;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeActorContext;

/**
 * The record an entry of the trail names, as the API gives it (docs/design.md AUD-1, OPS-11): a record by
 * its public id, a database migration by its name, and any other record whose id is not a public id is a
 * broken row, which is thrown and never answered.
 */
final class AuditEntryRecordTest extends TestCase
{
    public function test_a_database_migration_is_named_by_its_name_and_any_other_record_by_its_public_id(): void
    {
        $migration = AuditEntry::of($this->entry(AuditPath::DATABASE_MIGRATION, '9999_01_01_000000_a_sample_rename'))->record;
        $setting = AuditEntry::of($this->entry('setting', 'S3tting00000000000001a'))->record;

        $this->assertNull($migration->id);
        $this->assertSame('9999_01_01_000000_a_sample_rename', $migration->name);
        $this->assertSame('S3tting00000000000001a', $setting->id?->value);
        $this->assertNull($setting->name);
    }

    public function test_a_record_of_any_other_type_whose_id_is_not_a_public_id_is_thrown(): void
    {
        $this->expectException(\LogicException::class);

        AuditEntry::of($this->entry('setting', '9999_01_01_000000_a_sample_rename'));
    }

    /**
     * An entry of the trail about one record, made by the system.
     *
     * @param  string  $recordType  The record's type.
     * @param  string  $recordId  Its id as the trail keeps it.
     */
    private function entry(string $recordType, string $recordId): AuditEntryView
    {
        return new AuditEntryView('3ntry000000000000001aa', 1, new \DateTimeImmutable, AuditEntryType::Change, AuditAction::Updated, FakeActorContext::job(), $recordType, $recordId, []);
    }
}
