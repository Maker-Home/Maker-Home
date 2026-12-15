<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Imports\ImportLink;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\ProgramFixture;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\Tests\RecordedAccount;
use Plugins\WildApricot\Tests\RecordedPause;
use Plugins\WildApricot\Tests\SteppingClock;
use Plugins\WildApricot\WildApricotImportSource;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\RecordedImportSource;
use Tests\Support\Imports\RecordedSources;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The account's plugin and the core's import together (docs/design.md MIG-2, MIG-3, MIG-25): the core's
 * engine runs the real plugin over a recorded account, through the registry and its guard, with the
 * declared abilities of the plugin's own manifest. The field map the account is to be set with is read
 * whole, and nothing it gives is refused by the plugin or by the core; who is a member follows the switch
 * the account keeps on each membership; and a first bring larger than one run is carried over several,
 * each placing whole payers, after which a run with nothing new asks the account for its lists alone; and
 * an event whose title is a program's is brought as its class, its host its instructor, with a registration.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ImportRecordedAccountTest extends ImportsTestCase
{
    /** The field map the account is to be set with, whole. */
    private const string FIELD_MAP = <<<'JSON'
        {"people":{"name":["FirstName","LastName"],"email":"Email","phone":"Phone","householdRef":"Bundle ID","householdPayer":{"from":"Member role","equals":"Bundle Administrator"},"chatAccount":{"from":"slackid","matches":"^U[A-Z0-9]{8,10}$"},"subscriptionReference":{"from":"Paypal Subscription ID","matches":"^I-[A-Z0-9]{12}$"},"subscriptionPayerEmail":"Paypal Email"},"memberships":{"planRef":"MembershipLevel.Id","paidThrough":"Renewal due","inForce":"MembershipEnabled","memberSince":"Member since","renewsAutomatically":{"from":"MemberRenewalType","equals":"Automatic"},"status":{"from":"Status","values":{"Active":"good","PendingRenewal":"grace","Lapsed":"lapsed","PendingNew":"pending","PendingUpgrade":"good"}}},"invoices":{"personRef":"Contact.Id","raisedOn":"DocumentDate","paidAmount":"PaidAmount","total":"Value","invoiceType":{"from":"OrderType","values":{"MembershipRenewal":"renewal","MembershipApplication":"joining","MembershipLevelChange":"planChange","SessionRegistration":"checkout","Undefined":"byHand"}}},"invoiceLines":{"words":"Notes","amount":"Value","type":{"from":"OrderDetailType","values":{"MemberLevel":"membershipTerm","SessionRegistration":"classSeat","Unspecified":"fee"}}},"payments":{"personRef":"Contact.Id","amount":"Value","receivedOn":"DocumentDate","paymentMethod":{"from":"Tender.Name","values":{"8am Affinipay Recurring Payment":"plugin","8am Affinipay Payment":"plugin","PayPal":"plugin","PayPal Express Checkout":"plugin","Cash":"cash","Check":"check","Wire transfer":"transfer"}},"cardLastDigits":"PaymentMethodID","note":"PublicComment","refundedAmount":"RefundedAmount","paymentType":{"from":"Type","values":{"DonationPayment":"donation"}}}}
        JSON;

    /** The account's membership level the tests' contacts hold. */
    private const int LEVEL = 7;

    /** A grace far longer than a day, so a membership that read grace could not be mistaken for ended. */
    private const int GRACE_DAYS = 30;

    /** How many payers the large account holds: more than two groups of a run's full read. */
    private const int PAYERS = 60;

    /** How far the clock moves at each read in full of the large account: more than a run's share at once. */
    private const int SLOW_SECONDS = 20;

    private RecordedSources $sources;

    private RecordedAccount $account;

    private SteppingClock $clock;

    /** The first of the contact ids of the test's own, so no contact meets a person an earlier test made. */
    private int $base;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sources = new RecordedSources;
        $this->swap(RecordedSources::class, $this->sources);
        $this->account = new RecordedAccount;
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->base = random_int(100, 9_000) * 1_000;
    }

    public function test_the_account_read_through_its_whole_field_map_is_placed_with_no_name_refused_on_either_side(): void
    {
        $source = $this->accountSource();
        $plan = $this->memberships->plan(2, self::GRACE_DAYS);
        $this->mapLevel($source, $plan);
        $payer = $this->base + 1;
        $partner = $this->base + 2;
        $other = $this->base + 3;
        $since = RecordedAccount::memberSince($this->clock->now()->modify('-400 days'));
        $due = RecordedAccount::renewalDue($this->clock->now()->modify('+20 days'));
        $this->account->hold(
            RecordedAccount::contact($payer, 'Ada', $this->clock->now(), self::LEVEL, ['Member since' => $since, 'Renewal due' => $due, 'Bundle ID' => $this->base, 'Member role' => 'Bundle Administrator', 'slackid' => 'UABCDE12345'], renewal: 'Automatic'),
            RecordedAccount::contact($partner, 'Bo', $this->clock->now(), self::LEVEL, ['Member since' => $since, 'Renewal due' => $due, 'Bundle ID' => $this->base, 'Member role' => 'Bundle member', 'slackid' => 'not a chat id']),
            RecordedAccount::contact($other, 'Cy', $this->clock->now()),
        );
        $date = (new \DateTimeImmutable($this->day(-6)))->format('Y-m-d\T00:00:00');
        $this->account->holdInvoice($this->base + 801, $payer, $date, [
            ['Value' => 50.0, 'OrderDetailType' => 'MemberLevel', 'Notes' => 'Membership', 'Taxes' => null],
            ['Value' => 12.5, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Cubby', 'Taxes' => null],
        ], 62.5);
        $this->account->holdInvoice($this->base + 802, $other, $date, [['Value' => 20.0, 'OrderDetailType' => 'SessionRegistration', 'Notes' => 'Workshop', 'Taxes' => null]], 20.0);
        $this->account->holdPayment($this->base + 901, $payer, $date, 62.5, '8am Affinipay Recurring Payment', 'Visa card ending with *4242', [$this->base + 801 => 62.5], publicComment: 'Thanks');
        $this->account->holdPayment($this->base + 902, $other, $date, 20.0, 'Cash', '', [$this->base + 802 => 20.0]);
        $this->account->holdPayment($this->base + 903, $other, $date, 15.0, 'Wire transfer', '', []);
        $this->account->holdPayment($this->base + 904, $payer, $date, 25.0, 'Check', '', [], 'DonationPayment');

        $first = $this->importFrom($source);
        $second = $this->importFrom($source);

        foreach ([$first, $second] as $run) {
            $this->assertSame(ImportRunState::Finished, $run->state, 'The run finished: the plugin refused no name of the map.');
            $this->assertSame([], $this->notPlacedOf($run), 'The core placed every record the map gave.');
            $this->assertSame(0, $run->refusedCount);
        }
        $ada = $this->personOf($source, (string) $payer);
        $this->assertSame('Ada Sample', $ada->display_name);
        $membership = $this->stored(Membership::class)->whereKey($this->linkOf($source, ImportLinkType::Membership, $payer.':'.self::LEVEL)->localId())->sole();
        $this->assertSame($plan->id, $membership->plan_id);
        $this->assertSame(MembershipStatus::Good, $this->getStatusNow($membership));
        $invoice = $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, (string) ($this->base + 801)))->sole();
        $this->assertSame($ada->id, $invoice->payer_person_id);
        $byCard = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, (string) ($this->base + 901)))->sole();
        $this->assertSame([6250, '4242'], [$byCard->amount, $this->stored(ImportedPaymentDetail::class)->where('payment_id', $byCard->id)->sole()->card_last_digits]);
        $this->assertSame(2, $this->stored(Payment::class)->whereIn('reference', [MoneyImport::paymentKey($source->id->value, (string) ($this->base + 902)), MoneyImport::paymentKey($source->id->value, (string) ($this->base + 903))])->count());
        $comparison = $this->comparison($second);
        $this->assertContains(['invoices', 2, 2], $comparison);
        $this->assertContains(['payments', 4, 3], $comparison, 'Every payment but the donation\'s is here.');
        $this->assertContains([MoneyImport::INVOICES_TO_BRING, 0, 0], $comparison);
        $this->assertContains([MoneyImport::PAYMENTS_TO_BRING, 0, 0], $comparison);
        $changing = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->method() !== 'GET' && ! ($request->method() === 'POST' && $request->url() === AccountApi::TOKEN_URL)));
        $this->assertNotSame([], $this->account->requests());
        $this->assertSame([], array_map(static fn (Request $request): string => $request->method().' '.$request->url(), $changing), 'It only reads, which its dev mode rests on (D289): every call to the account is a read, and the one other is the exchange of its key for a token.');
    }

    public function test_a_contacts_subscription_id_and_payer_email_are_recorded_for_its_membership_once(): void
    {
        $source = $this->accountSource();
        $provider = $this->paymentPlugin([PaymentAbility::ReportsSubscriptions, PaymentAbility::ReadsSubscriptionPayments]);
        $this->mapLevel($source, $this->memberships->plan(1, self::GRACE_DAYS));
        $payer = $this->base + 1;
        $without = $this->base + 2;
        $reference = 'I-'.strtoupper(bin2hex(random_bytes(6)));
        $email = 'payer-'.$payer.'@example.org';
        $gateway = new FakePaymentGateway;
        $gateway->subscriptionPayments[] = new PaymentSubscriptionPayment($reference, 'PAY-'.$reference, new Money(2500, 'USD'), $this->clock->now()->modify('-10 days'), $email);
        $this->swap(FakePaymentGateway::class, $gateway);
        $due = RecordedAccount::renewalDue(new \DateTimeImmutable($this->day(20)));
        $this->account->hold(
            RecordedAccount::contact($payer, 'Ivy', $this->clock->now(), self::LEVEL, ['Renewal due' => $due, 'Paypal Subscription ID' => $reference, 'Paypal Email' => $email]),
            RecordedAccount::contact($without, 'Juniper', $this->clock->now(), self::LEVEL, ['Renewal due' => $due]),
        );

        $first = $this->importFrom($source);
        $second = $this->importFrom($source);

        $membership = $this->stored(Membership::class)->whereKey($this->linkOf($source, ImportLinkType::Membership, $payer.':'.self::LEVEL)->localId())->sole();
        $recorded = $this->stored(LegacySubscription::class)->where('plugin_id', $provider->recordId)->where('provider_reference', $reference)->sole();
        $this->assertSame([$this->personOf($source, (string) $payer)->id, $membership->id, $email, LegacySubscriptionLinkedBy::Import], [$recorded->person_id, $recorded->membership_id, $recorded->payer_email, $recorded->linked_by]);
        $this->assertSame(0, $this->stored(LegacySubscription::class)->where('person_id', $this->personOf($source, (string) $without)->id)->count(), 'A contact with the field empty has none.');
        foreach ([$first, $second] as $run) {
            $this->assertSame([], $this->notPlacedOf($run));
            $this->assertContains(['legacy subscriptions', 1, 1], $this->comparison($run));
        }
        $this->assertSame([0, 0], [$second->madeCount, $second->changedCount], 'A second run writes nothing.');
    }

    public function test_who_is_a_member_follows_the_switch_the_account_keeps_on_each_membership(): void
    {
        $source = $this->accountSource();
        $this->mapLevel($source, $this->memberships->plan(1, self::GRACE_DAYS));
        $off = $this->base + 1;
        $member = $this->base + 2;
        $lapsedDue = RecordedAccount::renewalDue(new \DateTimeImmutable($this->day(-2)));
        $this->account->hold(
            RecordedAccount::contact($off, 'Ash', $this->clock->now(), self::LEVEL, ['Renewal due' => RecordedAccount::renewalDue(new \DateTimeImmutable($this->day(20)))], enabled: false),
            RecordedAccount::contact($member, 'Birch', $this->clock->now(), self::LEVEL, ['Renewal due' => $lapsedDue]),
        );

        $this->importFrom($source);

        $this->personOf($source, (string) $off);
        $this->assertNull($this->linkOrNull($source, ImportLinkType::Membership, $off.':'.self::LEVEL), 'Switched off at the first run, it opens no membership.');
        $this->assertSame(0, $this->stored(Membership::class)->where('person_id', $this->personOf($source, (string) $off)->id)->count());
        $held = $this->stored(Membership::class)->whereKey($this->linkOf($source, ImportLinkType::Membership, $member.':'.self::LEVEL)->localId())->sole();
        $this->assertSame(MembershipStatus::Grace, $this->getStatusNow($held), 'In force with its last paid day just passed, it reads grace.');

        $this->account->remove($member);
        $this->account->hold(RecordedAccount::contact($member, 'Birch', $this->clock->now(), self::LEVEL, ['Renewal due' => $lapsedDue], enabled: false));
        $second = $this->importFrom($source);

        $ended = $this->stored(Membership::class)->whereKey($held->id)->sole();
        $this->assertSame(MembershipStatus::Ended, $this->getStatusNow($ended), 'Switched off between two runs, it reads ended on the day of the second, and never grace.');
        $this->assertSame([], $this->notPlacedOf($second));

        $this->account->remove($member);
        $this->account->hold(RecordedAccount::contact($member, 'Birch', $this->clock->now(), self::LEVEL, ['Renewal due' => RecordedAccount::renewalDue(new \DateTimeImmutable($this->day(50)))]));
        $third = $this->importFrom($source);

        $fresh = $this->stored(Membership::class)->whereKey($this->linkOf($source, ImportLinkType::Membership, $member.':'.self::LEVEL)->localId())->sole();
        $this->assertNotSame($held->id, $fresh->id, 'Switched on again, it is placed afresh.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusNow($fresh));
        $this->assertSame(MembershipStatus::Ended, $this->getStatusNow($this->stored(Membership::class)->whereKey($held->id)->sole()), 'The one ended stays ended.');
        $this->assertSame([], $this->notPlacedOf($third));
    }

    public function test_an_event_of_the_account_whose_title_is_a_programs_is_brought_as_its_class_with_its_host_as_instructor_and_a_registration(): void
    {
        $source = $this->accountSource();
        $program = $this->app->make(ProgramFixture::class)->withTwoPrices(1500, 2500, 0, 12);
        $hostContact = $this->base + 1;
        $registrant = $this->base + 2;
        $host = $this->people->withSignIn();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->link($source->recordId ?? throw new \LogicException('A source installed is on record.'), ImportLinkType::Person, (string) $hostContact, $host->id));
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $host));
        $this->account->hold(RecordedAccount::contact($hostContact, 'Hale', $this->clock->now()), RecordedAccount::contact($registrant, 'Iris', $this->clock->now()));
        $start = $this->clock->now()->setTimezone(new \DateTimeZone('-05:00'))->modify('+5 days')->setTime(18, 0);
        $sessionId = $this->base + 50;
        $this->account->holdEvent(
            RecordedAccount::event($sessionId, $program->name, $start->format('Y-m-d\TH:i:sP'), $start->modify('+3 hours')->format('Y-m-d\TH:i:sP'), ['RegistrationsLimit' => 12, 'Details' => ['RegistrationTypes' => [
                RecordedAccount::ticket(1, 'Everyone', 25.0), RecordedAccount::ticket(2, 'MembersOnly', 15.0), RecordedAccount::ticket(3, 'CodeRequired', 0.0),
            ]]]),
            RecordedAccount::registration($this->base + 501, $sessionId, $hostContact, 3),
            RecordedAccount::registration($this->base + 502, $sessionId, $registrant, 1),
        );

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $run->state, (string) $run->failure);
        $link = $this->linkOf($source, ImportLinkType::Event, (string) $sessionId);
        $session = $this->stored(Session::class)->whereKey($link->session_id)->sole();
        $this->assertSame($program->id, $session->program_id, 'A class of the program its title names.');
        $this->assertSame([$host->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(SessionInstructors::class)->of([$session])[$session->id] ?? []), 'Its host is its instructor.');
        $registrations = $this->stored(Registration::class)->where('session_id', $session->id)->get();
        $this->assertSame([$this->personOf($source, (string) $registrant)->id], $registrations->pluck('person_id')->all(), 'One registration, the registrant\'s; the host\'s is no seat.');
        $this->assertNull($this->linkOrNull($source, ImportLinkType::Registration, (string) ($this->base + 501)));
        $this->assertNotNull($this->linkOrNull($source, ImportLinkType::Registration, (string) ($this->base + 502)));
        $changing = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->method() !== 'GET' && $request->url() !== AccountApi::TOKEN_URL));
        $this->assertSame([], array_map(static fn (Request $request): string => $request->method().' '.$request->url(), $changing), 'It only reads.');
    }

    #[Group('slow')]
    public function test_an_account_larger_than_one_run_is_brought_over_several_whole_payer_by_whole_payer_and_a_run_with_nothing_new_asks_for_the_lists_alone(): void
    {
        $source = $this->accountSource(self::SLOW_SECONDS);
        // Long enough for every page of one group of payers to start inside the run's limit, less one call's room; short enough that a group passes the run's share.
        $this->settings->set(ImportSettings::RUN_SECONDS, 5 * ImportSettings::LEAST_RUN_SECONDS);
        $date = (new \DateTimeImmutable($this->day(-5)))->format('Y-m-d\T00:00:00');
        for ($n = 1; $n <= self::PAYERS; $n++) {
            $contact = $this->base + $n;
            $this->account->hold(RecordedAccount::contact($contact, "Payer{$n}", $this->clock->now()));
            $this->account->holdInvoice($this->base + 100_000 + $n, $contact, $date, [['Value' => 10.0 + $n, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Fee', 'Taxes' => null]], 10.0 + $n);
            $this->account->holdPayment($this->base + 200_000 + $n, $contact, $date, 10.0 + $n, 'Check', '', [$this->base + 100_000 + $n => 10.0 + $n]);
        }
        // Two sessions that have ended, each with a registration: brought by the first run, and never read in full again.
        $evening = $this->clock->now()->setTimezone(new \DateTimeZone('-05:00'))->setTime(18, 0);
        $sessions = [];
        foreach ([1, 2] as $n) {
            $sessions[$n] = $this->base + 300_000 + $n;
            $this->account->holdEvent(
                RecordedAccount::event($sessions[$n], "Sample evening {$n}", $evening->modify("-{$n} days")->format('Y-m-d\TH:i:sP'), $evening->modify("-{$n} days +2 hours")->format('Y-m-d\TH:i:sP')),
                RecordedAccount::registration($this->base + 310_000 + $n, $sessions[$n], $this->base + $n, 1),
            );
        }

        $first = $this->importFrom($source);

        foreach ($sessions as $sessionId) {
            $this->linkOf($source, ImportLinkType::Event, (string) $sessionId);
        }
        $this->assertSame([], $this->broughtPayers($source), 'Nobody was placed before the first run, so no payer is read in full.');
        $this->assertContains([MoneyImport::INVOICES_TO_BRING, self::PAYERS, 0], $this->comparison($first));
        $brought = [];
        $runs = 0;
        do {
            $run = $this->importFrom($source);
            $runs++;
            $this->assertSame(ImportRunState::Finished, $run->state, (string) $run->failure);
            $now = $this->broughtPayers($source);
            $this->assertNotSame($brought, $now, 'Every run brings some.');
            $this->assertSame([], array_values(array_diff($brought, $now)), 'Nothing brought before is lost.');
            $this->assertTrue(count($now) % ImportEngine::FULL_READ_PAYERS === 0 || count($now) === self::PAYERS, 'Each run places whole groups of whole payers.');
            $brought = $now;
        } while (! in_array([MoneyImport::INVOICES_TO_BRING, 0, 0], $this->comparison($run), true) && $runs < 10);

        $this->assertSame((int) ceil(self::PAYERS / ImportEngine::FULL_READ_PAYERS), $runs, 'The bring is carried over as many runs as there are groups of payers.');
        $this->assertCount(self::PAYERS, $brought);
        $this->assertContains([MoneyImport::PAYMENTS_TO_BRING, 0, 0], $this->comparison($run));
        $before = count($this->account->requests());

        $idle = $this->importFrom($source);

        $calls = array_values(array_filter(array_slice($this->account->requests(), $before), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_URL));
        $this->assertSame([0, 0], [$idle->madeCount, $idle->changedCount]);
        $this->assertSame([], array_values(array_filter($calls, static fn (Request $request): bool => preg_match('~/(invoices|payments|events)/\d+|/paymentAllocations|/eventregistrations~', $request->url()) === 1)), 'No document and no event is read by its id, and no event\'s registrations.');
        // People: the fields, the count, the ids and the pages of contacts; memberships the same; each outline, sessions' included: the time zone, two counts and one page; the plans: the account's currency and the count of levels, of which it holds none.
        $contactPages = (int) ceil(self::PAYERS / WildApricotImportSource::PAGE_SIZE);
        $this->assertCount(2 * (3 + $contactPages) + 3 * 4 + 2, $calls, 'A run with nothing new makes only the lists\' requests.');
    }

    /**
     * The account's plugin over the recorded account, in use, declaring its own manifest's abilities.
     *
     * @param  int  $slowSeconds  How far the clock moves at each read in full; 0 for not at all.
     */
    private function accountSource(int $slowSeconds = 0): InstalledPlugin
    {
        $manifest = json_decode((string) file_get_contents(base_path('plugins/WildApricot/manifest.json')), true, 8, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '3',
            'class' => RecordedImportSource::class,
            'abilities' => $manifest['abilities'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->sources->hold($name, new WildApricotImportSource(
            new PluginContext('WildApricot', new PluginSettings(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP]), new MemoryPluginStore),
            new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock)),
        ), $slowSeconds);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $enabled = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse)));
        $this->assertInstanceOf(InstalledPlugin::class, $enabled);

        return $enabled;
    }

    /**
     * Map the account's level to a plan here: the account's id for a level is a number.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  Plan  $plan  The plan here.
     */
    private function mapLevel(InstalledPlugin $source, Plan $plan): void
    {
        $map = $this->settings->structured(ImportSettings::PLAN_MAP);
        $map[$source->name()] = [self::LEVEL => $plan->public_id];
        $this->settings->set(ImportSettings::PLAN_MAP, $map);
    }

    /**
     * The contact ids, less the test's base, of the payers whose invoice and payment are both brought here,
     * in order. A payer with one of the two brought and not the other fails the test, since a payer's
     * documents are brought whole or not at all.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return list<int>
     */
    private function broughtPayers(InstalledPlugin $source): array
    {
        $invoices = DB::table('invoices')->where('origin_key', 'like', MoneyImport::invoiceKey($source->id->value, '').'%')->pluck('origin_key')
            ->map(fn (mixed $key): int => (int) substr((string) $key, strlen(MoneyImport::invoiceKey($source->id->value, ''))) - $this->base - 100_000)->all();
        $payments = DB::table('payments')->where('reference', 'like', MoneyImport::paymentKey($source->id->value, '').'%')->pluck('reference')
            ->map(fn (mixed $key): int => (int) substr((string) $key, strlen(MoneyImport::paymentKey($source->id->value, ''))) - $this->base - 200_000)->all();
        sort($invoices);
        sort($payments);
        $this->assertSame($invoices, $payments, 'Each payer\'s documents are brought whole or not at all.');

        return $invoices;
    }

    /**
     * A run's link of a type, by the source's id.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ImportLinkType  $type  The type of link.
     * @param  string  $externalId  The source's id.
     */
    private function linkOf(InstalledPlugin $source, ImportLinkType $type, string $externalId): ImportLink
    {
        $link = $this->linkOrNull($source, $type, $externalId);
        $this->assertNotNull($link, "A link of {$type->value} {$externalId} is made.");

        return $link;
    }

    /**
     * A source's last link of a type, by the source's id, or null where none was made.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ImportLinkType  $type  The type of link.
     * @param  string  $externalId  The source's id.
     */
    private function linkOrNull(InstalledPlugin $source, ImportLinkType $type, string $externalId): ?ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', $type->value)->where('source_reference', $externalId)->orderByDesc('id')->first();
    }

    /**
     * The person a source's id leads to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the person.
     */
    private function personOf(InstalledPlugin $source, string $externalId): Person
    {
        return $this->stored(Person::class)->whereKey($this->linkOf($source, ImportLinkType::Person, $externalId)->localId())->sole();
    }

    /**
     * Where a membership stands now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function getStatusNow(Membership $membership): MembershipStatus
    {
        return $this->app->make(MembershipStatuses::class)->getMembershipStatusAt($membership, \DateTimeImmutable::createFromInterface(now()));
    }
}
