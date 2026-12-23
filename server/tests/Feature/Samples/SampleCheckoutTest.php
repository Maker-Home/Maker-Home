<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginRegistry;
use App\Services\Sessions\SessionRepository;
use App\Support\Audit\Actor;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsQueue;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\QuotedRegistrations;
use Tests\Support\Samples\OnlyTheSamplePaymentPlugin;

/**
 * The sample set at checkout: the sample member's saved card is charged when she registers for a priced class and the
 * charge confirms her, and the challenge plugin is left off so public checkout asks no challenge (PAY-9, OPS-6).
 *
 * The set is loaded with the development payment plugin, as a developer's machine lists it; the quick tests of the set
 * loaded so are {@see SampleCardsTest}. The tests marked slow are out of the default run: `mh test phpunit integration
 * --group slow`.
 */
#[Group('slow')]
final class SampleCheckoutTest extends SampleSetTestCase
{
    use OnlyTheSamplePaymentPlugin;
    use QuotedRegistrations;

    /**
     * Read the development plugins' folder and offer the development payment plugin alone, as a
     * developer's machine does.
     */
    #[\Override]
    protected function beforeLoad(): void
    {
        $this->withTheDevelopmentPlugins();
    }

    public function test_the_sample_member_has_a_card_ending_4242_and_registering_for_a_priced_class_charges_it_and_confirms(): void
    {
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada));

        $methods = $this->callOperation('GET', '/api/v1/people/'.$ada->public_id.'/paymentMethods', headers: $signedIn['headers'])->assertStatus(200)->json('items');
        $this->assertSame(['Visa', '4242'], [$methods[0]['brand'], $methods[0]['lastFour']]);
        $refused = [];
        $made = null;
        foreach ($this->pricedClassesFor($signedIn['headers']) as $session) {
            $response = $this->callOperation('POST', '/api/v1/people/'.$ada->public_id.'/registrations', ['sessionId' => $session['id'], ...$this->shownTotal($this->app->make(SessionRepository::class)->find($session['id']) ?? throw new \LogicException('A listed class is on file.'), $ada)], [...$signedIn['headers'], 'Idempotency-Key' => 'card-'.bin2hex(random_bytes(8))]);
            if ($response->status() === 201) {
                $made = $response;

                break;
            }
            // A run's earlier loads may leave classes priced in another currency than the run's now.
            $refused[] = (string) $response->json('error.code');
        }
        $this->assertNotNull($made, 'No priced class took the sample member: '.implode(', ', $refused));
        $this->assertSame('awaitingPayment', $made->json('registrations.0.state'));
        $this->assertSame($methods[0]['id'], $made->json('charge.paymentMethodId'));
        $this->workCharges();

        $this->callOperation('GET', '/api/v1/registrations/'.$made->json('registrations.0.id'), headers: $signedIn['headers'])->assertStatus(200)->assertJsonPath('state', 'confirmed');
    }

    public function test_the_set_leaves_the_challenge_plugin_off_and_public_checkout_asks_no_challenge(): void
    {
        $challenges = array_values(array_filter($this->app->make(PluginRegistry::class)->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::ChallengeInterface));

        $this->assertNotSame([], $challenges, 'A challenge plugin is installed.');
        foreach ($challenges as $challenge) {
            $this->assertSame(PluginState::Off, $challenge->state, 'Nobody gave it its keys, so it is off.');
        }
        $this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)->assertJsonPath('state', 'open')->assertJsonPath('challenge', null);
    }

    /**
     * The coming sessions with a member's price above nothing that the caller may register for.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<array<string, mixed>>
     */
    private function pricedClassesFor(array $headers): array
    {
        $found = [];
        $today = CarbonImmutable::now()->utc();
        $query = '/api/v1/sessions?coming=true&from='.$today->format('Y-m-d').'&until='.$today->addDays(28)->format('Y-m-d');
        $cursor = null;
        do {
            Once::flush();
            $response = $this->callOperation('GET', $query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                if (($item['pricingLevels'][0]['memberPrice']['amount'] ?? 0) > 0 && $item['yours']['mayRegister'] === true) {
                    $found[] = $item;
                }
            }
            $cursor = $response->json('nextCursor');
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
}
