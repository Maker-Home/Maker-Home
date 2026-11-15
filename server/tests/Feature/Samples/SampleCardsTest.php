<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Enums\People\ContactPointKind;
use App\Models\People\Person;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use App\Support\Payments\PaymentsQueue;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\Samples\OrganizationSamples;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;

/**
 * The sample set's saved cards (docs/design.md PAY-9, OPS-6): on a machine whose registry lists the
 * development payment plugin, as a developer's machine's does, a load puts it in use where no other
 * payment plugin is, and gives the sample member and each sample member who pays by the month a saved
 * card, which the operation that lists a person's methods reads as a card ending 4242; registering her
 * for a priced class through the API charges it, and the charge confirms her; a second load saves no
 * card and makes no registration. The test reads the development plugins' folder as a developer's
 * machine does.
 */
final class SampleCardsTest extends ApiTestCase
{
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
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, OrganizationSamples::WAIVER));
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    public function test_the_sample_member_has_a_card_ending_4242_and_registering_for_a_priced_class_charges_it_and_confirms(): void
    {
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada));

        $methods = $this->callOperation('GET', '/api/v1/people/'.$ada->public_id.'/paymentMethods', headers: $signedIn['headers'])->assertStatus(200)->json('items');
        $this->assertSame(['Visa', '4242'], [$methods[0]['brand'], $methods[0]['lastFour']]);
        $refused = [];
        $made = null;
        foreach ($this->pricedClassesFor($signedIn['headers']) as $event) {
            $answer = $this->callOperation('POST', '/api/v1/people/'.$ada->public_id.'/eventRegistrations', ['eventId' => $event['id']], [...$signedIn['headers'], 'Idempotency-Key' => 'card-'.bin2hex(random_bytes(8))]);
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

    public function test_a_second_load_saves_no_card_and_makes_no_registration(): void
    {
        $cards = DB::table('payment_methods')->count();
        $registrations = DB::table('event_registrations')->count();
        $this->assertGreaterThan(0, $cards);

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('development payment plugin', $output);
        $this->assertSame($cards, DB::table('payment_methods')->count());
        $this->assertSame($registrations, DB::table('event_registrations')->count());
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
            $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: 'queuedJob:payments'), fn (): mixed => $this->app->call($handle));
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
        $key = DB::table('contact_points')->where('kind', ContactPointKind::Email->value)->where('value', $email)->value('person_id');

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
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: 'sampleData'), $work);
    }
}
