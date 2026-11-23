<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\ActorContext;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Certifications\CertificationState;
use App\Enums\Certifications\GrantMethod;
use App\Enums\CredentialType;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Requirements\Requirement;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Access\PlaceRequirements;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationRequirements;
use App\Services\Courses\CourseCertifications;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessWords;
use App\Support\Access\PlaceRequirement;
use App\Support\ActedBy;
use App\Support\Areas\AreaChain;
use App\Support\Audit\Actor;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Requirements\JoinedRequirement;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleAreas;
use Database\Fixtures\Samples\SampleRequirements;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The sample set's certifications (docs/design.md CERT-1, CERT-6, OPS-37), as `mh db load-samples` loads
 * the small set in a test run: every certification the set names, the deleted one deleted, the shops'
 * managed from the access bench's areas; and holdings of them that stand today in every state, worked out
 * by the server. A second load grants nothing more. The site and the building mark the orientation as
 * required, so it is required to enter, and the site lists the liability waiver and the ID check, which the
 * building asks from it,
 * the machines list their own, the jointer class requires the wood shop safety that the woodshop safety
 * class grants, the bench people answer at the bench reader's place as their standing
 * says, and a member without the orientation is refused as not certified until it is granted. The
 * orientation's own list asks the access card alone, every holder of it meets its joined list, the site's
 * among it, a member not yet oriented has no ID check, and a second load adds nothing to any of it (CERT-15).
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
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
            fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id),
        );
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    public function test_the_orientation_lists_the_access_card_alone_every_holder_meets_its_joined_list_and_a_second_load_adds_nothing(): void
    {
        $orientation = (new Certification)->newQuery()->where('name', CertificationSamples::CERTIFICATIONS['orientation'][0])->sole();
        $own = (new Requirement)->newQuery()->where('certification_id', $orientation->id)->orderBy('position')->get();
        $this->assertSame([[RequirementType::Credential, CredentialAccepts::AccessCard]], $own->map(static fn (Requirement $requirement): array => [$requirement->type, $requirement->accepts])->all(), 'Its own list is the access card alone.');
        $requirements = $this->app->make(CertificationRequirements::class);
        $this->assertSame(['agreement', 'identityCheck', 'credential'], array_map(static fn (JoinedRequirement $joined): string => $joined->requirement->type->value, $requirements->joined([$orientation])[$orientation->id] ?? []), 'It takes the waiver and the ID check from the site.');
        $holders = array_values(array_unique((new CertificationHolding)->newQuery()->where('certification_id', $orientation->id)->whereNull('revoked_at')->pluck('person_id')->all()));
        $this->assertNotSame([], $holders);
        $people = array_values((new Person)->newQuery()->whereKey($holders)->get()->all());
        $this->assertSame([], $requirements->unmet($people, [$orientation], now()->toDateTimeImmutable()), 'Every holder of the orientation meets its joined list.');
        $member = (new Membership)->newQuery()->whereNotIn('person_id', $holders)->whereNotIn('person_id', DB::table('identity_checks')->select('person_id'))->exists();
        $this->assertTrue($member, 'A member who has joined and not yet done orientation has no ID check.');
        $counts = [DB::table('identity_checks')->count(), DB::table('access_cards')->count(), DB::table('agreement_signatures')->count()];

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame($counts, [DB::table('identity_checks')->count(), DB::table('access_cards')->count(), DB::table('agreement_signatures')->count()], 'A second load records no check, assigns no card and signs nothing.');
    }

    #[Group('slow')]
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

    public function test_the_sample_places_require_them_and_the_bench_people_keep_their_answers_while_a_member_without_the_orientation_is_refused(): void
    {
        $areas = $this->app->make(SampleAreas::class);
        $building = $areas->named(AccessBenchFixture::READER_AREA);
        $this->assertNotNull($building);
        $decision = $this->app->make(AccessDecision::class);
        $ask = static fn (Person $person, Tool|Area $place): AccessAnswer => $decision->decide(new AccessQuestion($person, new \DateTimeImmutable, true, null, AccessCredentialType::Badge, 1, $place));
        $expected = [
            AccessBenchFixture::GOOD_STANDING => [true, [], null],
            AccessBenchFixture::IN_GRACE => [true, [], AccessNotice::PaymentOverdue],
            AccessBenchFixture::SUSPENDED => [false, [AccessReason::Suspended], null],
            AccessBenchFixture::NO_MEMBERSHIP => [false, [AccessReason::NoMembership], null],
            AccessBenchFixture::NOT_JOINED_YET => [false, [AccessReason::MembershipPending], null],
            AccessBenchFixture::LAPSED => [false, [AccessReason::MembershipLapsed], null],
        ];
        foreach ($expected as $code => $answer) {
            $person = $this->app->make(AccessBenchFixture::class)->personOf($code);
            $this->assertInstanceOf(Person::class, $person);
            $given = $ask($person, $building);
            $this->assertSame($answer, [$given->allowed, $given->reasons, $given->notice], AccessBenchFixture::PEOPLE[$code][0].' answers as before at the bench reader\'s place.');
        }

        $saw = (new Tool)->newQuery()->where('name', 'Table saw')->sole();
        $requirements = $this->app->make(PlaceRequirements::class)->ofTool($saw, $saw->area?->chain() ?? new AreaChain([]));
        $this->assertSame([['Table saw', true, null], ['Orientation', true, AccessBenchFixture::READER_AREA]], array_map(static fn (PlaceRequirement $requirement): array => [$requirement->certification->name, $requirement->required, $requirement->from?->name], $requirements));
        $jointer = (new Course)->newQuery()->where('name', SampleSetWords::COURSES['jointerPlanerBandsaw'][0])->sole();
        $required = $this->app->make(CourseCertifications::class)->requiredOf([$jointer->id])[$jointer->id] ?? [];
        $this->assertSame([['Wood shop safety', SampleSetWords::COURSES['woodshopSafety'][0]]], array_map(static fn (Certification $certification): array => [$certification->name, $certification->course?->name], $required), 'A sample course requires what another sample course grants.');

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData');
        $actors = $this->app->make(ActorContext::class);
        $member = $actors->actingAs($system, fn (): Person => $this->app->make(AccessCheckFixture::class)->inGoodStanding());
        $refused = $ask($member, $building);
        $lines = AccessWords::of($refused, $member->display_name);
        $this->assertSame([[AccessReason::CertificationMissing], 'Orientation needed', 'Orientation'], [$refused->reasons, $lines->line1, $lines->line2]);
        $orientation = (new Certification)->newQuery()->where('name', 'Orientation')->sole();
        // The member is given first what the orientation's joined list asks (CERT-15).
        $actors->actingAs($system, fn (): ?int => $this->app->make(SampleRequirements::class)->before($member, [$orientation], $this->app->make(SampleAdminFixture::class)->sampleAdmin()));
        $actors->actingAs($system, fn (): mixed => $this->app->make(CertificationHoldings::class)->grant($member, $orientation, GrantMethod::Hand, ActedBy::system(), 'Walked through the building.'));
        $this->assertTrue($ask($member, $building)->allowed, 'Granted, the member is let in.');
    }

    public function test_the_site_lists_the_waiver_and_the_id_check_the_building_asks_them_from_the_site_and_the_orientation_is_required_to_enter(): void
    {
        $areas = $this->app->make(SampleAreas::class);
        $site = $areas->site();
        $building = $areas->named(AccessBenchFixture::READER_AREA);
        $this->assertNotNull($site);
        $this->assertNotNull($building);
        $waiver = $this->app->make(SampleAgreements::class)->waiver();
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData');
        $admin = $this->app->make(ActorContext::class)->actingAs($system, fn (): array => $this->app->make(CallerFixture::class)->admin($this->app->make(SampleAdminFixture::class)->sampleAdmin()));

        $listed = static fn (array $items): array => array_map(static fn (array $item): array => [$item['type'], $item['document']['id'] ?? null, $item['from']['id'] ?? null], $items);
        $this->assertSame([['agreement', $waiver->public_id, null], ['identityCheck', null, null]], $listed((array) $this->callOperation('GET', '/api/v1/areas/'.$site->public_id, headers: $admin['headers'])->assertStatus(200)->json('requirements')));
        $this->assertSame([['agreement', $waiver->public_id, $site->public_id], ['identityCheck', null, $site->public_id]], $listed((array) $this->callOperation('GET', '/api/v1/areas/'.$building->public_id, headers: $admin['headers'])->assertStatus(200)->json('requirements')));
        $required = (array) $this->callOperation('GET', '/api/v1/certifications?limit=200&requiredToEnter=true', headers: $admin['headers'])->assertStatus(200)->json('items');
        $this->assertContains(CertificationSamples::CERTIFICATIONS['orientation'][0], array_column($required, 'name'));
    }
}
