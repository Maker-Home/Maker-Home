<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemWaitlistEntry;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key removes an entry from an item's waitlist (docs/design.md SVC-10, API-22, AUD-1): a key
 * given the permission removes any entry as an admin does, and the entry names the key and no person as who
 * ended it, with the key as its audit entry's actor. A repeat answers the entry as it stands.
 */
final class KeyLeaveItemWaitlistTest extends ItemWaitlistsTestCase
{
    /** What an admin, or a key, holds to remove another person's entry and read it. */
    private const array REMOVES = [Permission::MembersItemWaitlistEntryDelete, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView];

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
