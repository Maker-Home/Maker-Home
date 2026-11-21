<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\PersonMerger;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Audit\AuditPathViolation;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The agreements part's records pass the audit census (docs/design.md AUD-9, R51), and a published
 * version and a signature are kept as they were written (AGR-1, AGR-2): never changed and never removed,
 * but for a merge moving the one column that names a person, through the audit path (MEM-14).
 */
final class AgreementsCensusTest extends AgreementsTestCase
{
    /** The part's records. */
    private const array MODELS = [Document::class, DocumentVersion::class, AgreementSignature::class, AgreementSignatureVoid::class];

    /** The part's record tables. */
    private const array TABLES = ['documents', 'document_versions', 'agreement_signatures', 'agreement_signature_voids', 'signature_requests'];

    public function test_every_agreements_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_agreements_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_published_version_and_a_signature_are_never_changed_or_removed(): void
    {
        $agreement = $this->agreement();
        $signature = $this->sign($agreement, $this->people->person());
        $version = $this->currentOf($agreement);

        $void = new AgreementSignatureVoid(['agreement_signature_id' => $signature->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]);
        DB::transaction(static fn (): bool => $void->save());
        $version = $this->stored(DocumentVersion::class)->whereKey($version->id)->firstOrFail();

        foreach ([[$version, 'body', 'Other words.'], [$version, 'body_format', 'plain'], [$signature, 'name_as_signed', 'Another Name'], [$signature, 'person_id', $this->people->person()->id], [$void, 'agreement_signature_id', $this->sign($agreement, $this->people->person())->id]] as [$record, $column, $value]) {
            $record->setAttribute($column, $value);
            try {
                DB::transaction(static fn (): bool => $record->save());
                $this->fail("Changing {$column} was let through.");
            } catch (AuditPathViolation) {
            }
        }
        foreach ([$version, $signature, $void] as $record) {
            try {
                DB::transaction(static fn (): ?bool => $record->delete());
                $this->fail('A delete was let through.');
            } catch (AuditPathViolation) {
            }
        }

        $this->assertSame('The first text.', $this->stored(DocumentVersion::class)->whereKey($version->id)->value('body'));
        $this->assertSame(1, $this->stored(AgreementSignatureVoid::class)->whereKey($void->id)->count());
        $this->assertSame('Signed Name', $this->stored(AgreementSignature::class)->whereKey($signature->id)->value('name_as_signed'));
    }

    public function test_a_merges_move_changes_the_one_column_it_names_from_the_person_merged_and_nothing_else(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $signature = $this->sign($this->agreement(), $minor, $guardian);
        $other = $this->people->person();
        $merge = new PersonMerge($minor, $other, null);

        $signature->setAttribute('name_as_signed', 'Changed On The Way');
        $this->assertThrows(static function () use ($signature, $merge): void {
            DB::transaction(static function () use ($signature, $merge): void {
                $signature->movePersonReference('person_id', $merge);
            });
        }, AuditPathViolation::class);
        $signature = $this->stored(AgreementSignature::class)->whereKey($signature->id)->firstOrFail();
        $signature->setAttribute('guardian_person_id', $other->id);
        $this->assertThrows(static function () use ($signature, $merge): void {
            DB::transaction(static function () use ($signature, $merge): void {
                $signature->movePersonReference('person_id', $merge);
            });
        }, AuditPathViolation::class);
        $signature = $this->stored(AgreementSignature::class)->whereKey($signature->id)->firstOrFail();
        foreach ([['person_id', new PersonMerge($other, $guardian, null)], ['guardian_person_id', $merge], ['name_as_signed', $merge]] as [$column, $notTheirs]) {
            $this->assertThrows(static function () use ($signature, $column, $notTheirs): void {
                DB::transaction(static function () use ($signature, $column, $notTheirs): void {
                    $signature->movePersonReference($column, $notTheirs);
                });
            }, \LogicException::class);
        }

        $stored = $this->stored(AgreementSignature::class)->whereKey($signature->id)->firstOrFail();
        $this->assertSame([$minor->id, $guardian->id, 'Signed Name'], [$stored->person_id, $stored->guardian_person_id, $stored->name_as_signed]);
    }

    public function test_a_merge_moves_the_person_and_the_guardian_a_signature_names_and_keeps_it(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $signature = $this->sign($this->agreement(), $minor, $guardian);
        $keptGuardian = $this->people->person(42);
        $keptMinor = $this->people->person(12);
        $merger = $this->app->make(PersonMerger::class);

        $this->assertInstanceOf(Person::class, $merger->merge($keptGuardian, $guardian));
        $this->assertInstanceOf(Person::class, $merger->merge($keptMinor, $minor));

        $stored = $this->stored(AgreementSignature::class)->whereKey($signature->id)->firstOrFail();
        $this->assertSame([$keptMinor->id, $keptGuardian->id, 'Signed Name'], [$stored->person_id, $stored->guardian_person_id, $stored->name_as_signed]);
        $this->assertSame(2, DB::table('audit_entries')->where('record_type', 'agreementSignature')->where('record_public_id', $signature->public_id)->where('action', 'updated')->count());
    }

    public function test_a_merge_moves_who_pointed_the_tablet_a_signature_names_to_the_person_kept(): void
    {
        $person = $this->people->person();
        $instructor = $this->people->person();
        $kept = $this->people->person();
        $signature = DB::transaction(fn (): AgreementSignature|Refusal => $this->signatures->record(new SignatureToRecord($this->currentOf($this->agreement()), $person, 'Signed Name', AgreementSigningPlace::CheckInTablet, credentialType: AccessCredentialType::Badge, pointedByPersonKey: $instructor->id)));
        $this->assertInstanceOf(AgreementSignature::class, $signature);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $instructor));

        $stored = $this->stored(AgreementSignature::class)->whereKey($signature->id)->firstOrFail();
        $this->assertSame([$person->id, $kept->id, AccessCredentialType::Badge], [$stored->person_id, $stored->pointed_by_person_id, $stored->credential_type]);
    }
}
