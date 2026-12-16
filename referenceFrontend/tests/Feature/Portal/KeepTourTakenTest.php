<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Support\FrontendWiring;
use App\Support\Tours\DeclaredTours;

/**
 * The presses a page's script sends to keep, with the signed-in person, that they took a guided tour or
 * did the practice class (docs/design.md POR-21, API-27), with the client faked: each sends one merge of
 * the frontend's app data for the person, naming its one key; a name no tour of the frontend has is
 * refused and sends nothing; and the answer carries nothing and is never stored.
 */
final class KeepTourTakenTest extends PortalTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->readAppData();
        $this->signInHolding([]);
    }

    public function test_a_tour_taken_is_sent_as_a_merge_naming_that_tour_alone(): void
    {
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse());

        $response = $this->postJson('/tours/taken', ['name' => 'listBar', 'version' => 1]);

        $response->assertNoContent();
        $this->assertSame('', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $calls = $this->api->callsTo('PATCH', $this->appData());
        $this->assertCount(1, $calls);
        $this->assertSame('{"data":{"tours":{"listBar":1}}}', json_encode($calls[0]['body'], JSON_THROW_ON_ERROR));
    }

    public function test_a_name_no_tour_has_or_a_version_it_never_had_is_refused_and_sends_nothing(): void
    {
        foreach ([
            ['name' => 'noSuchTour', 'version' => 1],
            ['name' => 'listBar', 'version' => DeclaredTours::VERSIONS['listBar'] + 1],
            ['name' => 'listBar', 'version' => 0],
            ['name' => 'listBar', 'version' => '1'],
            ['name' => 'listBar', 'version' => 1, 'practiceDone' => true],
        ] as $body) {
            $this->postJson('/tours/taken', $body)->assertStatus(422);
        }

        $this->assertSame([], $this->api->callsTo('PATCH', $this->appData()));
    }

    public function test_a_send_the_member_system_refuses_says_it_was_not_kept(): void
    {
        $this->api->respond('PATCH', $this->appData(), 503, ['error' => ['code' => 'unavailable', 'message' => 'The member system is not answering. Try again in a minute.', 'devMessage' => 'Away.', 'fields' => (object) []]]);

        $this->postJson('/tours/taken', ['name' => 'teachingCard', 'version' => 1])->assertStatus(502);
    }

    public function test_the_practice_class_done_is_sent_as_a_merge_naming_that_key_alone(): void
    {
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse());

        $this->post('/tours/practice-done')->assertNoContent();

        $calls = $this->api->callsTo('PATCH', $this->appData());
        $this->assertCount(1, $calls);
        $this->assertSame('{"data":{"practiceDone":true}}', json_encode($calls[0]['body'], JSON_THROW_ON_ERROR));
    }

    /**
     * The path of the frontend's app data for the signed-in person.
     */
    private function appData(): string
    {
        return '/api/v1/people/'.$this->personId.'/appData/'.$this->app->make(FrontendWiring::class)->clientId();
    }

    /**
     * The frontend's app data for the signed-in person, as changeAppData answers it.
     *
     * @return array<string, mixed>
     */
    private function appDataResponse(): array
    {
        $clientId = $this->app->make(FrontendWiring::class)->clientId();

        return ['etag' => '"r5d1c0a4e3b2f19087a6c5d4e3f2a1b0c"', 'personId' => $this->personId, 'client' => ['etag' => '"r0b1a2c3d4e5f60718293a4b5c6d7e8f9"', 'id' => $clientId, 'name' => 'Reference frontend'], 'data' => (object) ['tours' => (object) ['listBar' => 1]]];
    }
}
