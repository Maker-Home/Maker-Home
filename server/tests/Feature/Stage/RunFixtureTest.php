<?php

declare(strict_types=1);

namespace Tests\Feature\Stage;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\PersonRepository;
use App\Enums\EnvironmentName;
use App\Services\Settings\SettingsStore;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Hooks\OutboundHttpSettings;
use Illuminate\Database\ConnectionInterface;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\TestCase;

/**
 * The stage's fixture address builds a person through the people part and sets a setting, answers a fixture that does
 * not exist with the refusal envelope, and answers not found outside the testing environment (OPS-6).
 */
final class RunFixtureTest extends TestCase
{
    public function test_the_fixture_address_builds_a_person_through_the_people_part_and_answers_its_public_id(): void
    {
        $response = $this->postJson('/stage/fixtures/person/person', ['arguments' => ['age' => 40]]);

        $response->assertOk();
        $this->assertSame('Person', $response->json('made.type'));
        $publicId = $response->json('made.publicId');
        $this->assertIsString($publicId);
        $this->assertNotNull($this->app->make(PersonRepository::class)->find($publicId));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_fixture_that_does_not_exist_is_answered_with_the_refusal_envelope(): void
    {
        $this->postJson('/stage/fixtures/nothing/person', ['arguments' => []])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'notFound');
    }

    public function test_outside_the_testing_environment_a_stray_registration_answers_not_found_and_makes_nothing(): void
    {
        $people = fn (): int => $this->app->make(ConnectionInterface::class)->table('people')->count();
        $before = $people();
        foreach ([EnvironmentName::Local, EnvironmentName::Production] as $environment) {
            $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment($environment));

            $this->postJson('/stage/fixtures/person/person', ['arguments' => ['age' => 40]])
                ->assertNotFound()
                ->assertJsonPath('error.code', 'notFound');
        }
        $this->assertSame($before, $people());
    }

    public function test_the_setting_fixture_sets_a_structured_setting_to_a_list(): void
    {
        $this->postJson('/stage/fixtures/setting/set', ['arguments' => ['name' => OutboundHttpSettings::PRIVATE_HOSTS, 'value' => ['listener.localhost']]])
            ->assertOk()
            ->assertJsonPath('made.value', ['listener.localhost']);

        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(OutboundHttpSettings::PRIVATE_HOSTS);
        $this->assertNotNull($declaration);
        $this->assertSame(['listener.localhost'], $store->view($declaration)->value);
        $this->postJson('/stage/fixtures/setting/set', ['arguments' => ['name' => OutboundHttpSettings::PRIVATE_HOSTS, 'value' => []]])->assertOk();
    }

    public function test_arguments_that_do_not_fit_and_a_body_of_another_shape_are_malformed(): void
    {
        $this->postJson('/stage/fixtures/person/person', ['arguments' => ['age' => 'forty']])
            ->assertJsonPath('error.code', 'invalidArgument');
        $this->postJson('/stage/fixtures/person/person', ['age' => 40])
            ->assertJsonPath('error.code', 'invalidArgument');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The people part announces each person it makes, so an announcer that records them is bound.
        $this->swap(HookAnnouncer::class, new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class)));
    }
}
