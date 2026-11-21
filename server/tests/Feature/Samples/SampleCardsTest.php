<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\QueueKey;
use App\Enums\CredentialType;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\People\ContactPointType;
use App\Enums\Queues\QueueRecordType;
use App\Models\People\Person;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Events\EventBook;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsQueue;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Registrations\QuotedRegistrations;
use Tests\Support\Samples\OnlyTheSamplePaymentPlugin;

/**
 * The sample set's saved cards (docs/design.md PAY-9, OPS-6): on a machine whose registry lists the
 * development payment plugin, as a developer's machine's does, a load switches it on where no other
 * payment plugin has a yes in a column of the payment settings, and gives the sample member and each
 * sample member who pays by the month a saved card at it alone, which the operation that lists a person's methods reads as a card ending 4242; registering her
 * for a priced class through the API charges it, and the charge confirms her; a second load saves no
 * card and makes no registration. Three of those members' card payments are disputed, one of them for a
 * seat in a class, and a payment the plugin took for a subscription that matched nobody is held; a
 * second load charges and disputes nothing more. The challenge plugin is installed and left off, since
 * nobody gave it its keys, so public checkout asks no challenge. The test reads the development plugins'
 * folder as a developer's machine does.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SampleCardsTest extends ApiTestCase
{
    use OnlyTheSamplePaymentPlugin;
    use QuotedRegistrations;

    /** How many addresses this class has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5c:'.dechex(++self::$addresses).'::1']);
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->offerOnlyTheSamplePaymentPlugin();
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id));
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    #[Group('slow')]
    public function test_the_sample_member_has_a_card_ending_4242_and_registering_for_a_priced_class_charges_it_and_confirms(): void
    {
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada));

        $methods = $this->callOperation('GET', '/api/v1/people/'.$ada->public_id.'/paymentMethods', headers: $signedIn['headers'])->assertStatus(200)->json('items');
        $this->assertSame(['Visa', '4242'], [$methods[0]['brand'], $methods[0]['lastFour']]);
        $refused = [];
        $made = null;
        foreach ($this->pricedClassesFor($signedIn['headers']) as $event) {
            $answer = $this->callOperation('POST', '/api/v1/people/'.$ada->public_id.'/eventRegistrations', ['eventId' => $event['id'], ...$this->shownTotal($this->app->make(EventBook::class)->find($event['id']) ?? throw new \LogicException('A listed class is on file.'), $ada)], [...$signedIn['headers'], 'Idempotency-Key' => 'card-'.bin2hex(random_bytes(8))]);
            if ($answer->status() === 201) {
                $made = $answer;

                break;
            }
            // A run's earlier loads may leave classes priced in another currency than the run's now.
            $refused[] = (string) $answer->json('error.code');
        }
        $this->assertNotNull($made, 'No priced class took the sample member: '.implode(', ', $refused));
        $this->assertSame('awaitingPayment', $made->json('registrations.0.state'));
        $this->assertSame($methods[0]['id'], $made->json('charge.paymentMethodId'));
        $this->workCharges();

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$made->json('registrations.0.id'), headers: $signedIn['headers'])->assertStatus(200)->assertJsonPath('state', 'confirmed');
    }

    #[Group('slow')]
    public function test_the_set_leaves_the_challenge_plugin_off_and_public_checkout_asks_no_challenge(): void
    {
        $challenges = array_values(array_filter($this->app->make(PluginRegistry::class)->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::ChallengeInterface));

        $this->assertNotSame([], $challenges, 'A challenge plugin is installed.');
        foreach ($challenges as $challenge) {
            $this->assertSame(PluginState::Off, $challenge->state, 'Nobody gave it its keys, so it is off.');
        }
        $this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)->assertJsonPath('state', 'open')->assertJsonPath('challenge', null);
    }

    public function test_three_card_payments_are_disputed_and_a_payment_that_matched_nobody_is_held(): void
    {
        // Other tests of the run open disputes and hold payments of their own: only the set's are counted.
        $samples = $this->samplePeople();
        $disputes = array_filter($this->items(QueueKey::Disputes), static fn (QueueFact $fact): bool => $fact->person !== null && in_array($fact->person->id, $samples, true));
        $people = array_values(array_unique(array_map(static fn (QueueFact $fact): ?string => $fact->person?->public_id, $disputes)));
        sort($people);
        $expected = [$this->person('Dev')->public_id, $this->person('Eli')->public_id, $this->person($this->firstName(4))->public_id];
        sort($expected);

        $this->assertSame($expected, $people, 'Each of the three members has a dispute open.');
        $this->assertSame(1, DB::table('disputes')->join('charges', 'charges.id', '=', 'disputes.charge_id')->join('charge_lines', 'charge_lines.charge_id', '=', 'charges.id')->join('invoice_lines', 'invoice_lines.id', '=', 'charge_lines.invoice_line_id')->whereIn('disputes.person_id', $samples)->where('invoice_lines.type', 'classSeat')->count(), 'One dispute is of a seat in a class.');
        $sampleHeld = DB::table('held_payments')->where('payment_reference', 'sample-subpay-unmatched')->value('public_id');
        $held = array_filter($this->items(QueueKey::PaymentsWithNoMember), static fn (QueueFact $fact): bool => $fact->type === QueueRecordType::HeldPayment && $fact->recordId->value === $sampleHeld);
        $this->assertCount(1, $held, 'The payment that matched nobody is held.');
    }

    public function test_every_sample_card_is_saved_at_the_development_payment_plugin_alone(): void
    {
        $plugin = DB::table('plugins')->where('name', 'SamplePayments')->first(['id', 'state']);
        $this->assertNotNull($plugin, 'The development payment plugin is on record.');
        $at = DB::table('payment_methods')->whereIn('person_id', $this->samplePeople())->whereNull('ended_at')->distinct()->pluck('plugin_id')->all();

        $this->assertSame([(int) $plugin->id], array_map(static fn (mixed $key): int => (int) $key, $at), 'The set\'s cards are at the development payment plugin and nowhere else.');
        $this->assertSame(PluginState::InUse->value, $plugin->state);
    }

    public function test_a_second_load_saves_no_card_and_makes_no_registration(): void
    {
        $disputes = DB::table('disputes')->count();
        $charges = DB::table('charges')->count();
        $cards = DB::table('payment_methods')->count();
        $registrations = DB::table('event_registrations')->count();
        $this->assertGreaterThan(0, $cards);

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('development payment plugin', $output);
        $this->assertSame($cards, DB::table('payment_methods')->count());
        $this->assertSame($registrations, DB::table('event_registrations')->count());
        $this->assertSame($charges, DB::table('charges')->count(), 'No member is charged again.');
        $this->assertSame($disputes, DB::table('disputes')->count(), 'No payment is disputed again.');
    }

    /**
     * The items of one queue now.
     *
     * @param  QueueKey  $key  The queue.
     * @return list<QueueFact>
     */
    private function items(QueueKey $key): array
    {
        $declaration = $this->app->make(QueueDeclarations::class)->find($key);
        $this->assertNotNull($declaration, $key->value);

        return $declaration->reader()->items();
    }

    /**
     * The row keys of the set's people, by the address each is given.
     *
     * @return list<int>
     */
    private function samplePeople(): array
    {
        $emails = array_map(static fn (SamplePerson $sample): string => strtolower($sample->firstName).'.'.strtolower(SampleSetWords::FAMILY_NAME).'@'.SampleSetWords::EMAIL_DOMAIN, SampleRoster::people());

        return array_values(array_map(static fn (mixed $key): int => (int) $key, DB::table('contact_points')->where('type', ContactPointType::Email->value)->whereIn('value', $emails)->pluck('person_id')->all()));
    }

    /**
     * The first name of the sample person of a roster number.
     *
     * @param  int  $number  The roster number.
     */
    private function firstName(int $number): string
    {
        foreach (SampleRoster::people() as $sample) {
            if ($sample->number === $number) {
                return $sample->firstName;
            }
        }
        $this->fail("No sample person is numbered {$number}.");
    }

    /**
     * The coming classes with a member's price above nothing that the caller may register for.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<array<string, mixed>>
     */
    private function pricedClassesFor(array $headers): array
    {
        $found = [];
        $today = CarbonImmutable::now()->utc();
        $query = '/api/v1/events?coming=true&from='.$today->format('Y-m-d').'&until='.$today->addDays(28)->format('Y-m-d');
        $cursor = null;
        do {
            Once::flush();
            $answer = $this->callOperation('GET', $query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $answer->json('items') as $item) {
                if (($item['prices']['member']['amount'] ?? 0) > 0 && $item['yours']['mayRegister'] === true) {
                    $found[] = $item;
                }
            }
            $cursor = $answer->json('nextCursor');
        } while (is_string($cursor));
        $this->assertNotSame([], $found, 'A priced class is open to the sample member.');

        return $found;
    }

    /**
     * Work the payments part's queue of calls to a payment company, as its worker would.
     */
    private function workCharges(): void
    {
        $queue = $this->app->make(PaymentsQueue::class)->name;
        while (($row = DB::table('jobs')->where('queue', $queue)->orderBy('id')->first(['id', 'payload'])) !== null) {
            $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
            $command = unserialize((string) ($payload['data']['command'] ?? ''));
            DB::table('jobs')->where('id', $row->id)->delete();
            $handle = [$command, 'handle'];
            $this->assertIsCallable($handle);
            $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'queuedJob:payments'), fn (): mixed => $this->app->call($handle));
        }
    }

    /**
     * A sample person by their first name.
     *
     * @param  string  $firstName  The name.
     */
    private function person(string $firstName): Person
    {
        $email = strtolower($firstName).'.'.strtolower(SampleSetWords::FAMILY_NAME).'@'.SampleSetWords::EMAIL_DOMAIN;
        $key = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', $email)->value('person_id');

        return (new Person)->newQuery()->whereKey((int) $key)->sole();
    }

    /**
     * Run something as the system acting at a developer's request.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
