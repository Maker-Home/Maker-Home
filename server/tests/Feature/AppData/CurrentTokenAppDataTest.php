<?php

declare(strict_types=1);

namespace Tests\Feature\AppData;

/**
 * The read of who is calling takes `include=appData` (docs/design.md API-25, API-27, R577): a person signed in
 * through an app is given what that app keeps about them, as readAppData answers it, and never another app's;
 * a call without `include` carries none of the three fields; a personal token, issued through no app, is given
 * it in nothing, with no fault; and an answer with it is not stored.
 */
final class CurrentTokenAppDataTest extends AppDataTestCase
{
    public function test_a_person_through_an_app_is_given_that_apps_object_as_read_app_data_answers_it(): void
    {
        [$person, $headers, $client] = $this->throughApp();
        [, , $other] = $this->throughApp();
        $this->change($person, $client, ['theme' => 'dark'], $headers)->assertStatus(200);
        $this->appData->change($person, $other, (object) ['elsewhere' => true]);

        $plain = $this->callOperation('GET', '/api/v1/tokens/current', headers: $headers)->assertStatus(200);
        $response = $this->callOperation('GET', '/api/v1/tokens/current?include=appData', headers: $headers)->assertStatus(200);

        $this->assertSame(['appData'], $response->json('includable'));
        $this->assertSame([], $response->json('includeWaiting'));
        $this->assertSame($this->read($person, $client, $headers)->assertStatus(200)->json(), $response->json('included.appData'));
        $this->assertSame(['theme' => 'dark'], self::withoutTags($response->json('included.appData.data')), 'Only the calling app\'s object.');
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
        }
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_personal_token_is_given_it_in_nothing_and_reads_app_data_instead(): void
    {
        [$person, , $client] = $this->throughApp();
        $token = $this->callers->withPersonalToken($person)['headers'];

        $response = $this->callOperation('GET', '/api/v1/tokens/current?include=appData', headers: $token)->assertStatus(200);

        $this->assertSame([[], [], []], [(array) $response->json('included'), $response->json('includable'), $response->json('includeWaiting')], 'A token issued through no app is given it in nothing, quietly.');
        $this->read($person, $client, $token)->assertStatus(200);
    }

    public function test_a_name_the_read_does_not_declare_is_malformed(): void
    {
        [, $headers] = $this->throughApp();

        $this->callOperation('GET', '/api/v1/tokens/current?include=messages', headers: $headers)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }
}
