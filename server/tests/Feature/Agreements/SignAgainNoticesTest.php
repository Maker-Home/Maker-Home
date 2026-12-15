<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\WordingVersion;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Jobs\Agreements\AnnounceSignAgain;
use App\Listeners\Notifications\SendHookNotifications;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Agreements\AgreementAnnouncementsTable;
use App\Services\Agreements\AgreementNotices;
use App\Services\Agreements\AgreementReferenceHolder;
use App\Services\Agreements\SignAgainMoments;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentRepository;
use App\Services\Hooks\HookOutbox;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Documents\DocumentChange;
use App\Support\Memberships\MembershipDetails;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\People\NewPerson;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * Telling and reminding a person asked to sign a new version of an agreement again by a day
 * (docs/design.md AGR-3, AGR-8, NTF-4, P6), in a time zone behind UTC: the hourly job announces
 * `agreement.signAgainDue` once when the version is published and once from the 7th day before the day,
 * or once only where it is first found inside those days, and nothing from the day; the person is told the
 * agreement, the day and a link to sign the current version; one who signs ahead, never signed, signed only
 * what was voided or ran out, is current by the new version, is under 18 with one part alone, or is asked
 * by no day is told nothing; a current person under 18 is told with words of their own where they have an
 * address, and so is each guardian on record, each while their own part is still to sign; the notice
 * checks again at sending; a run's statements do not grow with the people; a merge moves a claim; and
 * before the migration the job finds nobody.
 */
final class SignAgainNoticesTest extends AgreementsTestCase
{
    /** The frontend's address the link is built on. */
    private const string FRONTEND = 'https://members.example.org';

    /** The hook's facts, in the order it announces them. */
    private const array FACTS = ['documentId', 'versionNumber', 'signAgainBy'];

    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->organizationBehindUtc();
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
    }

    public function test_a_signer_of_the_earlier_version_is_told_once_reminded_once_from_the_7th_day_before_and_told_nothing_from_the_day(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $day = $this->dayAhead(20);
        $this->repository->publish($agreement, 'The second text.', $day);

        $this->runOn($start, 0);
        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($person, $agreement));
        $hooks = $this->hooksOf($person, $agreement);
        $this->assertCount(1, $hooks);
        $this->assertSame(['personId' => $person->public_id, 'documentId' => $agreement->public_id], $hooks[0]['ids']);
        $this->assertSame(['versionNumber' => 2, 'signAgainBy' => $day], $hooks[0]['details']);

        $told = $this->handOut($hooks[0]['id']);
        $this->assertCount(1, $told);
        $this->assertSame($person->id, $told[0]->recipient->person?->id);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $day)?->format('l, F j, Y');
        $this->assertSame([$person->display_name, $this->currentOf($agreement)->title, $date, self::FRONTEND.'/portal/agreements/'.$agreement->public_id.'/versions/2'], [$told[0]->parameters['name'], $told[0]->parameters['agreement'], $told[0]->parameters['signAgainBy'], $told[0]->parameters['signLink']]);
        $entry = $this->app->make(NotificationCatalogue::class)->find(AgreementNotices::SIGN_AGAIN_DUE);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
        $long = $entry->defaultWording(WordingVersion::Long);
        $filled = static fn (?string $text): string => strtr((string) $text, array_combine(array_map(static fn (string $name): string => '{'.$name.'}', array_keys($told[0]->values())), array_values($told[0]->values())));
        $this->assertSame("Please sign the new version of {$this->currentOf($agreement)->title} by {$date}", $filled($long->subject));
        $this->assertStringEndsWith("is asked to sign it by {$date}. Your signature counts until then. Sign it here: ".self::FRONTEND.'/portal/agreements/'.$agreement->public_id.'/versions/2', $filled($long->body));

        $this->runOn($start, 0);
        $this->runOn($start, 12);
        $this->assertCount(1, $this->hooksOf($person, $agreement), 'A second run tells nothing, nor does one before the 7th day before.');
        $this->runOn($start, 13);
        $this->assertSame([SignAgainMoments::ASKED, SignAgainMoments::DUE_SOON], $this->momentsOf($person, $agreement), 'Reminded on the 7th day before.');
        $this->runOn($start, 19);
        $this->assertCount(2, $this->hooksOf($person, $agreement), 'Reminded once.');
        $this->runOn($start, 20);
        $this->runOn($start, 25);
        $this->assertCount(2, $this->hooksOf($person, $agreement), 'Nothing from the day.');
    }

    public function test_a_signer_outside_the_set_the_agreement_was_narrowed_to_is_told_nothing(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement([]);
        $member = $this->people->person();
        $this->fixture->inGoodStanding(holder: $member);
        $outside = $this->people->person();
        $this->sign($agreement, $member);
        $this->sign($agreement, $outside);
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($agreement, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->runOn($start, 0);

        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($member, $agreement), 'A member of the set is told.');
        $this->assertSame([], $this->momentsOf($outside, $agreement), 'A signer the agreement is no longer asked of is told nothing.');
        $this->assertSame([], $this->hooksOf($outside, $agreement));
    }

    public function test_a_day_3_days_on_is_one_notice_due_soon(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(3));

        $this->runOn($start, 0);
        $this->runOn($start, 1);
        $this->runOn($start, 2);

        $this->assertSame([SignAgainMoments::DUE_SOON], $this->momentsOf($person, $agreement));
        $this->assertCount(1, $this->hooksOf($person, $agreement));
    }

    public function test_one_who_signs_ahead_is_not_reminded_and_is_sent_nothing_on_the_day(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));
        $this->runOn($start, 0);

        $this->travelTo($start->addDays(1));
        $this->sign($agreement, $person);
        $this->runOn($start, 13);
        $this->runOn($start, 20);

        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($person, $agreement));
    }

    public function test_nobody_is_told_who_never_signed_signed_only_what_was_voided_or_ran_out_is_current_by_the_new_version_or_is_under_18_with_one_part_nor_where_no_version_holds_a_day(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $shortLived = $this->agreement(lifetimeDays: 5);
        $noDay = $this->agreement();
        $never = $this->people->person();
        $voided = $this->people->person();
        $ranOut = $this->people->person();
        $byNew = $this->people->person();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $plain = $this->people->person();
        $this->sign($noDay, $never);
        $signature = $this->sign($agreement, $voided);
        DB::transaction(static function () use ($signature): void {
            (new AgreementSignatureVoid(['agreement_signature_id' => $signature->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save();
        });
        $this->sign($shortLived, $ranOut);
        $this->sign($agreement, $minor, $guardian);
        $this->sign($noDay, $plain);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));
        $this->repository->publish($shortLived, 'The second text.', $this->dayAhead(20));
        $this->repository->publish($noDay, 'The second text.');
        $this->sign($agreement, $byNew);

        $this->runOn($start, 6);
        $this->runOn($start, 14);

        foreach ([$never, $voided, $ranOut, $byNew, $minor, $guardian, $plain] as $person) {
            foreach ([$agreement, $shortLived, $noDay] as $ofIt) {
                $this->assertSame([], $this->hooksOf($person, $ofIt));
            }
        }
    }

    public function test_a_current_minor_and_their_guardian_are_each_told_in_their_own_words_with_their_own_link(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->sign($agreement, $minor);
        $this->sign($agreement, $minor, $guardian);
        $day = $this->dayAhead(20);
        $this->repository->publish($agreement, 'The second text.', $day);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $day)?->format('l, F j, Y');

        $this->runOn(CarbonImmutable::now(), 0);
        $hooks = $this->hooksOf($minor, $agreement);
        $this->assertCount(1, $hooks);

        $this->assertSame([], $this->handOut($hooks[0]['id']), 'The notice to an adult goes to nobody here.');
        $toMinor = $this->handOut($hooks[0]['id'], AgreementNotices::SIGN_AGAIN_DUE_MINOR);
        $this->assertCount(1, $toMinor);
        $this->assertSame($minor->id, $toMinor[0]->recipient->person?->id);
        $this->assertSame(self::FRONTEND.'/portal/agreements/'.$agreement->public_id.'/versions/2', $toMinor[0]->parameters['signLink']);
        $this->assertSame("Hello {$minor->display_name}. There is a new version of {$this->currentOf($agreement)->title}. You and a parent or guardian are asked to sign it by {$date}. Sign it here: ".self::FRONTEND.'/portal/agreements/'.$agreement->public_id.'/versions/2', $this->filled(AgreementNotices::SIGN_AGAIN_DUE_MINOR, $toMinor[0]));

        $toGuardian = $this->handOut($hooks[0]['id'], AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN);
        $this->assertCount(1, $toGuardian);
        $this->assertSame($guardian->id, $toGuardian[0]->recipient->person?->id);
        $link = self::FRONTEND.'/portal/profile/children/'.$minor->public_id.'/agreements/'.$agreement->public_id.'/versions/2';
        $this->assertSame("Hello {$guardian->display_name}. There is a new version of {$this->currentOf($agreement)->title}. You and {$minor->display_name} are asked to sign it by {$date}. Sign for {$minor->display_name} here: {$link}", $this->filled(AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN, $toGuardian[0]));
        $entry = $this->app->make(NotificationCatalogue::class)->find(AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
    }

    public function test_a_guardian_who_signed_the_new_version_is_not_told_and_the_minor_still_is(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->sign($agreement, $minor);
        $this->sign($agreement, $minor, $guardian);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));
        $this->sign($agreement, $minor, $guardian);

        $this->runOn(CarbonImmutable::now(), 0);
        $hookId = $this->hooksOf($minor, $agreement)[0]['id'];

        $this->assertSame([], $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN));
        $this->assertCount(1, $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_MINOR));
    }

    public function test_a_minor_with_no_guardian_on_record_is_told_how_one_signs_with_them(): void
    {
        $agreement = $this->agreement();
        $minor = $this->people->person(15);
        $this->sign($agreement, $minor);
        $byParent = DB::transaction(fn (): AgreementSignature|Refusal => $this->signatures->recordSignature(new RecordSignatureRequest($this->currentOf($agreement), $minor, 'Paper Parent', AgreementSigningPlace::Paper, null, $this->app->make(MembershipDays::class)->now(), null, true)));
        $this->assertInstanceOf(AgreementSignature::class, $byParent);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->runOn(CarbonImmutable::now(), 0);
        $hookId = $this->hooksOf($minor, $agreement)[0]['id'];

        $told = $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_MINOR);
        $this->assertCount(1, $told);
        $this->assertStringContainsString('to sign it by '.CarbonImmutable::createFromFormat('!Y-m-d', $this->dayAhead(20))?->format('l, F j, Y').'. A parent or guardian signs it with you. If you have none on record, ask an admin to add one, or sign together at your next class. Sign it here: ', $this->filled(AgreementNotices::SIGN_AGAIN_DUE_MINOR, $told[0]));
        $this->assertSame([], $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN), 'No guardian is on record to tell.');
    }

    public function test_a_person_under_18_by_the_age_they_stated_is_told_as_a_minor(): void
    {
        $agreement = $this->agreement();
        $child = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Child '.$this->ids->next()->value, email: 'child-'.$this->ids->next()->value.'@example.org'));
        DB::transaction(static function () use ($child): void {
            $child->setAttribute('stated_age', 'under18');
            $child->save();
        });
        $this->sign($agreement, $child);
        $byParent = DB::transaction(fn (): AgreementSignature|Refusal => $this->signatures->recordSignature(new RecordSignatureRequest($this->currentOf($agreement), $child, 'Paper Parent', AgreementSigningPlace::Paper, null, $this->app->make(MembershipDays::class)->now(), null, true)));
        $this->assertInstanceOf(AgreementSignature::class, $byParent);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->runOn(CarbonImmutable::now(), 0);
        $hookId = $this->hooksOf($child, $agreement)[0]['id'];

        $this->assertSame([], $this->handOut($hookId));
        $this->assertCount(1, $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_MINOR));
    }

    public function test_the_guardian_on_record_of_a_child_under_18_by_a_saved_age_is_told_and_the_child_is_not_told_none_is_on_record(): void
    {
        $agreement = $this->agreement();
        $child = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Child '.$this->ids->next()->value, email: 'child-'.$this->ids->next()->value.'@example.org'));
        DB::transaction(static function () use ($child): void {
            $child->setAttribute('stated_age', 'under18');
            $child->save();
        });
        $child = $this->stored(Person::class)->whereKey($child->id)->firstOrFail();
        $guardian = $this->people->person(42);
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($guardian, $child));
        $this->sign($agreement, $child);
        $this->sign($agreement, $child, $guardian);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->runOn(CarbonImmutable::now(), 0);
        $hookId = $this->hooksOf($child, $agreement)[0]['id'];

        $toGuardian = $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN);
        $this->assertCount(1, $toGuardian);
        $this->assertSame($guardian->id, $toGuardian[0]->recipient->person?->id);
        $toChild = $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_MINOR);
        $this->assertCount(1, $toChild);
        $this->assertStringNotContainsString('If you have none on record', $this->filled(AgreementNotices::SIGN_AGAIN_DUE_MINOR, $toChild[0]));
    }

    public function test_a_minor_with_no_address_is_not_told_and_their_guardian_still_is(): void
    {
        $agreement = $this->agreement();
        $guardian = $this->people->person(42);
        $minor = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Child '.$this->ids->next()->value, dateOfBirth: $this->people->bornYearsAgo(12)));
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($guardian, $minor));
        $this->sign($agreement, $minor);
        $this->sign($agreement, $minor, $guardian);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->runOn(CarbonImmutable::now(), 0);
        $hookId = $this->hooksOf($minor, $agreement)[0]['id'];

        $this->assertSame([], $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_MINOR));
        $toGuardian = $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN);
        $this->assertCount(1, $toGuardian);
        $this->assertSame($guardian->id, $toGuardian[0]->recipient->person?->id);
    }

    public function test_an_adult_is_told_by_the_adults_notice_alone(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->runOn(CarbonImmutable::now(), 0);
        $hookId = $this->hooksOf($person, $agreement)[0]['id'];

        $this->assertCount(1, $this->handOut($hookId));
        $this->assertSame([], $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_MINOR));
        $this->assertSame([], $this->handOut($hookId, AgreementNotices::SIGN_AGAIN_DUE_GUARDIAN));
    }

    public function test_a_later_version_with_no_day_keeps_the_earlier_day_and_the_link_opens_the_current_version(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $day = $this->dayAhead(20);
        $this->repository->publish($agreement, 'The second text.', $day);
        $this->repository->publish($agreement, 'The third text.');

        $this->runOn($start, 0);

        $hooks = $this->hooksOf($person, $agreement);
        $this->assertCount(1, $hooks);
        $this->assertSame(['versionNumber' => 2, 'signAgainBy' => $day], $hooks[0]['details']);
        $this->assertSame(self::FRONTEND.'/portal/agreements/'.$agreement->public_id.'/versions/3', $this->handOut($hooks[0]['id'])[0]->parameters['signLink']);
    }

    public function test_the_notice_tells_nobody_who_signed_since_the_hook_nor_once_the_day_has_come(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $signer = $this->people->person();
        $waiter = $this->people->person();
        $this->sign($agreement, $signer);
        $this->sign($agreement, $waiter);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(3));
        $this->runOn($start, 0);

        $this->sign($agreement, $signer);
        $this->assertSame([], $this->handOut($this->hooksOf($signer, $agreement)[0]['id']), 'They signed between the hook and the notice.');
        $this->travelTo($start->addDays(3));
        $this->assertSame([], $this->handOut($this->hooksOf($waiter, $agreement)[0]['id']), 'The day has come.');
    }

    public function test_a_run_at_the_last_moment_before_the_day_tells_and_one_at_its_first_moment_does_not(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $day = $this->dayAhead(3);
        $this->repository->publish($agreement, 'The second text.', $day);
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $this->assertInstanceOf(CarbonImmutable::class, $first);

        $this->travelTo($first);
        $this->app->make(SignAgainMoments::class)->announce();
        $this->assertSame([], $this->hooksOf($person, $agreement), 'From the first moment of the day, nobody is told.');
        $this->travelTo($first->subMicrosecond());
        $this->app->make(SignAgainMoments::class)->announce();
        $this->assertSame([SignAgainMoments::DUE_SOON], $this->momentsOf($person, $agreement));
    }

    public function test_a_runs_statements_do_not_grow_with_the_people(): void
    {
        $start = CarbonImmutable::now();
        $statements = [];
        $counted = 0;
        DB::listen(static function (QueryExecuted $query) use (&$counted): void {
            $counted += preg_match('/^select .*"agreement_(signatures|versions)"/i', $query->sql) === 1 ? 1 : 0;
        });
        foreach ([2, 7, 2] as $many) {
            $agreement = $this->agreement();
            for ($index = 0; $index < $many; $index++) {
                $this->sign($agreement, $this->people->person());
            }
            $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));
            $counted = 0;
            $this->runOn($start, 0);
            $statements[] = $counted;
        }

        $this->assertSame($statements[1] - $statements[0], $statements[2] - $statements[1], 'An agreement of 7 people adds the statements one of 2 does.');
    }

    public function test_a_merge_moves_a_claim_and_drops_one_the_kept_person_has(): void
    {
        $start = CarbonImmutable::now();
        $both = $this->agreement();
        $mergedOnly = $this->agreement();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->sign($both, $kept);
        $this->sign($both, $merged);
        $this->sign($mergedOnly, $merged);
        $this->repository->publish($both, 'The second text.', $this->dayAhead(20));
        $this->repository->publish($mergedOnly, 'The second text.', $this->dayAhead(20));
        $this->runOn($start, 0);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($kept, $both), 'The merged person\'s claim said what the kept one\'s does.');
        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($kept, $mergedOnly));
        $this->assertSame(0, DB::table('agreement_announcements')->where('person_id', $merged->id)->count());
        $this->runOn($start, 0);
        $this->assertSame([], $this->hooksOf($kept, $mergedOnly), 'The kept person is not told again of what the merged one was.');
    }

    public function test_before_the_migration_the_job_finds_nobody_and_a_merge_moves_nothing(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $other = $this->people->person();
        $this->sign($agreement, $person);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE agreement_announcements');
            });
            $this->swap(AgreementAnnouncementsTable::class, new AgreementAnnouncementsTable($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(SignAgainMoments::class);
            $this->app->forgetInstance(AgreementReferenceHolder::class);

            $this->assertSame(0, $this->app->make(SignAgainMoments::class)->announce());
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($person, $other));
            $this->assertSame([], $this->hooksOf($person, $agreement));
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(AgreementAnnouncementsTable::class);
        }
    }

    public function test_the_job_is_scheduled_hourly_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(AnnounceSignAgain::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === AnnounceSignAgain::key()));
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->repository->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->app->call([new AnnounceSignAgain, 'handle']);

        $this->assertCount(1, $this->hooksOf($person, $agreement));
    }

    /**
     * Run the announcement some days after a start, or now on the start's day.
     *
     * @param  CarbonImmutable  $start  The start.
     * @param  int  $days  How many days on.
     */
    private function runOn(CarbonImmutable $start, int $days): void
    {
        // On the first day the run comes after what the test did, so what it signed counts.
        $this->travelTo($days === 0 ? CarbonImmutable::now() : $start->addDays($days));
        $this->app->make(SignAgainMoments::class)->announce();
    }

    /**
     * A day some days from today, in the organization's days.
     *
     * @param  int  $days  How many days on.
     */
    private function dayAhead(int $days): string
    {
        return MembershipDetails::addDays($this->app->make(MembershipDays::class)->today(), $days);
    }

    /**
     * The moments claimed for a person and an agreement, in the order they were.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @return list<string>
     */
    private function momentsOf(Person $person, Document $agreement): array
    {
        /** @var list<string> */
        return DB::table('agreement_announcements')->where('person_id', $person->id)->where('document_id', $agreement->id)->orderBy('id')->pluck('moment')->all();
    }

    /**
     * The hooks `agreement.signAgainDue` announced about a person and an agreement, in order.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @return list<array{id: string, ids: array<string, mixed>, details: array<string, mixed>}>
     */
    private function hooksOf(Person $person, Document $agreement): array
    {
        $found = [];
        $rows = DB::table('hook_outbox')->where('name', HookName::AgreementSignAgainDue->value)->whereRaw("ids->>'personId' = ?", [$person->public_id])->whereRaw("ids->>'documentId' = ?", [$agreement->public_id])->orderBy('id')->get();
        foreach ($rows as $row) {
            /** @var array<string, mixed> $ids */
            $ids = json_decode((string) $row->ids, true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $facts */
            $facts = json_decode((string) $row->details, true, 512, JSON_THROW_ON_ERROR);
            // The database keeps the facts in an order of its own.
            uksort($facts, static fn (string $one, string $other): int => array_search($one, self::FACTS, true) <=> array_search($other, self::FACTS, true));
            $found[] = ['id' => (string) $row->public_id, 'ids' => $ids, 'details' => $facts];
        }

        return $found;
    }

    /**
     * The long version of a notice's default words, filled with what a recipient was handed.
     *
     * @param  string  $key  The notice's key.
     * @param  NotificationTarget  $target  The recipient's values.
     */
    private function filled(string $key, NotificationTarget $target): string
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertNotNull($entry);
        $values = $target->values();

        return strtr((string) $entry->defaultWording(WordingVersion::Long)->body, array_combine(array_map(static fn (string $name): string => '{'.$name.'}', array_keys($values)), array_values($values)));
    }

    /**
     * Run the notifications part's listener for one hook, as a worker does, and give what it handed the
     * notifier for one of the notices.
     *
     * @param  string  $hookId  The hook's public id.
     * @param  string  $key  The notice's key.
     * @return list<NotificationTarget>
     */
    private function handOut(string $hookId, string $key = AgreementNotices::SIGN_AGAIN_DUE): array
    {
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut($hookId));
        $this->assertIsArray($found);
        $hook = $found['hook'];
        $before = count($this->notifier->sent);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), function () use ($hook): bool {
            $this->app->make(SendHookNotifications::class)->handle($hook);

            return true;
        });

        return array_values(array_map(static fn (array $sent): NotificationTarget => $sent['target'], array_filter(array_slice($this->notifier->sent, $before), static fn (array $sent): bool => $sent['key'] === $key)));
    }
}
