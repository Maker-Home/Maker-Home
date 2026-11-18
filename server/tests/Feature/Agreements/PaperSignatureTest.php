<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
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

/**
 * An agreement signed on paper, recorded by an admin with its scan (docs/design.md AGR-2, AGR-7, AGR-8,
 * SEC-10, SEC-17, AUD-2): it is one more signature, with the place `paper`, the day on the paper and the
 * name written there, against any version and any day up to today, announced as any other and recorded
 * in the trail as the admin's act; a child's names a guardian on record. Its scan, a PDF, a JPEG or a PNG,
 * is kept encrypted, once, and never replaced; it is read back as an attachment nothing may store by
 * whoever reads the person's agreements, and each reading is a sensitive read. Anyone else is answered
 * as for a signature that does not exist.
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
        [$admin, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        $days = $this->app->make(MembershipDays::class);
        $lastWeek = $days->dayOf($this->now()->modify('-7 days'));

        $response = $this->callOperation('POST', $this->paperPath($person), ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'signedOn' => $lastWeek, 'nameAsSigned' => 'Paper Signer'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'personId', 'agreementKey', 'versionNumber', 'guardianPersonId', 'place', 'nameAsSigned', 'signedAt', 'voided', 'hasScan'], array_keys((array) $response->json()));
        $response->assertJsonPath('personId', $person->public_id)->assertJsonPath('versionNumber', 1)->assertJsonPath('place', 'paper')->assertJsonPath('nameAsSigned', 'Paper Signer')->assertJsonPath('guardianPersonId', null);
        $signatureId = (string) $response->json('id');
        $signature = $this->stored(AgreementSignature::class)->where('public_id', $signatureId)->sole();
        $this->assertSame($lastWeek, $days->dayOf($signature->signed_at), 'The day on the paper is its moment.');
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'signatureId', $signatureId));
        $entry = DB::table('audit_entries')->where('record_type', 'agreementSignature')->where('record_public_id', $signatureId)->sole();
        $this->assertSame(['created', 'recordPaperSignature', $admin->public_id], [$entry->action, $entry->operation_id, $entry->actor_person_id], 'Who recorded it, and when, is in the trail.');
        $this->assertTrue($this->signatures->isCurrent($person, $agreement, $this->now()));

        $this->callOperation('POST', $this->paperPath($person), ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'signedOn' => $days->today(), 'nameAsSigned' => 'Paper Signer'], $as)
            ->assertStatus(201)->assertJsonPath('versionNumber', 1);
        $this->callOperation('POST', $this->paperPath($person), ['agreementKey' => $agreement->key, 'versionNumber' => 2, 'signedOn' => $lastWeek, 'nameAsSigned' => 'Paper Signer'], $as)
            ->assertStatus(201)->assertJsonPath('versionNumber', 2);
        $this->assertSame(3, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->where('place', 'paper')->count(), 'Any version is taken for any day up to today: the paper is the evidence.');
    }

    public function test_a_day_after_today_is_refused_and_today_is_taken(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        $days = $this->app->make(MembershipDays::class);
        $body = ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'nameAsSigned' => 'Paper Signer'];

        $this->callOperation('POST', $this->paperPath($person), [...$body, 'signedOn' => $days->dayOf($this->now()->modify('+1 day'))], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signedOn']]]);
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'signedOn' => 'yesterday'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signedOn']]]);
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());

        $this->callOperation('POST', $this->paperPath($person), [...$body, 'signedOn' => $days->today()], $as)->assertStatus(201);
        $this->assertTrue($this->signatures->isCurrent($person, $agreement, $this->now()), 'One signed today counts at once.');
    }

    public function test_a_childs_paper_names_a_guardian_on_record_and_no_one_else(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $stranger = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        $days = $this->app->make(MembershipDays::class);
        $body = ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'signedOn' => $days->today(), 'nameAsSigned' => 'Paper Guardian'];

        $this->callOperation('POST', $this->paperPath($minor), $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $this->callOperation('POST', $this->paperPath($minor), [...$body, 'guardianPersonId' => $stranger->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $this->callOperation('POST', $this->paperPath($minor), [...$body, 'guardianPersonId' => $this->unknownId()->value], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['guardianPersonId']]]);
        $this->callOperation('POST', $this->paperPath($stranger), [...$body, 'guardianPersonId' => $guardian->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('person_id', [$minor->id, $stranger->id])->count());

        $this->callOperation('POST', $this->paperPath($minor), [...$body, 'guardianPersonId' => $guardian->public_id], $as)
            ->assertStatus(201)->assertJsonPath('personId', $minor->public_id)->assertJsonPath('guardianPersonId', $guardian->public_id)->assertJsonPath('place', 'paper');
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));
    }

    public function test_an_unknown_agreement_or_version_an_undeclared_field_a_caller_without_the_permission_and_a_personal_token_are_refused(): void
    {
        $agreement = $this->agreement();
        [$person, $asThemselves] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        [, $asViewer] = $this->signedIn([Permission::MembersAgreementView]);
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken);
        $today = $this->app->make(MembershipDays::class)->today();
        $body = ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'signedOn' => $today, 'nameAsSigned' => 'Paper Signer'];

        $this->callOperation('POST', $this->paperPath($person), [...$body, 'agreementKey' => 'noSuchAgreement'], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'versionNumber' => 7], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'place' => 'portal'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['place']]]);
        $this->callOperation('POST', $this->paperPath($person), [...$body, 'nameAsSigned' => ' '], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['nameAsSigned']]]);
        $this->callOperation('POST', $this->paperPath($person), $body, $asThemselves)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.agreement.recordPaper');
        $this->callOperation('POST', $this->paperPath($person), $body, $asViewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $this->paperPath($person), $body, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/paperSignatures', $body, $as)->assertStatus(404);

        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
    }

    public function test_a_repeat_with_the_same_idempotency_key_records_once(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        $headers = [...$as, 'Idempotency-Key' => 'paper-'.$this->unknownId()->value];
        $body = ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Paper Signer'];

        $first = $this->callOperation('POST', $this->paperPath($person), $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', $this->paperPath($person), $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
    }

    public function test_a_scan_is_kept_encrypted_once_never_replaced_and_read_back_as_an_attachment_never_stored(): void
    {
        [$person, $asThemselves] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        $signatureId = $this->paperSignature($person, $as);
        $scan = self::PDF.random_bytes(3000);

        $kept = $this->putScan($signatureId, $scan, $as)->assertStatus(200);

        $this->assertSame('no-store', $kept->headers->get('Cache-Control'));
        $this->assertSame(['agreementSignatureId', 'personId', 'type', 'sizeBytes', 'keptAt'], array_keys((array) $kept->json()));
        $this->assertSame([$signatureId, $person->public_id, 'pdf', strlen($scan)], [$kept->json('agreementSignatureId'), $kept->json('personId'), $kept->json('type'), $kept->json('sizeBytes')]);
        $file = $this->scanFile($signatureId);
        $this->assertNotNull($file->encrypted_key, 'A scan is kept encrypted.');

        $this->putScan($signatureId, self::PDF.random_bytes(100), $as)->assertStatus(409)->assertJsonPath('error.code', 'scanNotTaken');
        $this->assertSame($file->id, $this->scanFile($signatureId)->id, 'The scan kept first stays, and no second is kept.');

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
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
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
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        $person = $this->people->person();

        $this->putScan($this->paperSignature($person, $as), "\xFF\xD8\xFF\xE0".random_bytes(400), $as)->assertStatus(200)->assertJsonPath('type', 'jpeg');
        $this->putScan($this->paperSignature($person, $as), "\x89PNG\r\n\x1A\n".random_bytes(400), $as)->assertStatus(200)->assertJsonPath('type', 'png');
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

    public function test_a_scan_is_not_found_for_a_caller_who_may_not_see_the_person_and_is_set_only_with_the_permission(): void
    {
        [$person, $asThemselves] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MembersAgreementRecordPaper]);
        [, $asStranger] = $this->signedIn();
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $person);
        $signatureId = $this->paperSignature($person, $as);
        $this->putScan($signatureId, self::PDF.random_bytes(500), $as)->assertStatus(200);

        $hidden = $this->callOperation('GET', $this->scanPath($signatureId), headers: $asStranger)->assertStatus(404);
        $this->assertSame($hidden->getContent(), $this->callOperation('GET', $this->scanPath($this->unknownId()->value), headers: $asStranger)->assertStatus(404)->getContent());
        $this->callOperation('GET', $this->scanPath($signatureId), headers: $personal)->assertStatus(200);
        $this->putScan($signatureId, self::PDF.random_bytes(500), $asThemselves)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->putScan($signatureId, self::PDF.random_bytes(500), $personal)->assertStatus(403);
        $this->assertSame(1, $this->scanReadings($signatureId), 'A refused reading records nothing.');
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
        $body = ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Paper Signer'];

        return (string) $this->callOperation('POST', $this->paperPath($person), $body, $as)->assertStatus(201)->json('id');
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
     * Put a scan's bytes on a signature through the operation.
     *
     * @param  string  $signatureId  The signature's id.
     * @param  string  $bytes  The scan.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function putScan(string $signatureId, string $bytes, array $headers): TestResponse
    {
        Once::flush();
        $response = $this->callOperationWithBody('PUT', $this->scanPath($signatureId), $bytes, 'application/octet-stream', $headers);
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
