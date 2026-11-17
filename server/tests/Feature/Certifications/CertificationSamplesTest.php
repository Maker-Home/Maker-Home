<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Certifications\CertificationState;
use App\Enums\CredentialType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\OrganizationSamples;
use Database\Fixtures\SettingFixture;
use Tests\ApiTestCase;

/**
 * The sample set's certifications (docs/design.md CERT-1, CERT-6, OPS-37), as `mh db load-samples` loads
 * the small set in a test run: every certification the set names, the deleted one deleted, the shops'
 * managed from the access bench's areas; and holdings of them that stand today in every state, worked out
 * by the server. A second load grants nothing more.
 */
final class CertificationSamplesTest extends ApiTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->app->make(ActorContext::class)->actingAs(
            new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'),
            fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, OrganizationSamples::WAIVER),
        );
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    public function test_the_set_holds_each_certification_and_holdings_in_every_state_and_a_second_load_grants_nothing(): void
    {
        $names = array_column(CertificationSamples::CERTIFICATIONS, 0);
        $certifications = (new Certification)->newQuery()->whereIn('name', $names)->get();
        $this->assertSame(count($names), $certifications->count());
        $named = static fn (string $name): Certification => $certifications->where('name', $name)->sole();
        $this->assertNotNull($named('Router table')->retired_at);
        $this->assertSame('Wood shop', $named('Table saw')->area?->name);
        $this->assertSame(AccessBenchFixture::READER_AREA, $named('Orientation')->area?->name);
        $this->assertNull($named('Laser cutter')->area_id);
        $holdings = array_values((new CertificationHolding)->newQuery()->whereIn('certification_id', $certifications->pluck('id'))->get()->all());
        $service = $this->app->make(CertificationHoldings::class);
        $last = $service->lastGrants($holdings);

        $states = [];
        foreach ($holdings as $holding) {
            $states[] = $service->standingOf($holding, $holding->certification, $last[$holding->id], $service->today())->state;
        }

        foreach (CertificationState::cases() as $state) {
            $this->assertContains($state, $states, "A sample holding stands {$state->value} today.");
        }
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertSame(count($holdings), (new CertificationHolding)->newQuery()->whereIn('certification_id', $certifications->pluck('id'))->count());
    }
}
