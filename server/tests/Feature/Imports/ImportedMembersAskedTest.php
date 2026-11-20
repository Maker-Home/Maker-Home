<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonMerger;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\WordingVersion;
use App\Jobs\Imports\AskImportedMembers;
use App\Models\Documents\Document;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Audit\MigrationWindow;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Imports\ImportedMemberNoticesTable;
use App\Services\Imports\ImportedMembersAsked;
use App\Services\Imports\ImportedMembersNotices;
use App\Services\Imports\ImportsReferenceHolder;
use App\Support\ActedBy;
use App\Support\Imports\ImportSettings;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\WaiverFixture;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * Asking each member brought by the import for a waiver not on file and for their ID check
 * (docs/design.md MIG-24, MEM-18, AGR-8, NTF-3), through the daily job as the schedule runs it: an
 * imported member in good standing without the waiver is told once with a link to sign its current
 * version, and one with it on file is told nothing of it; one with no ID check on record is told once; a
 * member made here is told nothing; reminders come the setting's days apart and stop at its count; one who
 * signs, whose ID is checked or whose membership lapses is told nothing more; a person under 18 and their
 * guardian each get words of their own; a second run on the same day sends nothing; a merge moves what was
 * sent; and before the migration the job asks nobody. While the setting that turns asking on is off, a
 * run sends and writes nothing, and turned on again the reminders go on from where they were; a notice the
 * transport could not take is sent at the next run and counted once.
 */
final class ImportedMembersAskedTest extends MembershipsTestCase
{
    /** The frontend's address the link is built on. */
    private const string FRONTEND = 'https://members.example.org';

    /** A day, counted from the start, after the grace of a membership the fixture paid in good standing. */
    private const int PAST_GRACE = 20 + MembershipFixture::GRACE_DAYS + 2;

    private RecordingNotifier $notifier;

    private WaiverFixture $waivers;

    private Document $waiver;

    private CarbonImmutable $start;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
        $this->settings->set(SystemSettings::ORGANIZATION_NAME, 'Sample Space');
        $this->notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
        $this->waivers = $this->app->make(WaiverFixture::class);
        $this->waiver = $this->waivers->waiver();
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $this->waiver->public_id);
        $this->settings->set(ImportSettings::ASKING_ENABLED, true);
        $this->start = CarbonImmutable::now();
    }

    public function test_while_asking_is_off_nobody_is_sent_anything_and_nothing_is_written(): void
    {
        $this->settings->set(ImportSettings::ASKING_ENABLED, false);
        $person = $this->imported();

        $this->runOn(0);

        $this->assertSame([], $this->toldOf($person));
        $this->assertSame(0, DB::table('imported_member_notices')->where('person_id', $person->id)->count());
        $this->settings->set(ImportSettings::ASKING_ENABLED, true);
        $this->runOn(0);
        $this->assertCount(2, $this->toldOf($person), 'Turned on, it sends.');
    }

    public function test_turned_off_and_on_again_the_reminders_go_on_from_where_they_were(): void
    {
        $person = $this->imported();
        $this->runOn(0);
        $this->runOn(7);

        $this->settings->set(ImportSettings::ASKING_ENABLED, false);
        $this->runOn(14);
        $this->runOn(21);
        $this->assertCount(2, $this->toldOf($person, ImportedMembersNotices::WAIVER_ASKED), 'Nothing while off.');
        $this->settings->set(ImportSettings::ASKING_ENABLED, true);
        $this->runOn(22);
        $this->runOn(23);

        $told = $this->notifier->sent;
        $origins = array_column(array_filter($told, static fn (array $sent): bool => $sent['target']->recipient->person?->id === $person->id && $sent['key'] === ImportedMembersNotices::WAIVER_ASKED), 'origin');
        $this->assertSame([1, 2, 3], array_map(static fn (string $origin): int => (int) substr($origin, (int) strrpos($origin, '.') + 1), $origins), 'The third notice follows the second, sent once.');
    }

    public function test_a_notice_the_transport_could_not_take_is_sent_again_at_the_next_run_and_counted_once(): void
    {
        $recorded = $this->notifier;
        $waiting = new class($recorded) implements Notifier
        {
            /** Whether the next send is refused as waiting. */
            public bool $wait = true;

            /**
             * @param  RecordingNotifier  $recorded  Keeps what is handed over once the transport takes it.
             */
            public function __construct(private readonly RecordingNotifier $recorded) {}

            /**
             * Refuse the first send as waiting, then keep each.
             *
             * @param  string  $key  The notice's key.
             * @param  NotificationTarget  $target  The recipient and the values.
             * @param  string  $origin  What caused it.
             *
             * @throws MessageNotYetSent The first time.
             */
            #[\Override]
            public function send(string $key, NotificationTarget $target, string $origin): void
            {
                if ($this->wait) {
                    $this->wait = false;

                    throw new MessageNotYetSent('The transport could not take it now.');
                }
                $this->recorded->send($key, $target, $origin);
            }
        };
        $this->app->instance(Notifier::class, $waiting);
        $this->app->forgetInstance(ImportedMembersAsked::class);
        $person = $this->imported();
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, '');

        $this->runOn(0);
        $this->assertSame(0, DB::table('imported_member_notices')->where('person_id', $person->id)->count());
        $this->runOn(1);

        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
        $this->assertSame([1], DB::table('imported_member_notices')->where('person_id', $person->id)->pluck('number')->all());
    }

    public function test_an_imported_member_without_the_waiver_is_told_once_with_the_link(): void
    {
        $person = $this->imported();

        $this->runOn(0);

        $told = $this->toldOf($person, ImportedMembersNotices::WAIVER_ASKED);
        $this->assertCount(1, $told);
        $version = $this->app->make(AgreementDocuments::class)->currentVersions([$this->waiver])[$this->waiver->id];
        $link = self::FRONTEND.'/portal/agreements/'.$this->waiver->public_id.'/versions/'.$version->number;
        $this->assertSame($link, $told[0]->parameters[ImportedMembersNotices::SIGN_LINK]);
        $entry = $this->app->make(NotificationCatalogue::class)->find(ImportedMembersNotices::WAIVER_ASKED);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
        $this->assertSame("Hello {$person->display_name}. Sample Space keeps the waiver on file for every member, and yours is not on file yet. Sign it here: {$link}", $this->filled((string) $entry->defaultWording(WordingVersion::Long)->body, $told[0]));
    }

    public function test_an_imported_member_with_the_waiver_on_file_is_told_nothing_of_it(): void
    {
        $person = $this->imported();
        $this->waivers->sign($this->waiver, $person);

        $this->runOn(0);

        $this->assertSame([], $this->toldOf($person, ImportedMembersNotices::WAIVER_ASKED));
    }

    public function test_an_imported_member_with_no_id_check_is_told_once(): void
    {
        $person = $this->imported();

        $this->runOn(0);

        $told = $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED);
        $this->assertCount(1, $told);
        $entry = $this->app->make(NotificationCatalogue::class)->find(ImportedMembersNotices::IDENTITY_CHECK_ASKED);
        $this->assertNotNull($entry);
        $this->assertSame("Hello {$person->display_name}. Sample Space checks every member's ID once, in person. Bring a photo ID the next time you are at the space and ask for your ID check.", $this->filled((string) $entry->defaultWording(WordingVersion::Long)->body, $told[0]));
    }

    public function test_a_member_made_here_is_told_nothing(): void
    {
        $person = $this->people->person();
        $this->fixture->inGoodStanding(holder: $person);

        $this->runOn(0);

        $this->assertSame([], $this->toldOf($person));
    }

    public function test_the_reminders_come_the_settings_days_apart_and_stop_at_its_count(): void
    {
        $this->settings->set(ImportSettings::REMINDER_DAYS, 3);
        $this->settings->set(ImportSettings::REMINDER_COUNT, 3);
        $person = $this->imported();

        foreach ([0, 1, 2] as $day) {
            $this->runOn($day);
        }
        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::WAIVER_ASKED), 'Nothing before the days have passed.');
        $this->runOn(3);
        $this->runOn(5);
        $this->assertCount(2, $this->toldOf($person, ImportedMembersNotices::WAIVER_ASKED));
        $this->runOn(6);
        $this->runOn(9);
        $this->runOn(12);
        $this->assertCount(3, $this->toldOf($person, ImportedMembersNotices::WAIVER_ASKED), 'No more than the count.');
        $this->assertCount(3, $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
    }

    public function test_one_who_signs_whose_id_is_checked_or_whose_membership_lapses_is_told_nothing_more(): void
    {
        $signs = $this->imported();
        $checked = $this->imported();
        $lapses = $this->imported();
        $this->runOn(0);

        $this->waivers->sign($this->waiver, $signs);
        $this->app->make(IdentityChecks::class)->record($checked, IdentityDocumentType::governmentIds()[0], ActedBy::person($this->people->person(50)));
        $this->runOn(7);

        $this->assertCount(1, $this->toldOf($signs, ImportedMembersNotices::WAIVER_ASKED));
        $this->assertCount(2, $this->toldOf($signs, ImportedMembersNotices::IDENTITY_CHECK_ASKED), 'Reminded of what is still lacking.');
        $this->assertCount(1, $this->toldOf($checked, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
        $before = count($this->toldOf($lapses));
        $this->runOn(self::PAST_GRACE);
        $this->runOn(self::PAST_GRACE + 7);
        $this->assertCount($before, $this->toldOf($lapses), 'Nothing once lapsed.');
    }

    public function test_a_person_under_18_and_their_guardian_each_get_their_own_words(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->fixture->inGoodStanding(holder: $minor);
        $this->brought($minor);

        $this->runOn(0);

        $this->assertSame([], $this->toldOf($minor, ImportedMembersNotices::WAIVER_ASKED));
        $own = $this->toldOf($minor, ImportedMembersNotices::WAIVER_ASKED_MINOR);
        $this->assertCount(1, $own);
        $this->assertSame('', $own[0]->parameters[ImportedMembersNotices::NO_GUARDIAN]);
        $forChild = $this->toldOf($guardian, ImportedMembersNotices::WAIVER_ASKED_GUARDIAN);
        $this->assertCount(1, $forChild);
        $this->assertSame($minor->display_name, $forChild[0]->parameters[ImportedMembersNotices::CHILD]);
        $this->assertStringStartsWith(self::FRONTEND.'/portal/profile/children/'.$minor->public_id.'/agreements/'.$this->waiver->public_id.'/versions/', $forChild[0]->parameters[ImportedMembersNotices::SIGN_LINK]);
    }

    public function test_a_second_run_on_the_same_day_sends_nothing(): void
    {
        $person = $this->imported();
        $this->runOn(0);
        $sent = count($this->notifier->sent);

        $this->runOn(0);

        $this->assertCount(2, $this->toldOf($person));
        $this->assertCount($sent, $this->notifier->sent);
    }

    public function test_a_merge_moves_what_was_sent(): void
    {
        $kept = $this->people->person();
        $merged = $this->imported();
        $this->runOn(0);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, DB::table('imported_member_notices')->where('person_id', $merged->id)->count());
        $this->assertSame(2, DB::table('imported_member_notices')->where('person_id', $kept->id)->count());
    }

    public function test_before_the_migration_the_job_asks_nobody_and_a_merge_moves_nothing(): void
    {
        $kept = $this->imported();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE imported_member_notices');
            });
            $this->app->instance(ImportedMemberNoticesTable::class, new ImportedMemberNoticesTable($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(ImportedMembersAsked::class);
            $this->app->forgetInstance(ImportsReferenceHolder::class);
            $other = $this->imported();

            $this->assertSame(0, $this->app->make(ImportedMembersAsked::class)->ask());
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $other));
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(ImportedMemberNoticesTable::class);
        }
    }

    public function test_the_job_is_scheduled_daily_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(AskImportedMembers::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === AskImportedMembers::key()));
        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
    }

    /**
     * A member in good standing whose record came from the import.
     */
    private function imported(): Person
    {
        $person = $this->people->person();
        $this->fixture->inGoodStanding(holder: $person);
        $this->brought($person);

        return $person;
    }

    /**
     * Link a person from an import source of the test's own, as the move brings them.
     *
     * @param  Person  $person  The person.
     */
    private function brought(Person $person): void
    {
        DB::transaction(static function () use ($person): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();
        });
    }

    /**
     * Run the job as the schedule runs it, some days after the test's start.
     *
     * @param  int  $days  How many days on; 0 runs now.
     */
    private function runOn(int $days): void
    {
        $this->travelTo($days === 0 ? CarbonImmutable::now() : $this->start->addDays($days));
        $this->app->call([new AskImportedMembers, 'handle']);
    }

    /**
     * The notices sent to a person, of one key or of every key, in order.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $key  The notice's key; null for every one.
     * @return list<NotificationTarget>
     */
    private function toldOf(Person $person, ?string $key = null): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if (($key === null || $sent['key'] === $key) && $sent['target']->recipient->person?->id === $person->id) {
                $found[] = $sent['target'];
            }
        }

        return $found;
    }

    /**
     * A wording filled with what a notice was sent with.
     *
     * @param  string  $text  The wording.
     * @param  NotificationTarget  $target  The notice.
     */
    private function filled(string $text, NotificationTarget $target): string
    {
        $values = $target->values();

        return strtr($text, array_combine(array_map(static fn (string $name): string => '{'.$name.'}', array_keys($values)), array_values($values)));
    }
}
