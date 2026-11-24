<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemWaitlistEntry;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key removes an entry from an item's waitlist (docs/design.md SVC-10, API-22, AUD-1): a key
 * given the permission removes any entry as an admin does, and the entry names the key and no person as who
 * ended it, with the key as its audit entry's actor. A repeat answers the entry as it stands. A key without
 * the permission is refused and the entry is left. A person's leave is unchanged and names the person, and so
 * does one by a personal token and one by the frontend's key beside a person's token. Until the migration
 * that keeps the key has run, a key is refused and a person's leave is taken.
 */
final class KeyLeaveItemWaitlistTest extends ItemWaitlistsTestCase
{
    /** What an admin, or a key, holds to remove another person's entry and read it. */
    private const array REMOVES = [Permission::MembersItemWaitlistEntryDelete, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView];

    public function test_a_key_removes_an_entry_and_the_entry_names_the_key_once(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $entry = $this->joined($this->fullItem(), $member);
        $made = KeysAlone::make($this->app, $this->people, self::REMOVES);
        $headers = KeysAlone::headers($made);

        $first = $this->leave($entry, $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('state', 'left');
        $second = $this->leave($entry, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the entry as it stands.');
        $this->assertSame([null, $made->key->id], $this->enders($entry));
        $this->assertActorIsTheKey($entry->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'item_waitlist_entries', $entry->id, 'ended', $member->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_leave_names_the_person(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $entry = $this->joined($this->fullItem(), $member);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->leave($entry, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->fresh($entry)->ended_at, 'The entry is left waiting.');
        [$admin, $as] = $this->signedIn(self::REMOVES);
        $this->leave($entry, $as)->assertStatus(200)->assertJsonPath('state', 'left');

        $this->assertSame([$admin->id, null], $this->enders($entry));
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $item = $this->fullItem();
        $first = $this->joined($item, $member);
        $second = $this->joined($item, $this->member());
        [, $token] = $this->signedInWithPersonalToken(person: $member);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $as] = $this->signedIn(self::REMOVES);

        $this->leave($first, $token)->assertSuccessful();
        $this->leave($second, [...$as, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(200);

        $this->assertSame([$member->id, null], $this->enders($first), 'A personal token leaves as its person.');
        $this->assertSame([$beside->id, null], $this->enders($second));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_leave_is_taken(): void
    {
        $this->freezeTime();
        $item = $this->fullItem();
        $first = $this->joined($item, $this->member());
        $second = $this->joined($item, $this->member());
        $made = KeysAlone::make($this->app, $this->people, self::REMOVES);
        [$admin, $as] = $this->signedIn(self::REMOVES);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE item_waitlist_entries DROP COLUMN ended_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->leave($first, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't remove people from an item's waitlist with an integration key until the update finishes.");
            $this->leave($second, $as)->assertStatus(200)->assertJsonPath('state', 'left');

            $this->assertNull($this->fresh($first)->ended_at);
            $this->assertSame($admin->id, $this->fresh($second)->ended_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
    }

    /**
     * Leave an entry through the API.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function leave(ItemWaitlistEntry $entry, array $headers): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/itemWaitlistEntries/'.$entry->public_id, headers: $headers);
    }

    /**
     * Who an entry records as having ended it: the person and the key.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     * @return array{0: ?int, 1: ?int}
     */
    private function enders(ItemWaitlistEntry $entry): array
    {
        $stored = $this->fresh($entry);

        return [$stored->ended_by_person_id, $stored->ended_by_integration_key_id];
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
