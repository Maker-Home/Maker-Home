<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\Agreements\SetSignatureScanRequest;
use App\Models\Agreements\AgreementSignature;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Agreements\SignatureScans;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Support\Audit\AuditPathViolation;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An agreement signed on paper, recorded by an admin with its scan (docs/design.md AGR-2, AGR-7, AGR-8,
 * SEC-10, SEC-17, AUD-2): it is one more signature, with the place `paper`, the day on the paper and the
 * name written there, against any version and any day up to today, announced as any other and recorded
 * in the trail as the admin's act; a child's two parts are {@see MinorPaperSignatureTest}'s. Its scan, a PDF, a JPEG or a PNG,
 * is kept encrypted, once, and never replaced; it is read back as an attachment nothing may store by
 * whoever reads the person's agreements, and each reading is a sensitive read. Anyone else is answered
 * as for a signature that does not exist. An integration key given the permission keeps a scan as an
 * admin does (API-22). A scan is set from the tag its signature carries in the person's list of agreements,
 * and refused from one another save moved past (API-26).
 */
final class PaperSignatureTest extends AgreementsTestCase
{
    /** A PDF's first bytes. */
    private const string PDF = "%PDF-1.7\n";

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(FilesSettings::PLUGIN, $this->placeStorage()->id->value);
    }

    public function test_an_admin_records_a_paper_signature_of_any_version_on_any_day_up_to_today_and_it_makes_the_person_current(): void
    {
        $agreement = $this->agreement();
        $this->book->publish($agreement, 'The second text.');
        $person = $this->people->person();
        [$admin, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersPersonView]);
        $days = $this->app->make(MembershipDays::class);
        $lastWeek = $days->dayOf($this->now()->modify('-7 days'));

        $response = $this->callOperation('POST', $this->paperPath($person), ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $lastWeek, 'nameAsSigned' => 'Paper Signer'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['items'], array_keys((array) $response->json()));
        $this->assertCount(1, (array) $response->json('items'), 'An adult\'s paper is their own signature alone.');
        $this->assertSame(['id', 'etag', 'personId', 'documentId', 'versionNumber', 'guardianPersonId', 'signer', 'place', 'credentialType', 'nameAsSigned', 'signedAt', 'voided', 'hasScan', 'counts', 'pointedBy'], array_keys((array) $response->json('items.0')));
        $response->assertJsonPath('items.0.personId', $person->public_id)->assertJsonPath('items.0.versionNumber', 1)->assertJsonPath('items.0.place', 'paper')->assertJsonPath('items.0.credentialType', null)->assertJsonPath('items.0.pointedBy', null)->assertJsonPath('items.0.nameAsSigned', 'Paper Signer')->assertJsonPath('items.0.guardianPersonId', null)->assertJsonPath('items.0.signer', 'person');
        $signatureId = (string) $response->json('items.0.id');
        $signature = $this->stored(AgreementSignature::class)->where('public_id', $signatureId)->sole();
        $this->assertSame($lastWeek, $days->dayOf($signature->signed_at), 'The day on the paper is its moment.');
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'signatureId', $signatureId));
        $entry = DB::table('audit_entries')->where('record_type', 'agreementSignature')->where('record_public_id', $signatureId)->sole();
        $this->assertSame(['created', 'recordPaperSignature', $admin->public_id], [$entry->action, $entry->operation_id, $entry->actor_person_id], 'Who recorded it, and when, is in the trail.');
        $this->assertTrue($this->signatures->isCurrent($person, $agreement, $this->now()));

        $this->callOperation('POST', $this->paperPath($person), ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $days->today(), 'nameAsSigned' => 'Paper Signer'], $as)
            ->assertStatus(201)->assertJsonPath('items.0.versionNumber', 1);
        $this->callOperation('POST', $this->paperPath($person), ['documentId' => $agreement->public_id, 'versionNumber' => 2, 'signedOn' => $lastWeek, 'nameAsSigned' => 'Paper Signer'], $as)
            ->assertStatus(201)->assertJsonPath('items.0.versionNumber', 2);
        $this->assertSame(3, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->where('place', 'paper')->count(), 'Any version is taken for any day up to today: the paper is the evidence.');
    }

    public function test_a_day_after_today_is_refused_and_today_is_taken(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersPersonView]);
        $days = $this->app->make(MembershipDays::class);
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Paper Signer'];

        $this->callOperation('POST', $this->paperPath($person), [...$body, 'signedOn' => $days->dayOf($this->now()->modify('+1 day'))], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signedOn']]]);
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'signedOn' => 'yesterday'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signedOn']]]);
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());

        $this->callOperation('POST', $this->paperPath($person), [...$body, 'signedOn' => $days->today()], $as)->assertStatus(201);
        $this->assertTrue($this->signatures->isCurrent($person, $agreement, $this->now()), 'One signed today counts at once.');
    }

    public function test_an_unknown_agreement_or_version_an_undeclared_field_a_caller_without_the_permission_and_a_personal_token_are_refused(): void
    {
        $agreement = $this->agreement();
        [$person, $asThemselves] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersPersonView]);
        [, $asViewer] = $this->signedIn([Permission::MembersAgreementSignatureView]);
        $today = $this->app->make(MembershipDays::class)->today();
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $today, 'nameAsSigned' => 'Paper Signer'];

        $this->callOperation('POST', $this->paperPath($person), [...$body, 'documentId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'versionNumber' => 7], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'place' => 'portal'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['place']]]);
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'nameAsSigned' => ' '], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['nameAsSigned']]]);
        $this->callOperation('POST', $this->paperPath($person), $body, $asThemselves)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.paperSignature.create');
        $this->callOperation('POST', $this->paperPath($person), $body, $asViewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/paperSignatures', $body, $as)->assertStatus(404);

        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
    }

    public function test_a_repeat_with_the_same_idempotency_key_records_once(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersPersonView]);
        $headers = [...$as, 'Idempotency-Key' => 'paper-'.$this->unknownId()->value];
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Paper Signer'];

        $first = $this->callOperation('POST', $this->paperPath($person), $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', $this->paperPath($person), $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('items.0.id'), $again->json('items.0.id'));
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
    }

    public function test_a_scan_is_set_from_the_tag_its_signature_carries_and_refused_from_one_another_save_moved_past(): void
    {
        $person = $this->signedIn()[0];
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $signatureId = $this->paperSignature($person, $as);
        $list = '/api/v1/people/'.$person->public_id.'/agreements';
        $stale = $this->withTagFoundIn($list, $signatureId, $as);
        $this->assertArrayHasKey('If-Match', $stale);
        $this->putScan($signatureId, self::PDF.random_bytes(500), $as)->assertStatus(200);
        $file = $this->scanFile($signatureId)->getAttributes();

        Once::flush();
        $this->callOperationWithBody('PUT', $this->scanPath($signatureId), self::PDF.random_bytes(600), 'application/octet-stream', $stale)
            ->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->app->forgetInstance(SetSignatureScanRequest::class);

        $this->assertSame($file, $this->scanFile($signatureId)->getAttributes(), 'Nothing was kept.');
    }

    public function test_a_scan_is_kept_encrypted_once_never_replaced_and_read_back_as_an_attachment_never_stored(): void
    {
        [$person, $asThemselves] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $signatureId = $this->paperSignature($person, $as);
        $scan = self::PDF.random_bytes(3000);

        $kept = $this->putScan($signatureId, $scan, $as)->assertStatus(200);

        $this->assertSame('no-store', $kept->headers->get('Cache-Control'));
        $this->assertSame([$signatureId, $person->public_id, true], [$kept->json('id'), $kept->json('personId'), $kept->json('hasScan')], 'The signature is answered, its scan kept.');
        $file = $this->scanFile($signatureId);
        $this->assertSame(['pdf', strlen($scan)], [$file->file_type->value, $file->size_bytes]);
        $this->assertNotNull($file->encrypted_key, 'A scan is kept encrypted.');

        $this->putScan($signatureId, self::PDF.random_bytes(100), $as)->assertStatus(409)->assertJsonPath('error.code', 'scanNotTaken');
        $this->assertSame($file->id, $this->scanFile($signatureId)->id, 'The scan kept first stays, and no second is kept.');
        $this->assertThrows(fn (): ?bool => DB::transaction(fn (): ?bool => $this->scanFile($signatureId)->delete()), AuditPathViolation::class);
        $this->assertSame($file->id, $this->scanFile($signatureId)->id, 'A scan is never removed.');

        foreach ([$as, $asThemselves] as $reader) {
            $read = $this->callOperation('GET', $this->scanPath($signatureId), headers: $reader)->assertStatus(200);
            $this->assertSame($scan, $read->streamedContent());
            $this->assertSame('no-store', $read->headers->get('Cache-Control'));
            $this->assertStringStartsWith('attachment;', (string) $read->headers->get('Content-Disposition'));
            $this->assertSame('nosniff', $read->headers->get('X-Content-Type-Options'));
        }
        $this->assertSame(2, $this->scanReadings($signatureId), 'Each reading is a sensitive read, the person\'s own too.');
    }

    public function test_a_signature_says_whether_its_scan_is_kept_in_the_list_and_the_include_in_one_statement(): void
    {
        [$person, $asThemselves] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $scanned = $this->paperSignature($person, $as);
        $notScanned = $this->paperSignature($person, $as);
        $online = $this->sign($this->agreement(), $person)->public_id;
        $this->putScan($scanned, self::PDF.random_bytes(500), $as)->assertStatus(200);

        $listed = self::scansOf((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/agreements?limit=200', headers: $asThemselves)->assertStatus(200)->json('items'));
        $this->assertSame([true, false, false], [$listed[$scanned] ?? null, $listed[$notScanned] ?? null, $listed[$online] ?? null], 'Only the paper with its scan attached says so; one not on paper never does.');

        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements += str_contains($query->sql, '"stored_files"') ? 1 : 0;
        });
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=agreements', headers: $asThemselves)->assertStatus(200);

        $this->assertSame($listed, self::scansOf((array) $read->json('included.agreements.items')), 'The include answers what the list does.');
        $this->assertSame(1, $statements, 'Whether each signature has its scan is read in one statement.');
    }

    public function test_a_jpeg_and_a_png_are_taken_and_another_type_an_empty_file_and_a_signature_not_on_paper_are_refused(): void
    {
        $agreement = $this->agreement();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $person = $this->people->person();

        $jpeg = $this->paperSignature($person, $as);
        $this->putScan($jpeg, "\xFF\xD8\xFF\xE0".random_bytes(400), $as)->assertStatus(200);
        $png = $this->paperSignature($person, $as);
        $this->putScan($png, "\x89PNG\r\n\x1A\n".random_bytes(400), $as)->assertStatus(200);
        $this->assertSame(['jpeg', 'png'], [$this->scanFile($jpeg)->file_type->value, $this->scanFile($png)->file_type->value]);
        $paper = $this->paperSignature($person, $as);
        $gif = 'GIF89a'.pack('vv', 2, 2)."\x80\0\0\0\0\0\xFF\xFF\xFF,\0\0\0\0\x02\0\x02\0\0\x02\x02D\x01\0;";
        $this->putScan($paper, $gif, $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->putScan($paper, '', $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', SignatureScans::PURPOSE)->where('owner_id', $this->stored(AgreementSignature::class)->where('public_id', $paper)->value('id'))->count());
        $this->callOperation('GET', $this->scanPath($paper), headers: $as)->assertStatus(404);

        $online = $this->sign($agreement, $person);
        $this->putScan($online->public_id, self::PDF.random_bytes(100), $as)->assertStatus(409)->assertJsonPath('error.code', 'scanNotTaken');
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', SignatureScans::PURPOSE)->where('owner_id', $online->id)->count());
    }

    public function test_a_scan_is_refused_to_a_caller_who_may_not_see_the_person_as_one_of_none_and_is_set_only_with_the_permission(): void
    {
        [$person, $asThemselves] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        [, $asStranger] = $this->signedIn();
        [, $personal] = $this->signedInWithPersonalToken(person: $person);
        $signatureId = $this->paperSignature($person, $as);
        $this->putScan($signatureId, self::PDF.random_bytes(500), $as)->assertStatus(200);

        $hidden = $this->callOperation('GET', $this->scanPath($signatureId), headers: $asStranger)->assertStatus(403);
        $this->assertSame($hidden->getContent(), $this->callOperation('GET', $this->scanPath($this->unknownId()->value), headers: $asStranger)->assertStatus(403)->getContent());
        $this->callOperation('GET', $this->scanPath($signatureId), headers: $personal)->assertStatus(200);
        $this->putScan($signatureId, self::PDF.random_bytes(500), $asThemselves)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->putScan($signatureId, self::PDF.random_bytes(500), $personal)->assertStatus(403);
        $this->assertSame(1, $this->scanReadings($signatureId), 'A refused reading records nothing.');
    }

    public function test_the_name_as_signed_and_the_scan_are_given_only_to_a_caller_who_sees_the_persons_legal_name(): void
    {
        ['payer' => $guardian, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $signatureId = $this->paperSignature($minor, $as);
        $this->putScan($signatureId, self::PDF.random_bytes(500), $as)->assertStatus(200);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asGuardian] = $this->signedIn(person: $guardian);
        // The other adult of the household sees the young person's name and not their contact details.
        [, $asHouseholdAdult] = $this->signedIn([Permission::MembersAgreementSignatureView], person: $adult);

        foreach (['the person' => $asMinor, 'their guardian' => $asGuardian] as $who => $reader) {
            $this->assertSame('Paper Signer', $this->signatureOf($minor, $signatureId, $reader)['nameAsSigned'] ?? null, "Given to {$who}.");
            $this->callOperation('GET', $this->scanPath($signatureId), headers: $reader)->assertStatus(200);
        }
        $this->assertArrayNotHasKey('nameAsSigned', $this->signatureOf($minor, $signatureId, $asHouseholdAdult), 'The name as signed is the legal name.');
        $this->callOperation('GET', $this->scanPath($signatureId), headers: $asHouseholdAdult)->assertStatus(403)->assertJsonPath('error.permission', 'members.person.view');
    }

    public function test_an_integration_key_with_the_permission_keeps_a_scan_and_one_without_it_is_refused(): void
    {
        $this->freezeTime();
        $person = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $refused = $this->paperSignature($person, $as);
        $kept = $this->paperSignature($person, $as);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersAgreementSignatureView]);
        $able = KeysAlone::make($this->app, $this->people, [Permission::MembersAgreementSignatureEdit, Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);

        $this->putScan($refused, self::PDF.random_bytes(500), KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->putScan($kept, self::PDF.random_bytes(500), KeysAlone::headers($able))->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $kept)->assertJsonPath('hasScan', true);
        $this->assertNotNull($this->scanFile($kept)->encrypted_key);
        $this->assertSame('pdf', $this->scanFile($kept)->file_type->value);

        $this->putScan($refused, self::PDF.random_bytes(500), $as)->assertStatus(200)->assertJsonPath('id', $refused);
    }

    /**
     * Record a paper signature of a new agreement for a person, signed today, and give its id.
     *
     * @param  Person  $person  Whom it is for.
     * @param  array<string, string>  $as  The admin's headers.
     */
    private function paperSignature(Person $person, array $as): string
    {
        $agreement = $this->agreement();
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Paper Signer'];

        return (string) $this->callOperation('POST', $this->paperPath($person), $body, $as)->assertStatus(201)->json('items.0.id');
    }

    /**
     * One signature of a person's agreements, as a caller is given it in the list of them.
     *
     * @param  Person  $person  Whose agreements.
     * @param  string  $signatureId  The signature's id.
     * @param  array<string, string>  $headers  Who reads.
     * @return array<string, mixed>
     */
    private function signatureOf(Person $person, string $signatureId, array $headers): array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/agreements', headers: $headers)->assertStatus(200)->json('items');
        foreach ($items as $item) {
            foreach (is_array($item) && is_array($item['signatures'] ?? null) ? $item['signatures'] : [] as $signature) {
                if (is_array($signature) && ($signature['id'] ?? null) === $signatureId) {
                    return $signature;
                }
            }
        }
        $this->fail('The signature is not in the list.');
    }

    /**
     * Whether each signature of a page of a person's agreements has its scan, by the signature's id.
     *
     * @param  array<mixed>  $items  The page's items, as the answer gives them.
     * @return array<string, mixed>
     */
    private static function scansOf(array $items): array
    {
        $scans = [];
        foreach ($items as $item) {
            foreach (is_array($item) && is_array($item['signatures'] ?? null) ? $item['signatures'] : [] as $signature) {
                if (is_array($signature) && is_string($signature['id'] ?? null)) {
                    $scans[$signature['id']] = $signature['hasScan'] ?? null;
                }
            }
        }

        return $scans;
    }

    /**
     * Put a scan's bytes on a signature through the operation, from the tag the signature carries in its
     * person's list of agreements as the caller is given it.
     *
     * @param  string  $signatureId  The signature's id.
     * @param  string  $bytes  The scan.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function putScan(string $signatureId, string $bytes, array $headers): TestResponse
    {
        Once::flush();
        $person = (string) DB::table('people')->where('id', DB::table('agreement_signatures')->where('public_id', $signatureId)->value('person_id'))->value('public_id');
        $response = $this->callOperationWithBody('PUT', $this->scanPath($signatureId), $bytes, 'application/octet-stream', $this->withTagFoundIn('/api/v1/people/'.$person.'/agreements', $signatureId, $headers));
        $this->app->forgetInstance(SetSignatureScanRequest::class);
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * The path of the paper signatures of a person.
     *
     * @param  Person  $person  The person.
     */
    private function paperPath(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/paperSignatures';
    }

    /**
     * The path of a signature's scan.
     *
     * @param  string  $signatureId  The signature's id.
     */
    private function scanPath(string $signatureId): string
    {
        return '/api/v1/agreementSignatures/'.$signatureId.'/scan';
    }

    /**
     * The one file kept as a signature's scan.
     *
     * @param  string  $signatureId  The signature's id.
     */
    private function scanFile(string $signatureId): StoredFile
    {
        $owner = $this->stored(AgreementSignature::class)->where('public_id', $signatureId)->value('id');

        return $this->stored(StoredFile::class)->where('purpose', SignatureScans::PURPOSE)->where('owner_id', $owner)->sole();
    }

    /**
     * How many readings of a signature's scan the trail holds.
     *
     * @param  string  $signatureId  The signature's id.
     */
    private function scanReadings(string $signatureId): int
    {
        return DB::table('audit_entries')->where('type', 'sensitiveRead')->where('record_public_id', $signatureId)->where('operation_id', 'readSignatureScan')->count();
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }

    /**
     * A copy of the local disk plugin under a name of its own, writing to a folder of the test's own,
     * turned on as an admin would.
     */
    private function placeStorage(): InstalledPlugin
    {
        $name = 'Disk'.$this->ids->next()->value;
        $root = $this->newFolder('plugins');
        $folder = $this->newFolder('files');
        mkdir($root.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->instance(PluginFolders::class, new PluginFolders([$root], $this->app->make(LoggerInterface::class)));
        // The base's setUp may have made the registry already, with the application's own plugin folders.
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            $installed = $plugin->name() === $name ? $plugin : $installed;
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);

        return DB::transaction(function () use ($administration, $installed, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($installed, [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($changed, PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        });
    }

    /**
     * A new folder of the run's own, outside the application's folders.
     *
     * @param  string  $stem  Its name's stem.
     */
    private function newFolder(string $stem): string
    {
        $folder = sys_get_temp_dir().'/'.$stem.'-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);

        return (string) realpath($folder);
    }
}
