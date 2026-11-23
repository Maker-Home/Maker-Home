<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\People\PersonMerger;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Catalogue\HookName;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Models\People\Person;
use App\Services\Announcements\AnnouncementBook;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\FakeActorContext;

/**
 * The announcements part's record passes the audit census (docs/design.md AUD-9, R51), a merge moves who
 * posted one, the read of the newest three that every home makes takes the same statements however many
 * are on record, and the part is no second broadcast system and no notification type (MSG-12): nothing in it
 * names a recipient or a message, nothing but the job that keeps the persistent places names a transport
 * or the plugins, and no hook names it.
 */
final class AnnouncementsCensusTest extends AnnouncementsTestCase
{
    public function test_the_announcement_declares_every_column_and_reference_and_its_table_has_no_default_or_acting_key(): void
    {
        $this->assertContains(Announcement::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([Announcement::class]));
        $this->assertContains('announcements', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['announcements']));
    }

    public function test_a_merge_moves_who_posted_an_announcement_to_the_person_kept(): void
    {
        $merged = $this->people->person();
        $kept = $this->people->person();
        $book = $this->app->make(AnnouncementBook::class);
        $posted = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => $book->post(new AnnouncementWriting('Notice of a merge', 'Open late.', null, CarbonImmutable::now('UTC')->addDay(), AnnouncementWebsiteVisibility::SignedIn, [], []), ActedBy::person($merged), static fn (Broadcast $broadcast): ?Refusal => null));
        $this->assertInstanceOf(Announcement::class, $posted);
        $id = $this->keep($posted)->public_id;

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame($kept->id, $this->announcement($id)->posted_by_person_id);
    }

    public function test_the_read_of_the_newest_three_takes_the_same_statements_however_many_are_on_record(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $member] = $this->signedIn();
        foreach (range(1, 3) as $first) {
            $this->announce($admin, ['websiteVisibility' => 'everyone'])->assertStatus(201);
        }
        $counted = [];
        foreach ([[], $member, $admin] as $headers) {
            $counted[] = $this->statements($headers);
        }
        foreach (range(1, 4) as $more) {
            $this->announce($admin, ['websiteVisibility' => 'everyone'])->assertStatus(201);
        }

        foreach ([[], $member, $admin] as $index => $headers) {
            $this->assertSame($counted[$index], $this->statements($headers), 'The homes\' read does not grow with the announcements on record.');
        }
    }

    public function test_nothing_in_the_part_sends_holds_a_recipient_or_names_a_plugin_and_no_hook_names_it(): void
    {
        $files = [];
        foreach (['app/Services/Announcements', 'app/Http/Controllers/Api/Announcements', 'app/Models/Announcements', 'app/Support/Announcements'] as $folder) {
            foreach (glob(base_path($folder).'/*.php') ?: [] as $file) {
                $files[$file] = (string) file_get_contents($file);
            }
        }
        $this->assertNotSame([], $files);
        foreach ($files as $file => $code) {
            // The persistent places are read and written through a transport, and nothing there sends a message.
            $keeps = basename($file) === 'PersistentPlaceKeeping.php';
            foreach ([...($keeps ? [] : ['Transport', 'PluginRegistry']), 'Models\\Notifications', 'BroadcastRecipients', 'BroadcastSending', 'BroadcastHandOver', 'OutgoingMessage'] as $named) {
                $this->assertStringNotContainsString($named, $code, basename($file).' names '.$named.': the broadcasts part sends, and nothing here.');
            }
        }
        foreach (HookName::cases() as $hook) {
            $this->assertStringNotContainsStringIgnoringCase('announcement', $hook->value);
        }
    }

    /**
     * How many statements the list of the three newest current announcements takes for a caller.
     *
     * @param  array<string, string>  $headers  The caller's headers; none for a visitor.
     */
    private function statements(array $headers): int
    {
        $this->callOperation('GET', '/api/v1/announcements?limit=3', headers: $headers)->assertStatus(200);
        $logging = DB::logging();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', '/api/v1/announcements?limit=3', headers: $headers)->assertStatus(200)->assertJsonCount(3, 'items');

            return count(DB::getQueryLog());
        } finally {
            DB::flushQueryLog();
            if (! $logging) {
                DB::disableQueryLog();
            }
        }
    }
}
