<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key corrects an instructor's times at a class (docs/design.md INS-2, API-22, AUD-1): a key
 * given the permission corrects an entry, and the entry names the key and no person, with the key as its
 * audit entry's actor. The same correction sent again leaves one entry, still the key's. The key is given
 * only to a reader who may see integration keys.
 */
final class KeyTimeEntryCorrectionTest extends TimeEntriesTestCase
{
    use KeyActs;

    /** What correcting an entry asks. */
    private const array CORRECTING = [Permission::MoneyTimeEntryCorrect, Permission::EventsTimeEntryView, Permission::MembersPersonView];

    public function test_a_key_corrects_an_entry_in_its_own_name_and_the_same_correction_again_leaves_one(): void
    {
        $this->freezeTime();
        [$event, $teacher] = $this->taughtClass();
        $made = KeysAlone::make($this->app, $this->people, [...self::CORRECTING, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $first = $this->correct($event, $teacher, $this->body($event), $headers)->assertStatus(200)->assertJsonPath('correction.correctedByIntegrationKey.id', $made->key->public_id);
        $second = $this->correct($event, $teacher, $this->body($event), $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The same correction answers the same.');
        $entry = $this->stored(EventTimeEntry::class)->where('event_id', $event->id)->where('person_id', $teacher->id)->sole();
        $this->assertSame([null, $made->key->id], [$entry->corrected_by_person_id, $entry->corrected_by_integration_key_id]);
        $this->assertActorIsTheKey($entry->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'event_time_entries', $entry->id, 'corrected', $teacher->id);
        [, $unseeing] = $this->treasurer();
        $listed = (array) $this->listed($event, $unseeing)->assertStatus(200)->json('items');
        $this->assertSame($made->key->public_id, $listed[0]['correction']['correctedByIntegrationKey']['id'] ?? null, 'Given to a reader who may not read keys.');
    }

    /**
     * A correction of a class's times to its scheduled ones.
     *
     * @param  Event  $event  The class.
     * @return array<string, string>
     */
    private function body(Event $event): array
    {
        return ['startedAt' => self::iso($event->starts_at), 'stoppedAt' => self::iso($event->ends_at), 'reason' => 'From the sign-in sheet.'];
    }
}
