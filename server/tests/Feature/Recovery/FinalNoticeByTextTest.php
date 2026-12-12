<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\LinkedBy;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Notifications\Message;
use App\Models\Notifications\TextConsent;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\TextConsentRepository;
use App\Services\Notifications\TextReplyService;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryNotices;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\TextSettings;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Recovery\RecoverySettings;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The final notice before a membership's grace ends, by text (docs/design.md PAY-23, PAY-28, MSG-9, NTF-7,
 * D94), sent through the real notifier to transports that keep what they carry, the scripted text plugin
 * among them, the clock stopped at noon in the organization's time zone: while the setting is off, as it
 * starts, the notice goes by email and direct message and never by text; while it is on, it also goes by
 * text, once, to a payer who confirmed their number and consented to texts, and to no payer without
 * either; outside the decent hours the text waits for them and then goes alone, once; the others on the
 * plan are never texted; and a case recovered before the moment sends nothing on any channel.
 */
final class FinalNoticeByTextTest extends RecoveryTestCase
{
    private TransportOutbox $outbox;

    private InstalledPlugin $transport;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'Etc/UTC');
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $abilities = ['carriesEmail', 'carriesChat', 'carriesText'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->transport = $this->enable($name);
    }

    public function test_while_the_setting_is_off_the_final_notice_goes_by_email_and_direct_message_and_never_by_text(): void
    {
        $this->assertFalse($this->settings->boolean(RecoverySettings::FINAL_NOTICE_BY_TEXT), 'The setting starts off.');
        $family = $this->family();
        $payer = $family['payer'];
        $this->tieChat($payer);
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        $this->failedDues($family);

        $this->travelToFinalNotice();
        $this->runMoments();
        $this->travel(1)->hours();
        $this->runMoments();

        $this->assertSame(['chatDirectMessage', 'email'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer));
        $this->assertSame([], $this->textsTo($number), 'No text was handed to the transport.');
    }

    public function test_while_the_setting_is_on_the_payer_who_agreed_is_texted_once_and_the_others_on_the_plan_never(): void
    {
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $family = $this->family();
        ['payer' => $payer, 'adult' => $adult] = $family;
        $this->tieChat($payer);
        $number = $this->phone($payer, '+1 555 010 4477');
        $this->consent($payer, $number);
        $adultNumber = $this->phone($adult);
        $this->consent($adult, $adultNumber);
        $this->travel(20)->days();
        $this->failedDues($family);

        $this->travelToFinalNotice();
        $this->runMoments();
        $this->runMoments();
        $this->travel(1)->hours();
        $this->runMoments();

        $this->assertSame(['chatDirectMessage', 'email', 'text'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer), 'The payer is sent the notice on each channel once.');
        $this->assertSame(['+15550104477'], $this->textsTo($number, $adultNumber), 'One text, to the payer\'s number.');
        $this->assertSame(['email'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $adult), 'The other adult on the plan is told by email alone.');
        $this->assertSame([], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $adult));
    }

    public function test_while_the_setting_is_on_a_payer_without_consent_or_without_a_confirmed_number_is_not_texted(): void
    {
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $first = $this->family();
        $second = $this->family();
        $unconsented = $first['payer'];
        $firstNumber = $this->phone($unconsented);
        $unconfirmed = $second['payer'];
        $secondNumber = $this->phone($unconfirmed);
        $this->consent($unconfirmed, $secondNumber);
        $this->unconfirm($unconfirmed);
        $this->travel(20)->days();
        $this->failedDues($first);
        $this->failedDues($second);

        $this->travelToFinalNotice();
        $this->runMoments();
        $this->travel(1)->hours();
        $this->runMoments();

        $this->assertSame(['email'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $unconsented));
        $this->assertSame(['email'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $unconfirmed));
        $this->assertSame([], $this->textsTo($firstNumber, $secondNumber));
    }

    public function test_outside_the_decent_hours_the_text_waits_for_them_and_then_goes_alone_once(): void
    {
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $this->settings->set(TextSettings::DECENT_FROM, 14);
        $this->settings->set(TextSettings::DECENT_UNTIL, 20);
        $family = $this->family();
        $payer = $family['payer'];
        $this->tieChat($payer);
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        $this->failedDues($family);

        $this->travelToFinalNotice();
        $this->runMoments();
        $before = $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer);
        $this->travel(3)->hours();
        $this->runMoments();
        $this->runMoments();

        $this->assertSame(['chatDirectMessage', 'email'], $before, 'At noon the notice went on its other channels and no text.');
        $this->assertSame(['chatDirectMessage', 'email', 'text'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer), 'Once the hours came the text went, and nothing else again.');
        $this->assertCount(1, $this->textsTo($number));
    }

    public function test_a_case_recovered_before_the_moment_sends_nothing_on_any_channel(): void
    {
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $family = $this->family();
        ['payer' => $payer, 'adult' => $adult] = $family;
        $this->tieChat($payer);
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        ['invoice' => $invoice] = $this->failedDues($family);

        $this->ledgerRows->pay($invoice);
        $this->travelToFinalNotice();
        $this->runMoments();

        $this->assertSame([], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer));
        $this->assertSame([], $this->channelsOf(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $adult));
        $this->assertSame([], $this->textsTo($number));
    }

    public function test_a_notice_sent_while_the_setting_was_off_is_not_texted_once_it_is_switched_on(): void
    {
        $family = $this->family();
        $payer = $family['payer'];
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        $this->failedDues($family);

        $this->travelToFinalNotice();
        $this->runMoments();
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $this->travel(1)->hours();
        $this->runMoments();

        $this->assertSame(['email'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer));
        $this->assertSame([], $this->textsTo($number));
    }

    /**
     * What may change while a final notice's text waits for the decent hours, each of which leaves it
     * unsent.
     *
     * @return array<string, array{0: string}>
     */
    public static function changesWhileTheTextWaits(): array
    {
        return [
            'the consent withdrawn' => ['consentWithdrawn'],
            'the number unconfirmed' => ['numberUnconfirmed'],
            'the number changed' => ['numberChanged'],
            'the case paid' => ['paid'],
            'the case closed' => ['closed'],
            'the case held' => ['held'],
            'the grace ended' => ['graceEnded'],
            'the grace moved' => ['graceMoved'],
        ];
    }

    #[DataProvider('changesWhileTheTextWaits')]
    public function test_a_text_that_waits_for_the_decent_hours_is_not_sent_after_its_reason_went(string $change): void
    {
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $this->settings->set(TextSettings::DECENT_FROM, 14);
        $this->settings->set(TextSettings::DECENT_UNTIL, 20);
        $family = $this->family();
        $payer = $family['payer'];
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        ['invoice' => $invoice, 'case' => $case] = $this->failedDues($family);
        $this->travelToFinalNotice();
        $this->runMoments();
        $admin = $this->people->person();

        $newNumber = null;
        match ($change) {
            'consentWithdrawn' => $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->make(TextReplyService::class)->stop('+'.preg_replace('/\D/', '', $number))),
            'numberUnconfirmed' => $this->unconfirm($payer),
            'numberChanged' => $newNumber = $this->phone($payer),
            'paid' => $this->ledgerRows->pay($invoice),
            'closed' => $this->assertInstanceOf(RecoveryClosure::class, DB::transaction(fn (): mixed => $this->app->make(RecoveryClosures::class)->close($case, ActedBy::person($admin), 'Settled in person.'))),
            'held' => $this->assertInstanceOf(RecoveryHold::class, DB::transaction(fn (): mixed => $this->app->make(RecoveryHolds::class)->hold($case, ActedBy::person($admin), 'Paying next week.'))),
            'graceEnded' => $this->travel(3)->days(),
            'graceMoved' => $this->assertInstanceOf(GraceExtension::class, $this->app->make(GraceExtensionWriter::class)->extend($family['membership'], ActedBy::person($admin), $this->ledgerRows->day(10), 'Away for a while.')),
            default => $this->fail('No change is named '.$change.'.'),
        };
        $this->travel(3)->hours();
        $this->runMoments();

        $this->assertSame([], $this->textsTo($number, ...($newNumber === null ? [] : [$newNumber])), $change);
        $this->assertNotContains('text', $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer), $change);
    }

    public function test_a_text_the_transport_cannot_take_with_the_notice_is_sent_on_the_next_run_and_the_others_on_the_plan_are_told_at_once_and_once(): void
    {
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $family = $this->family();
        ['payer' => $payer, 'adult' => $adult] = $family;
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        $this->failedDues($family);
        $this->outbox->unavailable[$this->e164($number)] = 1;

        $this->travelToFinalNotice();
        $this->runMoments();
        $first = [$this->textsTo($number), $this->channelsOf(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $adult)];
        $this->travel(10)->minutes();
        $this->runMoments();
        $this->runMoments();

        $this->assertSame([[], ['email']], $first, 'The text waited, and the other adult was told at once.');
        $this->assertSame([$this->e164($number)], $this->textsTo($number), 'The next run sent the text, once.');
        $this->assertSame(['email', 'text'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer));
        $this->assertSame(['email'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE_HOUSEHOLD, $adult), 'The other adult was told once.');
        $this->assertCount(1, $this->outbox->to($this->emailOfPerson($adult)), 'Nothing went to the other adult twice.');
    }

    public function test_a_lone_text_the_transport_cannot_take_is_sent_on_the_next_run_once(): void
    {
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $this->settings->set(TextSettings::DECENT_FROM, 14);
        $this->settings->set(TextSettings::DECENT_UNTIL, 20);
        $family = $this->family();
        $payer = $family['payer'];
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        $this->failedDues($family);

        $this->travelToFinalNotice();
        $this->runMoments();
        $this->outbox->unavailable[$this->e164($number)] = 1;
        $this->travel(3)->hours();
        $this->runMoments();
        $waited = $this->textsTo($number);
        $this->travel(10)->minutes();
        $this->runMoments();
        $this->runMoments();

        $this->assertSame([], $waited);
        $this->assertSame([$this->e164($number)], $this->textsTo($number));
        $this->assertSame(['email', 'text'], $this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer));
    }

    public function test_on_the_day_daylight_time_changes_the_text_waits_for_the_hour_on_the_wall_clock(): void
    {
        $zone = 'America/New_York';
        $now = CarbonImmutable::now('UTC');
        $change = null;
        foreach ((new \DateTimeZone($zone))->getTransitions($now->getTimestamp() + 90 * 86400, $now->getTimestamp() + 500 * 86400) as $index => $transition) {
            if ($index > 0) {
                $change = CarbonImmutable::createFromTimestamp($transition['ts'], $zone);
                break;
            }
        }
        $this->assertNotNull($change, 'The zone changes its clocks within the year.');
        // The day after the change is the day the final notice is due.
        $dueDay = $change->addDay()->format('Y-m-d');
        $this->travelTo(CarbonImmutable::parse($dueDay.' 12:00', 'UTC')->subDays(20 + MembershipFixture::GRACE_DAYS - 1));
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, $zone);
        $this->settings->set(RecoverySettings::FINAL_NOTICE_BY_TEXT, true);
        $this->settings->set(TextSettings::DECENT_FROM, 14);
        $this->settings->set(TextSettings::DECENT_UNTIL, 20);
        $family = $this->family();
        $payer = $family['payer'];
        $number = $this->phone($payer);
        $this->consent($payer, $number);
        $this->travel(20)->days();
        $this->failedDues($family);

        $this->travelToFinalNotice();
        $this->runMoments();
        $this->travelTo(CarbonImmutable::parse($dueDay.' 13:59', $zone));
        $this->runMoments();
        $before = $this->textsTo($number);
        $this->travelTo(CarbonImmutable::parse($dueDay.' 14:00', $zone));
        $this->runMoments();

        $this->assertSame(['email'], array_values(array_diff($this->channelsOf(RecoveryNotices::FINAL_NOTICE, $payer), ['text'])), 'The notice went in the morning.');
        $this->assertSame([], $before, 'A minute before the hour on the wall clock, no text.');
        $this->assertSame([$this->e164($number)], $this->textsTo($number), 'At the hour, the text.');
    }

    /**
     * A family membership, whose period ends twenty days on.
     *
     * @return array{membership: Membership, payer: Person, adult: Person}
     */
    private function family(): array
    {
        ['membership' => $membership, 'payer' => $payer, 'adult' => $adult] = $this->fixture->family();

        return ['membership' => $membership, 'payer' => $payer, 'adult' => $adult];
    }

    /**
     * Move to the day a family's period ends and fail its dues there, opening its case.
     *
     * @param  array{membership: Membership, payer: Person, adult: Person}  $family  The family.
     * @return array{invoice: Invoice, case: RecoveryCase} The dues' invoice and its case.
     */
    private function failedDues(array $family): array
    {
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($family['payer'], 'neverWorks', InvoiceLineType::MembershipTerm, $family['membership']->public_id);

        return ['invoice' => $invoice, 'case' => $this->openCase($invoice, $charge)];
    }

    /**
     * Move the clock from the day the period ended to noon of the day the final notice is due, the
     * setting's days before grace ends.
     */
    private function travelToFinalNotice(): void
    {
        $this->travel(MembershipFixture::GRACE_DAYS - 1)->days();
    }

    /**
     * Give a person a number for messages and confirm it as theirs.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $number  The number as written; a made-up one when null.
     * @return string The number as written.
     */
    private function phone(Person $person, ?string $number = null): string
    {
        $number ??= sprintf('+1 555 %03d %04d', random_int(100, 999), random_int(0, 9999));
        $this->app->make(PersonRepository::class)->updateDetails($person, new UpdateDetailsRequest(changesPhone: true, phone: $number));
        $this->changePhonePoint($person, static function (ContactPoint $point): void {
            $point->confirmed_at = CarbonImmutable::now()->utc();
        });

        return $number;
    }

    /**
     * Take back the confirmation of a person's number.
     *
     * @param  Person  $person  The person.
     */
    private function unconfirm(Person $person): void
    {
        $this->changePhonePoint($person, static function (ContactPoint $point): void {
            $point->confirmed_at = null;
        });
    }

    /**
     * Change a person's number for messages by its record's own audited save.
     *
     * @param  Person  $person  The person.
     * @param  \Closure(ContactPoint): void  $change  The change.
     */
    private function changePhonePoint(Person $person, \Closure $change): void
    {
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person, $change): bool {
            $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'phone')->where('for_messages', true)->firstOrFail();
            $change($point);
            $point->save();

            return true;
        }));
    }

    /**
     * A person's consent to texts at their number, given as they give it in the portal.
     *
     * @param  Person  $person  The person.
     * @param  string  $number  The number as written.
     */
    private function consent(Person $person, string $number): void
    {
        $book = $this->app->make(TextConsentRepository::class);
        $consent = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(static fn (): mixed => $book->give($person, $number, $book->wordingVersion(), NotificationTextConsentPlace::Portal)));
        $this->assertInstanceOf(TextConsent::class, $consent);
    }

    /**
     * Tie a person to an account at the transport, as an admin would.
     *
     * @param  Person  $person  The person.
     */
    private function tieChat(Person $person): void
    {
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->link($person, $this->transport, $account, LinkedBy::Hand));
    }

    /**
     * The channels a notice was recorded on for a person, each as often as it was, sorted.
     *
     * @param  string  $key  The notice's key.
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function channelsOf(string $key, Person $person): array
    {
        $channels = array_map(static fn (Message $message): string => $message->channel->value, array_values((new Message)->newQuery()->where('person_id', $person->id)->where('notification_key', $key)->get()->all()));
        sort($channels);

        return $channels;
    }

    /**
     * A number as written, in E.164 as the transport is handed it.
     *
     * @param  string  $number  The number as written.
     */
    private function e164(string $number): string
    {
        return '+'.preg_replace('/\D/', '', $number);
    }

    /**
     * The email address messages to a person go to.
     *
     * @param  Person  $person  The person.
     */
    private function emailOfPerson(Person $person): string
    {
        return (string) (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_messages', true)->where('type', 'email')->value('value');
    }

    /**
     * The numbers of the texts the transport was handed that went to any of some numbers, in E.164, in
     * the order it took them. The cases of the class's other tests are still on file, so a test looks only
     * at its own people's numbers.
     *
     * @param  string  ...$numbers  The numbers as written.
     * @return list<string>
     */
    private function textsTo(string ...$numbers): array
    {
        $wanted = array_map($this->e164(...), $numbers);
        $texts = [];
        foreach ($this->outbox->carried as $carried) {
            $to = (string) $carried['message']->to->address;
            if ($carried['message']->channel->value === 'text' && in_array($to, $wanted, true)) {
                $texts[] = $to;
            }
        }

        return $texts;
    }
}
