<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\CallerIdentifier;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RecordReach;
use App\Contracts\Permissions\ScopeSubjects;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Documents\DocumentBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\PermissionFunction;
use App\Support\ActedBy;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Api\Caller;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Permissions\FixedScopeSubjects;

/**
 * Signing an agreement and reading where a person stands in each (docs/design.md AGR-2, AGR-3, AGR-5,
 * AGR-8, AGE-7): a person signs the current version for themselves, a guardian on record and the child
 * each sign their part and nobody else does, a version that is not the current one is refused, a repeat with the same
 * key signs once, and a signature rolled back leaves no row and no hook. Being current is derived: a
 * guardian's signature stops counting on the eighteenth birthday, and one that runs out stops counting
 * when it does.
 */
final class SignAgreementTest extends AgreementsTestCase
{
    public function test_a_person_signs_the_current_version_for_themselves_and_reads_that_they_are_current(): void
    {
        $agreement = $this->agreement();
        [$person, $as] = $this->signedIn();

        $response = $this->callOperation('POST', "/api/v1/people/{$person->public_id}/agreementSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'personId', 'documentId', 'versionNumber', 'guardianPersonId', 'signer', 'place', 'credentialType', 'nameAsSigned', 'signedAt', 'voided', 'hasScan', 'counts'], array_keys((array) $response->json()), 'Who pointed a tablet is what admins record, and the person is not given it.');
        $response->assertJsonPath('counts', true);
        $response->assertJsonPath('personId', $person->public_id)->assertJsonPath('guardianPersonId', null)->assertJsonPath('signer', 'person')->assertJsonPath('place', 'portal')->assertJsonPath('credentialType', null)->assertJsonPath('nameAsSigned', 'Sample Signer')->assertJsonPath('voided', false);
        $signatureId = (string) $response->json('id');
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'signatureId', $signatureId));
        $entry = DB::table('audit_entries')->where('record_type', 'agreementSignature')->where('record_public_id', $signatureId)->sole();
        $this->assertSame(['created', 'signAgreement'], [$entry->action, $entry->operation_id]);

        $list = $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=200", headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $list->headers->get('Cache-Control'));
        $mine = collect((array) $list->json('items'))->firstWhere('documentId', $agreement->public_id);
        $this->assertSame(['etag', 'personId', 'documentId', 'title', 'currentVersionNumber', 'current', 'stillToSign', 'signers', 'signAgainBy', 'signatures', 'waiver'], array_keys($mine));
        $this->assertTrue($mine['current']);
        $this->assertSame([], $mine['stillToSign']);
        $this->assertSame($signatureId, $mine['signatures'][0]['id']);
        $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?detail=all", headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);
    }

    public function test_a_persons_agreements_mark_the_one_the_setting_names_as_the_waiver_and_no_other(): void
    {
        $waiver = $this->agreement(holdsMemberships: false);
        $other = $this->agreement(holdsMemberships: false);
        [$person, $as] = $this->signedIn();
        $before = $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT);
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $waiver->public_id);
        try {
            $items = collect((array) $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=200", headers: $as)->assertStatus(200)->json('items'));
        } finally {
            $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $before);
        }

        $this->assertTrue($items->firstWhere('documentId', $waiver->public_id)['waiver']);
        $this->assertFalse($items->firstWhere('documentId', $other->public_id)['waiver']);
    }

    public function test_a_name_as_signed_with_no_letter_or_on_more_than_one_line_is_refused_and_one_in_any_script_is_kept(): void
    {
        $agreement = $this->agreement();
        [$person, $as] = $this->signedIn();
        $path = "/api/v1/people/{$person->public_id}/agreementSignatures";

        foreach ([' ', "\n", '1234', "Sample Signer\n", "Sample\rSigner"] as $blank) {
            $this->callOperation('POST', $path, ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => $blank], $as)
                ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['nameAsSigned']]]);
        }
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());

        $this->callOperation('POST', $path, ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => ' 李 '], $as)->assertStatus(201)->assertJsonPath('nameAsSigned', ' 李 ');
    }

    public function test_a_repeat_with_the_same_idempotency_key_signs_once(): void
    {
        $agreement = $this->agreement();
        [$person, $as] = $this->signedIn();
        $headers = [...$as, 'Idempotency-Key' => 'sign-'.$this->unknownId()->value];
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'];

        $first = $this->callOperation('POST', "/api/v1/people/{$person->public_id}/agreementSignatures", $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', "/api/v1/people/{$person->public_id}/agreementSignatures", $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
    }

    public function test_a_version_that_is_not_current_an_unknown_agreement_and_an_undeclared_field_are_refused_and_sign_nothing(): void
    {
        $agreement = $this->agreement();
        $this->book->publish($agreement, 'The second text.');
        [$person, $as] = $this->signedIn();
        $path = "/api/v1/people/{$person->public_id}/agreementSignatures";

        $this->callOperation('POST', $path, ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'versionNotCurrent')->assertJsonStructure(['error' => ['fields' => ['versionNumber']]]);
        $this->callOperation('POST', $path, ['documentId' => $agreement->public_id, 'versionNumber' => 7, 'nameAsSigned' => 'Sample Signer'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $path, ['documentId' => $this->unknownId()->value, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $path, ['documentId' => $agreement->public_id, 'versionNumber' => 2, 'nameAsSigned' => 'Sample Signer', 'signedAt' => $this->now()->format(DATE_ATOM)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signedAt']]]);

        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(0, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
    }

    public function test_a_guardian_and_the_child_each_sign_their_part_a_guardians_personal_token_reaches_the_child_and_nobody_else_does(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asMinor] = $this->signedIn(person: $minor);
        [$stranger, $asStranger] = $this->signedIn();
        [, $guardianPersonal] = $this->signedInWithPersonalToken(person: $guardian);
        $path = "/api/v1/people/{$minor->public_id}/agreementSignatures";
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Guardian'];

        $hidden = $this->callOperation('POST', $path, $body, $asStranger)->assertStatus(404);
        $this->assertSame($hidden->getContent(), $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/agreementSignatures', $body, $asStranger)->assertStatus(404)->getContent());
        $this->callOperation('POST', $path, ['undeclared' => true], $asStranger)->assertStatus(404);
        // The guardian's personal token reaches the child as the guardian does, and nobody else.
        $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/agreements", headers: $guardianPersonal)->assertStatus(200);
        $this->callOperation('GET', "/api/v1/people/{$stranger->public_id}/agreements", headers: $guardianPersonal)->assertStatus(404);
        $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/agreements", headers: $asStranger)->assertStatus(404);
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->count());

        $signed = $this->callOperation('POST', $path, $body, $asGuardian)->assertStatus(201);

        $signed->assertJsonPath('personId', $minor->public_id)->assertJsonPath('guardianPersonId', $guardian->public_id)->assertJsonPath('signer', 'guardian');
        $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/agreements?limit=200", headers: $asGuardian)->assertStatus(200);
        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()), 'The child\'s own part is still to sign.');

        $this->callOperation('POST', $path, [...$body, 'nameAsSigned' => 'Sample Minor'], $asMinor)->assertStatus(201)->assertJsonPath('guardianPersonId', null)->assertJsonPath('signer', 'person');
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertFalse($this->signatures->isCurrent($guardian, $agreement, $this->now()), 'Signing for a child signs nothing for the guardian.');
    }

    public function test_on_a_handed_over_screen_an_adult_signs_with_their_own_hand_and_a_person_under_18_signs_their_own_part(): void
    {
        $agreement = $this->agreement();
        $subjects = new FixedScopeSubjects;
        $this->app->instance(ScopeSubjects::class, $subjects);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->app->forgetInstance(PermissionAnswer::class);
        $this->app->forgetInstance(RecordReach::class);
        $identified = new ScriptedCallerIdentifier;
        $this->app->instance(CallerIdentifier::class, $identified);
        $adult = $this->people->person();
        ['minor' => $minor] = $this->people->guardianAndMinor();
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'];
        $handedOver = function (Person $person, bool $issued = true) use ($identified, $subjects): array {
            $caller = $this->callers->caller($person, TokenScope::HandOver);
            if ($issued) {
                $subjects->issue($caller, $person);
            }
            $token = $this->unknownId()->value;
            $identified->accept($token, $caller);

            return ['Authorization' => 'Bearer '.$token];
        };

        $this->callOperation('POST', "/api/v1/people/{$adult->public_id}/agreementSignatures", $body, $handedOver($adult, false))->assertStatus(404);
        $signed = $this->callOperation('POST', "/api/v1/people/{$adult->public_id}/agreementSignatures", $body, $handedOver($adult))->assertStatus(201);
        $signed->assertJsonPath('personId', $adult->public_id)->assertJsonPath('place', 'handOver')->assertJsonPath('guardianPersonId', null)->assertJsonPath('nameAsSigned', 'Sample Signer');
        $this->assertTrue($this->signatures->isCurrent($adult, $agreement, $this->now()));
        $this->callOperation('POST', "/api/v1/people/{$minor->public_id}/agreementSignatures", $body, $handedOver($adult))->assertStatus(404);
        $this->callOperation('POST', "/api/v1/people/{$minor->public_id}/agreementSignatures", $body, $handedOver($minor))->assertStatus(201)->assertJsonPath('place', 'handOver')->assertJsonPath('signer', 'person');
        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()), 'A guardian\'s part is still to sign.');
    }

    public function test_a_guardian_whose_token_carries_the_hand_over_scope_beside_another_signs_as_the_guardian(): void
    {
        $agreement = $this->agreement();
        $identified = new ScriptedCallerIdentifier;
        $this->app->instance(CallerIdentifier::class, $identified);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $session = $this->callers->caller($guardian)->signInSessionId;
        $this->assertNotNull($session);
        $identified->accept('both', new Caller(CredentialType::Token, $guardian->publicId(), $session, [TokenScope::Everything, TokenScope::HandOver]));

        $signed = $this->callOperation('POST', "/api/v1/people/{$minor->public_id}/agreementSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Guardian'], ['Authorization' => 'Bearer both'])->assertStatus(201);

        $signed->assertJsonPath('guardianPersonId', $guardian->public_id)->assertJsonPath('place', 'portal');
    }

    public function test_an_adult_is_signed_for_by_nobody_else_and_a_guardian_only_for_their_own_child(): void
    {
        $agreement = $this->agreement();
        $adult = $this->people->person();
        ['guardian' => $guardian] = $this->people->guardianAndMinor();
        $otherChild = $this->people->person(9);
        $version = $this->currentOf($agreement);

        foreach ([[$adult, $guardian], [$otherChild, $guardian]] as [$for, $by]) {
            $answer = DB::transaction(fn (): object => $this->signatures->record(new SignatureToRecord($version, $for, 'Sample Name', AgreementSigningPlace::Portal, $by)));
            $this->assertNotInstanceOf(AgreementSignature::class, $answer);
            $this->assertSame('guardianNeeded', $answer->code->value);
        }
        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('person_id', [$adult->id, $otherChild->id])->count());
    }

    public function test_a_signer_passes_another_signature_under_way_and_a_new_version_waits_for_it(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $other = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $other->beginTransaction();
        // Another signature under way holds the lock a signer takes on the agreement.
        $other->prepare('SELECT id FROM documents WHERE id = ? FOR SHARE')->execute([$agreement->id]);

        try {
            $signed = DB::transaction(function () use ($agreement, $person): object {
                DB::statement("SET LOCAL lock_timeout = '2s'");

                return $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $person, 'Sample Name', AgreementSigningPlace::Portal));
            });
            $this->assertInstanceOf(AgreementSignature::class, $signed, 'A signer does not wait on another.');
            $this->assertThrows(fn (): object => DB::transaction(function () use ($agreement): object {
                DB::statement("SET LOCAL lock_timeout = '1s'");

                return $this->book->publish($agreement, 'The second text.');
            }), QueryException::class);
        } finally {
            $other->rollBack();
        }
        $this->assertSame(1, $this->currentOf($agreement)->number, 'The new version waited for the signature under way.');
    }

    public function test_a_signature_waits_for_a_version_being_published(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $version = $this->currentOf($agreement);
        $other = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $other->beginTransaction();
        // A version being published holds the lock every write of the document takes.
        $other->prepare('SELECT id FROM documents WHERE id = ? FOR UPDATE')->execute([$agreement->id]);

        try {
            $this->assertThrows(fn (): object => DB::transaction(function () use ($version, $person): object {
                DB::statement("SET LOCAL lock_timeout = '1s'");

                return $this->signatures->record(new SignatureToRecord($version, $person, 'Sample Name', AgreementSigningPlace::Portal));
            }), QueryException::class);
        } finally {
            $other->rollBack();
        }
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count(), 'The signature waited for the version being published, and recorded nothing.');
    }

    public function test_a_signature_is_refused_once_signing_was_cleared_or_the_document_retired_after_it_was_read(): void
    {
        foreach (['clear', 'retire'] as $how) {
            $agreement = $this->agreement(holdsMemberships: false);
            $person = $this->people->person();
            $version = $this->currentOf($agreement);
            $documents = $this->app->make(DocumentBook::class);
            $done = $how === 'clear' ? $documents->clearSigning($agreement, null) : $documents->retire($agreement, ActedBy::system(), null);
            $this->assertInstanceOf(Document::class, $done);

            $refused = DB::transaction(fn (): object => $this->signatures->record(new SignatureToRecord($version, $person, 'Sample Name', AgreementSigningPlace::Portal)));

            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(['unknownReference', 'No agreement has this id.'], [$refused->code->value, $refused->fields['documentId'] ?? null], "Once {$how}ed, it is refused under the lock.");
            $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        }
    }

    public function test_a_signature_rolled_back_leaves_no_row_and_no_hook(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();

        try {
            DB::transaction(function () use ($agreement, $person): void {
                $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $person, 'Sample Name', AgreementSigningPlace::Joining));
                throw new \RuntimeException('The join it belonged to failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(0, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
        $this->assertThrows(fn (): object => $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $person, 'Sample Name', AgreementSigningPlace::Portal)), \LogicException::class);
    }

    public function test_a_signature_for_a_person_or_by_a_guardian_merged_away_is_refused_and_records_nothing(): void
    {
        $agreement = $this->agreement();
        $merged = $this->people->person();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $merger = $this->app->make(PersonMerger::class);
        $this->assertInstanceOf(Person::class, $merger->merge($this->people->person(), $merged));
        $this->assertInstanceOf(Person::class, $merger->merge($this->people->person(42), $guardian));

        foreach ([[$merged, null], [$minor, $guardian]] as [$for, $by]) {
            $this->assertThrows(fn (): object => DB::transaction(fn (): object => $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $for, 'Sample Name', AgreementSigningPlace::Portal, $by))), RecordGone::class);
        }

        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('person_id', [$merged->id, $minor->id])->count());
        $this->assertSame(0, $this->hooksWith('agreement.signed', 'personId', $merged->public_id));
    }

    public function test_a_guardians_signature_counts_to_the_last_moment_before_the_eighteenth_birthday_in_the_organizations_zone_and_no_further(): void
    {
        $this->organizationBehindUtc();
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->sign($agreement, $minor, $guardian);
        $this->sign($agreement, $minor);
        ['lastBefore' => $lastBefore, 'first' => $first] = $this->eighteenthBirthday($minor);
        $version = $this->currentOf($agreement);
        $signs = fn (?Person $by): object => DB::transaction(fn (): object => $this->signatures->record(new SignatureToRecord($version, $minor, 'Sample Name', AgreementSigningPlace::Portal, $by)));

        $this->travelTo($lastBefore);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertNotContains($version->id, $this->versionsToSign($minor));

        $this->travelTo($first);

        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertContains($version->id, $this->versionsToSign($minor));
        $this->assertSame('guardianNeeded', $this->refusalCodeOf($signs($guardian)), 'From the birthday the guardian signs for them no more.');
        $this->assertInstanceOf(AgreementSignature::class, $signs(null));
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()), 'At 18 they sign for themselves.');
        $this->assertSame(3, $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->count(), 'The signatures given as a minor stay on record.');
    }

    public function test_a_persons_own_signature_counts_only_where_the_date_of_birth_on_record_shows_them_18_that_day(): void
    {
        $agreement = $this->agreement();
        $records = $this->app->make(PersonRecords::class);
        $child = $records->correctDateOfBirth($this->people->person(), null);
        $adult = $records->correctDateOfBirth($this->people->person(), null);
        $this->sign($agreement, $child);
        $this->sign($agreement, $adult);
        $this->assertTrue($this->signatures->isCurrent($child, $agreement, $this->now()), 'With no date of birth on record, nothing says they were under 18.');

        $child = $records->correctDateOfBirth($child, $this->people->bornYearsAgo(15));
        $adult = $records->correctDateOfBirth($adult, $this->people->bornYearsAgo(30));

        $this->assertFalse($this->signatures->isCurrent($child, $agreement, $this->now()), 'A child\'s own signature does not count once their date of birth is known.');
        $this->assertTrue($this->signatures->isCurrent($adult, $agreement, $this->now()));
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $child->id)->count(), 'The signature stays on record.');
    }

    public function test_a_signature_runs_out_only_where_the_agreement_says_so(): void
    {
        $lasting = $this->agreement();
        $expiring = $this->agreement(lifetimeDays: 30);
        $person = $this->people->person();
        $this->sign($lasting, $person);
        $this->sign($expiring, $person);

        $this->travelTo(CarbonImmutable::now()->addDays(29));
        $this->assertTrue($this->signatures->isCurrent($person, $expiring, $this->now()));
        $this->travelTo(CarbonImmutable::now()->addDays(2));

        $this->assertFalse($this->signatures->isCurrent($person, $expiring, $this->now()));
        $this->assertTrue($this->signatures->isCurrent($person, $lasting, $this->now()));
    }

    /**
     * The row keys of the versions a person still has to sign now.
     *
     * @param  Person  $person  The person.
     * @return list<int>
     */
    private function versionsToSign(Person $person): array
    {
        return array_map(static fn (DocumentVersion $version): int => $version->id, $this->signatures->stillToSign($person, $this->now()));
    }

    /**
     * The code of a refusal a signature was answered with.
     *
     * @param  object  $answer  What recording a signature answered.
     */
    private function refusalCodeOf(object $answer): string
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->code->value;
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
