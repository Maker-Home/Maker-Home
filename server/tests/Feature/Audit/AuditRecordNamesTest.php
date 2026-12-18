<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Enums\AuditClass;
use App\Services\Audit\AuditRecordNames;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\RecordParent;
use App\Support\PublicIdGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedLink;
use Tests\Support\Audit\AuditedNote;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\SensitiveReferenceLink;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The names the audit trail gives the records it names (docs/design.md AUD-7): a row that belongs to a parent
 * record is given its parent, named by the parent's own registration; a record that is gone is named by its
 * naming fields as its entry holds them.
 */
final class AuditRecordNamesTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->swap(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
    }

    public function test_a_row_is_named_through_its_parent_by_the_parents_own_name(): void
    {
        $names = new AuditRecordNames;
        $names->addNamedBy(AuditedThing::class, static function (array $things): array {
            /** @var list<AuditedThing> $things */
            return array_combine(array_map(static fn (Model $thing): string => (string) $thing->getAttribute('public_id'), $things), array_map(static fn (Model $thing): string => 'Thing '.$thing->getAttribute('name'), $things));
        });
        $names->addThroughParent(AuditedNote::class);
        [$thing, $note] = DB::transaction(static function (): array {
            $thing = Things::create(['name' => 'workbench']);

            return [$thing, Things::note(['audited_thing_id' => $thing->id, 'text' => 'kept on it'])];
        });

        $read = $names->of([(new AuditedNote)->getAuditRecordType() => [(string) $note->getAttribute('public_id')]]);

        $this->assertEquals(new RecordParent('auditedThing', (string) $thing->getAttribute('public_id'), 'Thing workbench'), $read->parent('auditedNote', (string) $note->getAttribute('public_id')));
        $this->assertNull($read->name('auditedNote', (string) $note->getAttribute('public_id')), 'A row named through its parent has no name of its own.');
    }

    public function test_a_parts_reader_names_a_record_by_what_it_holds_and_by_the_record_it_refers_to(): void
    {
        $names = new AuditRecordNames;
        $names->addNamedBy(AuditedThing::class, AuditRecordNames::each(static fn (AuditedThing $thing): string => (string) $thing->getAttribute('name')));
        [$thing, $note] = DB::transaction(static function (): array {
            $thing = Things::create(['name' => 'workbench']);

            return [$thing, Things::note(['audited_thing_id' => $thing->id, 'text' => 'kept on it'])];
        });
        $thingId = (string) $thing->getAttribute('public_id');
        $nameOfNote = static fn (\Closure $reader): ?string => $reader([$note])[(string) $note->getAttribute('public_id')] ?? null;

        $this->assertSame('workbench', $names->of(['auditedThing' => [$thingId]])->name('auditedThing', $thingId));
        $this->assertSame('workbench', $nameOfNote($names->byReference(AuditedNote::class, 'audited_thing_id')));
        $this->assertSame('kept on it on workbench', $nameOfNote($names->withReference(AuditedNote::class, static fn (AuditedNote $one): string => (string) $one->getAttribute('text'), ' on ', 'audited_thing_id')));
        $this->assertSame('workbench', $nameOfNote($names->withReference(AuditedNote::class, static fn (AuditedNote $one): ?string => null, ' on ', 'audited_thing_id')), 'With nothing of its own, the record it refers to names it alone.');
        $this->assertNull($nameOfNote((new AuditRecordNames)->byReference(AuditedNote::class, 'audited_thing_id')), 'A record whose referred type has no name has none.');
    }

    public function test_no_name_is_read_through_a_reference_that_is_not_of_the_ordinary_class(): void
    {
        $names = new AuditRecordNames;
        $names->addNamedBy(AuditedThing::class, AuditRecordNames::each(static fn (AuditedThing $thing): string => (string) $thing->getAttribute('name')));
        $names->byReference(AuditedLink::class, 'audited_thing_id');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not of the ordinary class');
        $names->byReference(SensitiveReferenceLink::class, 'audited_thing_id');
    }

    public function test_a_record_that_is_gone_is_named_by_its_naming_fields_as_its_entry_holds_them(): void
    {
        $gone = $this->app->make(PublicIdGenerator::class)->next()->value;
        $changes = [
            new AuditFieldChange('name', AuditClass::Ordinary, true, true, 'Laser cutting', false, null),
            new AuditFieldChange('description', AuditClass::Ordinary, true, true, 'Cutting and engraving', false, null),
        ];

        $read = $this->app->make(AuditRecordNames::class)->of(['program' => [$gone]]);

        $this->assertSame('Laser cutting', $read->nameIn('program', $gone, $changes));
        $this->assertNull($read->nameIn('program', $gone, []), 'An entry that holds no naming field leaves it named by its id.');
    }
}
