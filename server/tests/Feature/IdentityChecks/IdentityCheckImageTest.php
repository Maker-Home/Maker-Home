<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Contracts\RandomSource;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\IdentityChecks\IdentityDocumentKeep;
use App\Enums\Notifications\Audience;
use App\Models\Files\StoredFile;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\Permissions\RoleGrant;
use App\Services\Files\StoredFileKeys;
use App\Services\Files\StoredFiles;
use App\Services\IdentityChecks\IdentityDocumentImages;
use App\Services\IdentityChecks\IdentityDocumentNotices;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\Permissions\RoleGrantService;
use App\Support\IdentityChecks\IdentityCheckSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingLimitRecords;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The image of an identity document (docs/design.md SEC-35, MEM-18, D114, D123, PRM-14, AUD-2, SEC-17): it
 * is taken only while the setting keeps images, from the person or an admin who holds the permission to
 * keep identity documents, each recorded on the check, and kept encrypted through the storage plugin
 * under a key of its own, itself kept under a derived key of the images' own, which a replaced master key
 * encrypts again. A `HEAD` opens nothing. A new image takes the place of the check's earlier one. It is opened only with the
 * permission to open identity documents, which stands apart, or by the person, each behind a
 * reauthentication; every opening is recorded and announced, so the person is told, their own included.
 * No key, personal token, link or hand-over reaches one, and its bytes are in no answer but its own, no
 * table, no log and no hook.
 */
final class IdentityCheckImageTest extends IdentityChecksTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->keepImages();
    }

    public function test_an_image_is_kept_encrypted_through_the_storage_plugin_under_a_derived_key_of_its_own(): void
    {
        $person = $this->person();
        $admin = $this->staff(Level::Edit, [Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $admin);
        $mark = 'imageMark'.bin2hex(random_bytes(8));
        $image = $this->jpeg($mark);

        $kept = $this->putImage($check, $image, $this->signedIn($admin))->assertStatus(200);

        $this->assertSame('no-store', $kept->headers->get('Cache-Control'));
        $this->assertSame(['id', 'personId', 'documentType', 'checkedBy', 'checkedAt', 'hasImage'], array_keys((array) $kept->json()));
        $kept->assertJsonPath('id', $check->public_id)->assertJsonPath('hasImage', true);
        $file = $this->imageFile($check);
        $this->assertSame(['jpeg', strlen($image)], [$file->file_type->value, $file->size_bytes]);
        $this->assertNull($file->sha256, 'No fingerprint of the plain bytes is kept.');
        $this->assertNotNull($file->encrypted_key);
        $keyring = $this->app->make(Keyring::class);
        $this->assertSame(32, strlen($keyring->decrypt(IdentityDocumentImages::keyPurpose(), (string) $file->encrypted_key)), 'Its own key is kept under the images\' derived key.');
        $this->assertThrows(fn (): string => $keyring->decrypt(StoredFiles::keyPurpose(), (string) $file->encrypted_key), \Throwable::class);
        $this->assertSame([], $this->foldersHolding($mark), 'The plugin holds the image encrypted, never its plain bytes.');
        $this->assertNotSame([], glob($this->filesFolder.'/*/*/*') ?: [], 'The plugin holds it.');
        $this->callOperation('GET', $this->checksOf($person), headers: $this->signedIn($admin))->assertJsonPath('items.0.hasImage', true);
    }

    public function test_while_only_the_record_is_kept_no_image_is_taken(): void
    {
        $this->settings->set(IdentityCheckSettings::DOCUMENT_KEEP, IdentityDocumentKeep::Record->value);
        $person = $this->person();
        $admin = $this->staff(Level::Edit, [Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $admin);

        $this->putImage($check, $this->jpeg('x'), $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'imageNotKept');
        $this->putImage($check, $this->jpeg('x'), $this->signedIn($person))->assertStatus(422)->assertJsonPath('error.code', 'imageNotKept');

        $this->assertSame(0, $this->imageCount($check));
        $this->callOperation('GET', $this->checksOf($person), headers: $this->signedIn($admin))->assertJsonPath('items.0.hasImage', false);
    }

    public function test_the_person_and_an_admin_with_the_permission_apart_add_an_image_and_each_is_recorded_on_the_check_a_new_one_in_the_place_of_the_last(): void
    {
        $person = $this->person();
        $admin = $this->staff(Level::View, [Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $this->staff(Level::Edit));
        $last = (int) DB::table('audit_entries')->max('id');
        $lastJob = (int) DB::table('jobs')->max('id');

        $this->putImage($check, $this->jpeg('first'), $this->signedIn($person))->assertStatus(200)->assertJsonPath('hasImage', true);
        $first = $this->imageFile($check);
        $this->putImage($check, "\x89PNG\r\n\x1A\n".random_bytes(300), $this->signedIn($admin))->assertStatus(200);

        $second = $this->imageFile($check);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('png', $second->file_type->value);
        $this->assertSame(1, $this->imageCount($check), 'A check keeps one image.');
        $removals = DB::table('jobs')->where('id', '>', $lastJob)->pluck('payload')
            ->filter(static fn (mixed $payload): bool => str_contains((string) $payload, 'RemoveKeptFile') && str_contains(str_replace('\\/', '/', (string) $payload), $first->location));
        $this->assertCount(1, $removals, 'The replaced file is removed from its plugin.');
        $entries = DB::table('audit_entries')->where('id', '>', $last)->where('record_type', 'identityCheck')->where('record_public_id', $check->public_id)->orderBy('id')->get();
        $this->assertCount(2, $entries, 'Each image kept is recorded on the check.');
        foreach ([[$person, null, $first], [$admin, $first, $second]] as $index => [$who, $before, $after]) {
            $entry = $entries->get($index);
            $this->assertNotNull($entry);
            $this->assertSame(['change', 'updated', $who->public_id, 'setIdentityCheckImage'], [$entry->type, $entry->action, $entry->actor_person_id, $entry->operation_id]);
            $changes = [];
            foreach ((array) json_decode((string) $entry->changes, true) as $change) {
                $this->assertIsArray($change);
                $changes[(string) $change['field']] = [$change['before'] ?? null, $change['after'] ?? null];
            }
            $this->assertSame(['image' => [$before?->public_id, $after->public_id], 'personId' => [null, $person->public_id]], $changes, 'Who kept it, the file before and after, and whom it is for.');
        }
    }

    public function test_a_caller_without_the_permission_apart_a_stranger_a_key_a_personal_token_and_a_bad_file_add_none(): void
    {
        $person = $this->person();
        $admin = $this->staff(Level::Edit, [Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $admin);
        $image = $this->jpeg('refused');

        $nobody = $this->putImage($this->unknownId(), $image, $this->signedIn($this->person()))->assertStatus(404);
        foreach (['a viewer of members' => $this->staff(Level::View), 'a recorder of checks without the permission apart' => $this->staff(Level::Manage), 'a stranger' => $this->person()] as $who => $caller) {
            $this->assertSame($nobody->json(), $this->putImage($check, $image, $this->signedIn($caller))->assertStatus(404)->json(), "To {$who}, the check is answered as one that does not exist.");
        }
        $this->putImage($check, $image, $this->key([Permission::MembersIdentityCheckView, Permission::MembersPersonView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.identityDocument.set');
        $this->putImage($check, $image, $this->signedIn($person, TokenScope::PersonalToken))->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->putImage($check, $image, $this->signedIn($person, TokenScope::HandOver))->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $gif = 'GIF89a'.pack('vv', 2, 2)."\x80\0\0\0\0\0\xFF\xFF\xFF,\0\0\0\0\x02\0\x02\0\0\x02\x02D\x01\0;";
        $this->putImage($check, $gif, $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->putImage($check, '', $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->callOperationWithBody('PUT', $this->imageOf($check).'?type=jpeg', $image, 'application/octet-stream', $this->signedIn($admin))->assertStatus(400);

        $this->assertSame(0, $this->imageCount($check));
    }

    public function test_an_admin_opens_an_image_with_the_permission_apart_and_a_reauthentication_and_the_opening_is_recorded_and_told(): void
    {
        $person = $this->person();
        $recorder = $this->staff(Level::Edit, [Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $recorder);
        $image = $this->jpeg('opened');
        $this->putImage($check, $image, $this->signedIn($recorder))->assertStatus(200);
        $opener = $this->staff(Level::View, [Permission::MembersIdentityDocumentOpen]);
        $last = (int) DB::table('audit_entries')->max('id');

        $this->reauthentications->given = false;
        $this->callOperation('GET', $this->imageOf($check), headers: $this->signedIn($opener))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(['recent', 'readIdentityCheckImage', [$check->public_id]], [$this->reauthentications->asked[0][0]->value, $this->reauthentications->asked[0][1], $this->reauthentications->asked[0][2]]);
        $this->reauthentications->given = true;
        $read = $this->callOperation('GET', $this->imageOf($check), headers: $this->signedIn($opener))->assertStatus(200);

        $this->assertSame($image, $read->streamedContent());
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment;', (string) $read->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $read->headers->get('X-Content-Type-Options'));
        $entry = DB::table('audit_entries')->where('id', '>', $last)->where('type', 'sensitiveRead')->where('record_public_id', $check->public_id)->sole();
        $this->assertSame([$opener->public_id, 'readIdentityCheckImage', 'identityCheck'], [$entry->actor_person_id, $entry->operation_id, $entry->record_type], 'The refused opening records nothing, and the opening one entry: who, and whose check.');
        $this->assertSame([['personId' => $person->public_id, 'identityCheckId' => $check->public_id]], $this->announced(HookName::IdentityDocumentOpened));
    }

    public function test_an_admin_who_records_checks_without_the_permission_apart_opens_none_and_is_answered_as_for_no_image(): void
    {
        $person = $this->person();
        $recorder = $this->staff(Level::Manage, [Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $recorder);
        $this->putImage($check, $this->jpeg('closed'), $this->signedIn($recorder))->assertStatus(200);
        $withNone = $this->checkOf($person, $recorder);
        $opener = $this->signedIn($this->staff(Level::View, [Permission::MembersIdentityDocumentOpen]));

        $refused = $this->callOperation('GET', $this->imageOf($check), headers: $this->signedIn($recorder))->assertStatus(404);
        $none = $this->callOperation('GET', $this->imageOf($withNone), headers: $opener)->assertStatus(404);

        $this->assertSame($refused->json(), $none->json());
        $this->assertSame($refused->json(), $this->callOperation('GET', $this->imageOf($this->unknownId()), headers: $opener)->assertStatus(404)->json());
        $this->assertSame([], $this->announced(HookName::IdentityDocumentOpened));
    }

    public function test_a_person_opens_their_own_only_after_a_reauthentication_and_is_told_of_it_too(): void
    {
        $person = $this->person();
        $check = $this->checkOf($person, $this->staff(Level::Edit));
        $image = $this->jpeg('own');
        $this->putImage($check, $image, $this->signedIn($person))->assertStatus(200);

        $this->reauthentications->given = false;
        $this->callOperation('GET', $this->imageOf($check), headers: $this->signedIn($person))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $read = $this->callOperation('GET', $this->imageOf($check), headers: $this->signedIn($person))->assertStatus(200);

        $this->assertSame($image, $read->streamedContent());
        $this->assertSame(1, DB::table('audit_entries')->where('type', 'sensitiveRead')->where('record_public_id', $check->public_id)->where('actor_person_id', $person->public_id)->count(), 'The person\'s own opening is recorded.');
        $this->assertSame([['personId' => $person->public_id, 'identityCheckId' => $check->public_id]], $this->announced(HookName::IdentityDocumentOpened));
        $this->callOperation('GET', $this->imageOf($check), headers: $this->signedIn($this->person()))->assertStatus(404);
    }

    public function test_the_person_is_told_of_an_opening_on_a_notice_that_cannot_be_switched_off(): void
    {
        $entry = null;
        foreach ($this->app->make(NotificationCatalogue::class)->all() as $declared) {
            $entry = $declared->key === IdentityDocumentNotices::OPENED ? $declared : $entry;
        }

        $this->assertNotNull($entry);
        $this->assertSame([HookName::IdentityDocumentOpened, PersonOfHook::class, Audience::Person, false], [$entry->hook, $entry->receivers, $entry->audience, $entry->canBeTurnedOff]);
    }

    public function test_no_key_personal_token_link_or_hand_over_reaches_an_image(): void
    {
        $person = $this->person();
        $check = $this->checkOf($person, $this->staff(Level::Edit));
        $this->putImage($check, $this->jpeg('reach'), $this->signedIn($person))->assertStatus(200);

        $this->callOperation('GET', $this->imageOf($check), headers: $this->key([Permission::MembersIdentityCheckView, Permission::MembersPersonView]))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.identityDocument.open');
        foreach ([TokenScope::PersonalToken, TokenScope::HandOver, TokenScope::PayLink, TokenScope::ManageRegistrationLink] as $scope) {
            $this->callOperation('GET', $this->imageOf($check), headers: $this->signedIn($person, $scope))->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
        $this->assertTrue(Permission::MembersIdentityDocumentOpen->personOnly());
        $this->assertSame([], $this->announced(HookName::IdentityDocumentOpened));
    }

    public function test_an_images_bytes_are_in_no_list_include_table_log_or_hook(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(IdentityDocumentImages::class);
        $person = $this->person();
        $admin = $this->staff(Level::Edit, [Permission::MembersIdentityDocumentOpen, Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $admin);
        $mark = 'imageMark'.bin2hex(random_bytes(8));
        $as = $this->signedIn($admin);

        $set = $this->putImage($check, $this->jpeg($mark), $as)->assertStatus(200);
        $this->callOperation('GET', $this->imageOf($check), headers: $as)->assertStatus(200);
        $list = $this->callOperation('GET', $this->checksOf($person), headers: $as)->assertStatus(200);
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=identityChecks', headers: $as)->assertStatus(200);

        $read->assertJsonPath('included.identityChecks.items.0.hasImage', true);
        foreach ([$set, $list, $read] as $answer) {
            $this->assertStringNotContainsString($mark, (string) $answer->getContent());
        }
        $this->assertTrue($log->has('info', 'Identity document image opened'));
        $this->assertStringNotContainsString($mark, json_encode($log->entries(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($mark, json_encode($this->hooks->announced, JSON_THROW_ON_ERROR));
        $tables = array_values(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all());
        $this->assertContains('jobs', $tables);
        $this->assertFalse(TableText::anyHolds($tables, $mark), 'No column of any table holds the image: not the trail, not a job.');
    }

    public function test_each_relationship_and_a_holder_limited_to_a_list_are_answered_as_for_a_check_that_does_not_exist_on_both_operations(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian, 'minor' => $ward] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $keeper = $this->signedIn($this->staff(Level::View, [Permission::MembersIdentityDocumentSet]));
        $checks = [];
        foreach ([$payer, $adult, $minor, $ward] as $subject) {
            $checks[$subject->id] = $this->checkOf($subject, $this->staff(Level::Edit));
            $this->putImage($checks[$subject->id], $this->jpeg('kin'), $keeper)->assertStatus(200);
        }
        $listId = $this->ids->next()->value;
        $records = new HoldingLimitRecords;
        $records->add(HoldingLimitType::MailingList, static fn (string $recordId): bool => $recordId === $listId);
        $this->app->instance(HoldingLimitRecords::class, $records);
        $this->app->forgetInstance(RoleGrantService::class);
        $limited = $this->person();
        $role = $this->role(['members' => 'manage', 'messages' => 'manage'], [Permission::MembersIdentityDocumentOpen, Permission::MembersIdentityDocumentSet]);
        $this->assertInstanceOf(RoleGrant::class, $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($limited, $role, null, null, new HoldingLimit(HoldingLimitType::MailingList, $listId))));
        $last = (int) DB::table('audit_entries')->max('id');

        $cases = ['the payer of the household' => [$payer, $adult], 'another adult of the household' => [$adult, $payer], 'a young person of the household' => [$minor, $payer], 'a guardian' => [$guardian, $ward], 'a holder limited to a list' => [$limited, $payer]];
        foreach ($cases as $case => [$caller, $subject]) {
            $as = $this->signedIn($caller);
            $missingRead = $this->callOperation('GET', $this->imageOf($this->unknownId()), headers: $as)->assertStatus(404);
            $missingSet = $this->putImage($this->unknownId(), $this->jpeg('kin'), $as)->assertStatus(404);
            $this->assertSame($missingRead->json(), $this->callOperation('GET', $this->imageOf($checks[$subject->id]), headers: $as)->assertStatus(404)->json(), "To {$case}, opening.");
            $this->assertSame($missingSet->json(), $this->putImage($checks[$subject->id], $this->jpeg('kin'), $as)->assertStatus(404)->json(), "To {$case}, keeping.");
        }

        $this->assertSame([], $this->announced(HookName::IdentityDocumentOpened));
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->where('record_type', 'identityCheck')->count(), 'Nothing is opened or kept.');
    }

    public function test_an_images_own_key_is_encrypted_again_under_a_replaced_master_key(): void
    {
        $random = $this->app->make(RandomSource::class);
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $person = $this->person();
        $admin = $this->staff(Level::View, [Permission::MembersIdentityDocumentOpen, Permission::MembersIdentityDocumentSet]);
        $as = $this->signedIn($admin);
        $check = $this->checkOf($person, $admin);
        $image = $this->jpeg('rekey');
        $this->useKeyring(new Keyring($retired, [], $random));
        $this->putImage($check, $image, $as)->assertStatus(200);
        $file = $this->imageFile($check);
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $keys = $this->app->make(StoredFileKeys::class);

        $named = array_map(static fn (StoredSecret $secret): string => $secret->id, iterator_to_array($keys->underOldKeys(), false));
        $this->assertContains($file->public_id, $named, 'The image\'s key is named as under old keys.');
        $this->assertTrue($this->asSomeone(fn (): bool => DB::transaction(static fn (): bool => $keys->reencrypt(new StoredSecret($file->public_id, StoredSecret::keysOf((string) $file->encrypted_key))))));

        $this->useKeyring(new Keyring($current, [], $random));
        $read = $this->callOperation('GET', $this->imageOf($check), headers: $as)->assertStatus(200);
        $this->assertSame($image, $read->streamedContent(), 'It opens with the current master key alone.');
    }

    public function test_a_head_of_an_image_is_answered_as_not_found_and_records_and_tells_nothing(): void
    {
        $person = $this->person();
        $admin = $this->staff(Level::View, [Permission::MembersIdentityDocumentOpen, Permission::MembersIdentityDocumentSet]);
        $check = $this->checkOf($person, $admin);
        $this->putImage($check, $this->jpeg('head'), $this->signedIn($admin))->assertStatus(200);
        $last = (int) DB::table('audit_entries')->max('id');

        $head = $this->call('HEAD', $this->imageOf($check), [], [], [], $this->transformHeadersToServerVars($this->signedIn($admin)));
        $patch = $this->call('PATCH', $this->imageOf($check), [], [], [], $this->transformHeadersToServerVars($this->signedIn($admin)));

        $this->assertSame([404, 404], [$head->getStatusCode(), $patch->getStatusCode()], 'A HEAD is answered as a method the path does not take.');
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->where('type', 'sensitiveRead')->count());
        $this->assertSame([], $this->announced(HookName::IdentityDocumentOpened));
    }

    /**
     * Use a keyring in place of the run's, and forget what was made with the one before.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
        foreach ([StoredFiles::class, StoredFileKeys::class, IdentityDocumentImages::class, PersonIdentityChecksInclude::class] as $made) {
            $this->app->forgetInstance($made);
        }
    }

    /**
     * The one file kept as a check's image.
     *
     * @param  IdentityCheck  $check  The check.
     */
    private function imageFile(IdentityCheck $check): StoredFile
    {
        return $this->stored(StoredFile::class)->where('purpose', IdentityDocumentImages::PURPOSE)->where('owner_id', $check->id)->sole();
    }

    /**
     * How many files a check keeps as its image.
     *
     * @param  IdentityCheck  $check  The check.
     */
    private function imageCount(IdentityCheck $check): int
    {
        return $this->stored(StoredFile::class)->where('purpose', IdentityDocumentImages::PURPOSE)->where('owner_id', $check->id)->count();
    }

    /**
     * The files under the test's store of files whose bytes hold a mark.
     *
     * @param  string  $mark  The mark.
     * @return list<string>
     */
    private function foldersHolding(string $mark): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->filesFolder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $mark)) {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }
}
