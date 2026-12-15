<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonMerger;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\WordingVersion;
use App\Enums\Requirements\RequirementType;
use App\Jobs\Imports\AskImportedMembers;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\PersonUnder18OfSignAgainDue;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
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
use App\Support\Notifications\Wording;
use App\Support\Requirements\RequirementToSet;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * Asking each member brought by the import for the agreements not on file and the ID check that the areas
 * at the top list (docs/design.md MIG-24, MEM-18, AGR-8, ACC-30, NTF-3), through the daily job as the
 * schedule runs it. Each test runs in a transaction rolled back at its end, in which every area at the top
 * that other tests and the samples left lists nothing and one area at the top of the test's own lists two
 * agreements and the ID check. An imported member in good standing current in one agreement is told once,
 * in one notice that names the other with a link to sign its current version, and one current in both is
 * told nothing of them; one with no ID check on record is told once; a member made here is told nothing;
 * reminders come the setting's days apart and stop at its count, and a member whose count is spent is told
 * nothing of an agreement listed later; one who signs, whose ID is checked or whose membership lapses is
 * told nothing more; a person under 18 and their guardian each get words of their own; with no ID check
 * listed nobody is told of it, and with nothing listed nothing is sent; a second run on the same day sends
 * nothing; and before the migration the job asks nobody. Every notice of the
 * agreements carries the list whatever wording an admin saved; what a second area at the top lists is asked; a
 * member in grace is asked and a merged person and one whose link ended are not; a person under 18 with no
 * guardian on record is told how a parent or guardian signs, and one with only a guardian's part left is sent
 * nothing, which is not counted. While the setting
 * that turns asking on is off, a run sends and writes nothing, and turned on again the reminders go on from
 * where they were; a notice the transport could not take is sent at the next run and counted once.
 */
final class ImportedMembersAskedTest extends MembershipsTestCase
{
    /** The frontend's address the link is built on. */
    private const string FRONTEND = 'https://members.example.org';

    /** A day, counted from the start, after the grace of a membership the fixture paid in good standing. */
    private const int PAST_GRACE = 20 + MembershipFixture::GRACE_DAYS + 2;

    private RecordingNotifier $notifier;

    private SignedAgreementFixture $signedAgreements;

    private Document $placeAgreement;

    private Document $rules;

    private Area $top;

    private CarbonImmutable $start;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        $this->settings->set(SystemSettings::ORGANIZATION_NAME, 'Sample Space');
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
        $this->signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $this->settings->set(ImportSettings::ASKING_ENABLED, true);
        DB::beginTransaction();
        foreach ($this->stored(Area::class)->whereNull('parent_id')->whereNull('retired_at')->orderBy('id')->get() as $left) {
            $this->list($left);
        }
        foreach ($this->stored(Document::class)->where('signing_required_for_access', true)->get() as $left) {
            $this->app->make(TestAgreements::class)->change($left, array_values(array_filter($left->requiredFor(), static fn (AgreementRequiredFor $use): bool => $use !== AgreementRequiredFor::Access)), $left->signing_lifetime_days);
        }
        $this->top = $this->areaOf($this->app->make(AreaFixture::class)->area('Site')->id);
        $this->placeAgreement = $this->signedAgreements->agreement();
        $this->rules = $this->signedAgreements->agreement();
        $this->list($this->top, $this->placeAgreement, $this->rules, true);
        $this->start = CarbonImmutable::now();
    }

    #[\Override]
    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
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
        $this->assertCount(2, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED), 'Nothing while off.');
        $this->settings->set(ImportSettings::ASKING_ENABLED, true);
        $this->runOn(22);
        $this->runOn(23);

        $told = $this->notifier->sent;
        $origins = array_column(array_filter($told, static fn (array $sent): bool => $sent['target']->recipient->person?->id === $person->id && $sent['key'] === ImportedMembersNotices::AGREEMENTS_ASKED), 'origin');
        $this->assertSame([1, 2, 3], array_map(static fn (string $origin): int => (int) substr($origin, (int) strrpos($origin, '.') + 1), $origins), 'The third notice follows the second, sent once.');
    }

    public function test_a_notice_the_transport_could_not_take_is_sent_again_at_the_next_run_and_counted_once(): void
    {
        $person = $this->imported();
        $recorded = $this->notifier;
        $waiting = new class($recorded, $person->id) implements Notifier
        {
            /** Whether the next send to the test's person is refused as waiting. */
            public bool $wait = true;

            /**
             * @param  RecordingNotifier  $recorded  Keeps what is handed over once the transport takes it.
             * @param  int  $waitsFor  The row key of the person whose first notice waits; a notice to anyone another test left is kept at once.
             */
            public function __construct(private readonly RecordingNotifier $recorded, private readonly int $waitsFor) {}

            /**
             * Refuse the first send to the test's person as waiting, then keep each.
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
                if ($this->wait && $target->recipient->person?->id === $this->waitsFor) {
                    $this->wait = false;

                    throw new MessageNotYetSent('The transport could not take it now.');
                }
                $this->recorded->send($key, $target, $origin);
            }
        };
        $this->swap(Notifier::class, $waiting);
        $this->app->forgetInstance(ImportedMembersAsked::class);
        $this->list($this->top, identityCheck: true);

        $this->runOn(0);
        $this->assertSame(0, DB::table('imported_member_notices')->where('person_id', $person->id)->count());
        $this->runOn(1);

        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
        $this->assertSame([1], DB::table('imported_member_notices')->where('person_id', $person->id)->pluck('number')->all());
    }

    public function test_an_imported_member_current_in_one_agreement_is_told_once_of_the_other_with_its_link(): void
    {
        $person = $this->imported();
        $this->signedAgreements->sign($this->placeAgreement, $person);

        $this->runOn(0);

        $told = $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED);
        $this->assertCount(1, $told);
        $version = $this->app->make(AgreementDocuments::class)->currentVersions([$this->rules])[$this->rules->id];
        $line = $version->title.': '.self::FRONTEND.'/portal/agreements/'.$this->rules->public_id.'/versions/'.$version->number;
        $this->assertSame($line, $told[0]->parameters[ImportedMembersNotices::TO_SIGN], 'The one not on file, and nothing of the one signed.');
        $entry = $this->app->make(NotificationCatalogue::class)->find(ImportedMembersNotices::AGREEMENTS_ASKED);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
        $this->assertSame("Hello {$person->display_name}. Sample Space keeps a signed copy of each of its agreements for every member, and these of yours are not on file yet. Sign each here:\n{$line}", $this->filled((string) $entry->defaultWording(WordingVersion::Long)->body, $told[0]));
        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
    }

    public function test_an_imported_member_with_no_agreement_on_file_is_told_of_each_in_one_notice(): void
    {
        $person = $this->imported();

        $this->runOn(0);

        $told = $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED);
        $this->assertCount(1, $told);
        $lines = explode("\n", $told[0]->parameters[ImportedMembersNotices::TO_SIGN]);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('/portal/agreements/'.$this->placeAgreement->public_id.'/versions/', $lines[0], 'In the order the area lists them.');
        $this->assertStringContainsString('/portal/agreements/'.$this->rules->public_id.'/versions/', $lines[1]);
    }

    public function test_an_agreement_required_for_entering_is_asked_first_and_one_required_for_events_alone_is_not(): void
    {
        $person = $this->imported();
        $forDoors = $this->signedAgreements->agreement();
        $forSessions = $this->signedAgreements->agreement();
        $this->app->make(TestAgreements::class)->whileRequired([[$forDoors, [AgreementRequiredFor::Access]], [$forSessions, [AgreementRequiredFor::Membership, AgreementRequiredFor::Events]]], function () use ($person, $forDoors): void {
            $this->runOn(0);

            $told = $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED);
            $this->assertCount(1, $told);
            $lines = explode("\n", $told[0]->parameters[ImportedMembersNotices::TO_SIGN]);
            $this->assertCount(3, $lines, 'What a door at the top asks, and nothing it does not.');
            $this->assertStringContainsString('/portal/agreements/'.$forDoors->public_id.'/versions/', $lines[0]);
            $this->assertStringContainsString('/portal/agreements/'.$this->placeAgreement->public_id.'/versions/', $lines[1]);
        });
    }

    public function test_an_imported_member_with_every_agreement_on_file_is_told_nothing_of_them(): void
    {
        $person = $this->imported();
        $this->signedAgreements->sign($this->placeAgreement, $person);
        $this->signedAgreements->sign($this->rules, $person);

        $this->runOn(0);

        $this->assertSame([], $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED));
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
        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED), 'Nothing before the days have passed.');
        $this->runOn(3);
        $this->runOn(5);
        $this->assertCount(2, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED));
        $this->runOn(6);
        $this->runOn(9);
        $this->runOn(12);
        $this->assertCount(3, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED), 'No more than the count.');
        $this->assertCount(3, $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
    }

    public function test_a_member_whose_count_is_spent_is_told_nothing_of_an_agreement_listed_later(): void
    {
        $this->settings->set(ImportSettings::REMINDER_DAYS, 1);
        $this->settings->set(ImportSettings::REMINDER_COUNT, 2);
        $person = $this->imported();
        $this->runOn(0);
        $this->runOn(1);
        $this->assertCount(2, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED));

        $later = $this->signedAgreements->agreement();
        $this->list($this->top, $this->placeAgreement, $this->rules, true, $later);
        $this->runOn(2);
        $this->runOn(3);

        $this->assertCount(2, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED), 'One count for the agreements, whatever the notice names.');
    }

    public function test_one_who_signs_whose_id_is_checked_or_whose_membership_lapses_is_told_nothing_more(): void
    {
        $signs = $this->imported();
        $checked = $this->imported();
        $lapses = $this->imported();
        $this->runOn(0);

        $this->signedAgreements->sign($this->placeAgreement, $signs);
        $this->signedAgreements->sign($this->rules, $signs);
        $this->app->make(IdentityChecks::class)->record($checked, IdentityDocumentType::governmentIds()[0], ActedBy::person($this->people->person(50)));
        $this->runOn(7);

        $this->assertCount(1, $this->toldOf($signs, ImportedMembersNotices::AGREEMENTS_ASKED));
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
        $this->signedAgreements->sign($this->rules, $minor, own: true);
        $this->signedAgreements->sign($this->placeAgreement, $minor, $guardian, own: false);

        $this->runOn(0);

        $this->assertSame([], $this->toldOf($minor, ImportedMembersNotices::AGREEMENTS_ASKED));
        $own = $this->toldOf($minor, ImportedMembersNotices::AGREEMENTS_ASKED_MINOR);
        $this->assertCount(1, $own);
        $this->assertSame('', $own[0]->parameters[ImportedMembersNotices::NO_GUARDIAN]);
        $this->assertSame(1, preg_match('~^[^\n]+: '.preg_quote(self::FRONTEND.'/portal/agreements/'.$this->placeAgreement->public_id.'/versions/', '~').'\d+$~', $own[0]->parameters[ImportedMembersNotices::TO_SIGN]), 'Their own part is missing of the one the guardian signed alone.');
        $forChild = $this->toldOf($guardian, ImportedMembersNotices::AGREEMENTS_ASKED_GUARDIAN);
        $this->assertCount(1, $forChild);
        $this->assertSame($minor->display_name, $forChild[0]->parameters[ImportedMembersNotices::CHILD]);
        $this->assertSame(1, preg_match('~^[^\n]+: '.preg_quote(self::FRONTEND.'/portal/profile/children/'.$minor->public_id.'/agreements/'.$this->rules->public_id.'/versions/', '~').'\d+$~', $forChild[0]->parameters[ImportedMembersNotices::TO_SIGN]), 'The guardian\'s part is missing of the one the minor signed alone.');
    }

    public function test_a_wording_an_admin_saved_without_the_list_still_carries_each_agreement_with_its_link(): void
    {
        foreach ([ImportedMembersNotices::AGREEMENTS_ASKED, ImportedMembersNotices::AGREEMENTS_ASKED_MINOR, ImportedMembersNotices::AGREEMENTS_ASKED_GUARDIAN] as $key) {
            $entry = $this->app->make(NotificationCatalogue::class)->find($key);
            $this->assertNotNull($entry);
            $saved = $entry->carrying(new Wording(WordingVersion::Long, 'Please sign', 'Hello {name}. Please sign what is not on file yet.'));
            $this->assertStringEndsWith(' {'.ImportedMembersNotices::TO_SIGN.'}', $saved->body, $key);
        }
    }

    public function test_an_agreement_and_the_id_check_listed_on_a_second_area_at_the_top_are_asked(): void
    {
        $person = $this->imported();
        $this->list($this->top, $this->placeAgreement);
        $second = $this->areaOf($this->app->make(AreaFixture::class)->area('Annex')->id);
        $annexRules = $this->signedAgreements->agreement();
        $this->list($second, $annexRules, null, true);

        $this->runOn(0);

        $told = $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED);
        $this->assertCount(1, $told);
        $toSign = $told[0]->parameters[ImportedMembersNotices::TO_SIGN];
        $this->assertStringContainsString('/portal/agreements/'.$this->placeAgreement->public_id.'/versions/', $toSign);
        $this->assertStringContainsString('/portal/agreements/'.$annexRules->public_id.'/versions/', $toSign, 'The second area at the top\'s own.');
        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED), 'The ID check the second area lists.');
    }

    public function test_a_member_in_grace_is_asked(): void
    {
        $person = $this->stored(Person::class)->whereKey($this->fixture->inGrace()->person_id)->sole();
        $this->brought($person);

        $this->runOn(0);

        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED));
    }

    public function test_a_merged_person_and_one_whose_link_ended_are_not_asked(): void
    {
        $merged = $this->imported();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($this->people->person(), $merged));
        $ended = $this->imported();
        DB::transaction(static function () use ($ended): void {
            foreach ((new ImportLink)->newQuery()->where('person_id', $ended->id)->get() as $link) {
                $link->forceFill(['ended_at' => CarbonImmutable::now(), 'end_type' => ImportLinkEnd::Undone])->save();
            }
        });

        $this->runOn(0);

        $this->assertSame([], $this->toldOf($merged));
        $this->assertSame([], $this->toldOf($ended));
    }

    public function test_a_person_under_18_with_no_guardian_on_record_is_told_how_a_parent_or_guardian_signs(): void
    {
        $minor = $this->people->person(15);
        $this->fixture->inGoodStanding(holder: $minor);
        $this->brought($minor);

        $this->runOn(0);

        $own = $this->toldOf($minor, ImportedMembersNotices::AGREEMENTS_ASKED_MINOR);
        $this->assertCount(1, $own);
        $this->assertSame(PersonUnder18OfSignAgainDue::NO_GUARDIAN_WORDS, $own[0]->parameters[ImportedMembersNotices::NO_GUARDIAN]);
    }

    public function test_a_person_under_18_with_only_a_guardians_part_left_and_no_guardian_on_record_is_sent_nothing_and_nothing_is_counted(): void
    {
        $minor = $this->people->person(15);
        $this->fixture->inGoodStanding(holder: $minor);
        $this->brought($minor);
        $this->signedAgreements->sign($this->placeAgreement, $minor);
        $this->signedAgreements->sign($this->rules, $minor);

        $this->runOn(0);

        $this->assertCount(1, $this->toldOf($minor), 'The ID check alone.');
        $this->assertCount(1, $this->toldOf($minor, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
        $this->assertSame(0, DB::table('imported_member_notices')->where('person_id', $minor->id)->where('notification_key', ImportedMembersNotices::AGREEMENTS_ASKED)->count(), 'Nothing sent, so nothing counted.');
    }

    public function test_with_no_id_check_listed_nobody_is_told_of_it(): void
    {
        $person = $this->imported();
        $this->list($this->top, $this->placeAgreement);

        $this->runOn(0);

        $this->assertCount(1, $this->toldOf($person, ImportedMembersNotices::AGREEMENTS_ASKED));
        $this->assertSame([], $this->toldOf($person, ImportedMembersNotices::IDENTITY_CHECK_ASKED));
    }

    public function test_with_nothing_listed_at_the_top_nothing_is_sent(): void
    {
        $person = $this->imported();
        $this->list($this->top);
        $before = count($this->notifier->sent);

        $this->runOn(0);

        $this->assertCount($before, $this->notifier->sent);
        $this->assertSame(0, DB::table('imported_member_notices')->where('person_id', $person->id)->count());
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

    public function test_before_the_migration_the_job_asks_nobody_and_a_merge_moves_nothing(): void
    {
        $kept = $this->imported();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE imported_member_notices');
            });
            $this->swap(ImportedMemberNoticesTable::class, new ImportedMemberNoticesTable($this->app->make(ConnectionResolverInterface::class)));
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
     * Write an area's whole list, in order, under its lock: some agreements, then the ID check where asked.
     *
     * @param  Area  $area  The area, not retired.
     * @param  Document|null  $first  The first agreement; null for none.
     * @param  Document|null  $second  The second agreement; null for none.
     * @param  bool  $identityCheck  Whether it lists the ID check.
     * @param  Document|null  $third  The third agreement; null for none.
     */
    private function list(Area $area, ?Document $first = null, ?Document $second = null, bool $identityCheck = false, ?Document $third = null): void
    {
        $requirements = [];
        foreach ([$first, $second, $third] as $agreement) {
            if ($agreement !== null) {
                $requirements[] = new RequirementToSet(RequirementType::Agreement, $agreement);
            }
        }
        if ($identityCheck) {
            $requirements[] = new RequirementToSet(RequirementType::IdentityCheck);
        }
        DB::transaction(function () use ($area, $requirements): void {
            $locked = $this->app->make(Areas::class)->inUseForUpdate($area->public_id) ?? throw new \LogicException('The area is retired.');
            $this->app->make(AreaRequirements::class)->set($locked, $requirements);
        });
    }

    /**
     * An area, by its public id.
     *
     * @param  string  $id  Its public id.
     */
    private function areaOf(string $id): Area
    {
        return $this->stored(Area::class)->where('public_id', $id)->firstOrFail();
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
