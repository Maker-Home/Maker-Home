<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Imports\ImportFields;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * The signatures a source holds for its people are recorded here (docs/design.md MIG-2, AGR-2, MIG-22):
 * each agreement a person's record names, by its id here as the source's settings map it, is signed for
 * them at the place `imported`, on the day the source gives, else the first day it says they became a
 * member, else the run's day, of the version in force that day, the newest made by then, else the first.
 * A person who has a signature of it on record is left as they are, so a second run records nothing
 * again and a signature given here stands; an id that names no agreement is listed once; nothing is
 * announced.
 */
final class ImportSignaturesTest extends ImportsTestCase
{
    public function test_a_named_agreement_is_signed_on_the_day_joined_of_the_version_in_force_and_once(): void
    {
        $source = $this->source();
        $agreement = $this->agreement('Safety agreement');
        $second = $this->app->make(TestAgreements::class)->publish($agreement, 'The second text.');
        $joined = $this->day(-400);
        $this->held->hold(
            $source->name(),
            self::personRecord('a1', 'Aster Sample', [ImportFields::signatureField(0) => $agreement->public_id]),
            self::personRecord('a2', 'Basil Sample', [ImportFields::signatureField(0) => $agreement->public_id, ImportFields::signatureDayField(0) => $this->day(0)]),
            self::personRecord('a3', 'Clover Sample'),
            self::joined('a1', $joined),
        );
        $outbox = $this->rows('hook_outbox');

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $old = $this->signatureOf($this->person($source, 'a1'), $agreement);
        $this->assertSame([AgreementSigningPlace::Imported, 'Aster Sample', $joined, 1], [$old->place, $old->name_as_signed, $this->app->make(MembershipDays::class)->dayOf($old->signed_at), $this->stored(DocumentVersion::class)->whereKey($old->document_version_id)->sole()->number], 'Joined before any version was made: the first version, on the day joined.');
        $today = $this->signatureOf($this->person($source, 'a2'), $agreement);
        $this->assertSame($second->id, $today->document_version_id, 'A day the newest version was in force on signs that version.');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $this->person($source, 'a3')->id)->count(), 'A record that names no agreement brings no signature.');
        $this->assertSame($outbox, $this->rows('hook_outbox'), 'Nothing is announced for what an import brings.');
        $signatures = $this->rows('agreement_signatures');

        $again = $this->importFrom($source);

        $this->assertNull($again->failure);
        $this->assertSame($signatures, $this->rows('agreement_signatures'), 'A second run records nothing again.');
    }

    public function test_a_person_who_signed_here_is_left_as_they_are(): void
    {
        $source = $this->source();
        $agreement = $this->agreement('Safety agreement');
        $this->held->hold($source->name(), self::personRecord('b1', 'Dahlia Sample'));
        $this->importFrom($source);
        $person = $this->person($source, 'b1');
        $own = DB::transaction(fn (): mixed => $this->app->make(AgreementRepository::class)->recordSignature(new RecordSignatureRequest($this->app->make(TestAgreements::class)->currentVersions([$agreement])[$agreement->id], $person, 'Dahlia Sample', AgreementSigningPlace::Portal)));
        $this->assertInstanceOf(AgreementSignature::class, $own);
        $this->held->hold($source->name(), self::personRecord('b1', 'Dahlia Sample', [ImportFields::signatureField(0) => $agreement->public_id]));

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $this->assertSame([$own->id], $this->stored(AgreementSignature::class)->where('person_id', $person->id)->pluck('id')->all(), 'The signature given here stands, and none is brought beside it.');
    }

    public function test_an_id_that_names_no_agreement_is_listed_once_and_brings_nothing(): void
    {
        $source = $this->source();
        $this->held->hold(
            $source->name(),
            self::personRecord('c1', 'Elm Sample', [ImportFields::signatureField(0) => 'no-such-agreement']),
            self::personRecord('c2', 'Fern Sample', [ImportFields::signatureField(0) => 'no-such-agreement']),
        );

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('person_id', [$this->person($source, 'c1')->id, $this->person($source, 'c2')->id])->count());
        $this->assertSame([['people', '', "The source's settings name no-such-agreement as an agreement here, and no agreement in use has that id, so no signature of it is brought.", null]], $this->differencesOf($run));
        $this->assertSame([], array_filter($this->notPlacedOf($run), static fn (UnplacedEntry $entry): bool => $entry->type === 'people'));
    }

    /**
     * An agreement for everyone, with its first version.
     *
     * @param  string  $title  Its title.
     */
    private function agreement(string $title): Document
    {
        return $this->app->make(TestAgreements::class)->create($title.' '.$this->tail(), 'The first text.');
    }

    /**
     * A membership record that gives the first day its person ever became a member, on a plan the run
     * places nowhere.
     *
     * @param  string  $personRef  The source's id for its person.
     * @param  string  $memberSince  The day, `Y-m-d`.
     */
    private static function joined(string $personRef, string $memberSince): ImportedRecord
    {
        return new ImportedRecord(ImportType::Memberships, $personRef.':level', [ImportFields::PERSON_REFERENCE => $personRef, ImportFields::PLAN_REFERENCE => 'level', ImportFields::MEMBER_SINCE => $memberSince]);
    }

    /**
     * The one signature of an agreement on record for a person.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     */
    private function signatureOf(Person $person, Document $agreement): AgreementSignature
    {
        return $this->stored(AgreementSignature::class)->where('person_id', $person->id)
            ->whereIn('document_version_id', DB::table('document_versions')->where('document_id', $agreement->id)->select('id'))->sole();
    }

    /**
     * The person a record of the source is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the record.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
