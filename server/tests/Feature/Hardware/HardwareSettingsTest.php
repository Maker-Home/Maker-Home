<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hardware\SetHardwareSettingsRequest;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A piece of hardware's settings (docs/design.md HW-17): set whole by `PUT /hardware/{hardwareId}/settings`
 * against the list its type states, a name left out at the value it starts from, answered by the
 * hardware's read and by the read of who is calling with every name present, and announced to the piece
 * by `hardware.changed`. A type that states none is answered as not found.
 */
final class HardwareSettingsTest extends HardwareTestCase
{
    public function test_settings_are_kept_whole_answered_to_the_piece_and_announced_and_the_same_again_writes_nothing(): void
    {
        $manager = $this->manager();
        $legacy = $this->legacyReader($manager['headers']);
        $this->hooks->announced = [];

        $set = $this->setSettings($manager['headers'], $legacy['id'], ['lockPin' => 5, 'redLedPin' => 15, 'openSeconds' => 8, 'cardSystemUrl' => 'http://192.0.2.1/check', 'cardSystemDoorId' => 'Door7', 'cardSystemUntil' => '2031-01-02T03:04:05+02:00']);
        $settings = ['lockPin' => 5, 'lockOnLevel' => 'high', 'greenLedPin' => null, 'greenLedOnLevel' => 'low', 'redLedPin' => 15, 'redLedOnLevel' => 'low', 'exitButtonPin' => null, 'openSeconds' => 8, 'cardSystemUrl' => 'http://192.0.2.1/check', 'cardSystemDoorId' => 'Door7', 'cardSystemUntil' => '2031-01-02T01:04:05Z'];
        $set->assertStatus(200)->assertExactJson([...(array) $set->json(), 'settings' => $settings]);
        $this->assertSame($settings, $this->current($legacy['key'])->assertStatus(200)->json('hardware.settings'), 'The piece reads every name, null where empty.');
        $this->assertSame([['hardwareId' => $legacy['id']]], $this->announced(HookName::HardwareChanged));
        $this->assertSame([['settings']], array_column($this->hooks->announced, 2), 'It names the field that changed.');

        $entries = $this->hardwareEntries($legacy['id'], 'updated');
        $this->setSettings($manager['headers'], $legacy['id'], $settings)->assertStatus(200);
        $this->assertSame($entries, $this->hardwareEntries($legacy['id'], 'updated'), 'The same values write nothing.');

        $this->setSettings($manager['headers'], $legacy['id'], [])->assertStatus(200)->assertJsonPath('settings.lockPin', null)->assertJsonPath('settings.openSeconds', 5);
        $this->assertSame($entries + 1, $this->hardwareEntries($legacy['id'], 'updated'), 'Each change is audited.');
    }

    public function test_each_limit_is_refused_naming_its_setting_nothing_is_kept_and_an_address_of_63_bytes_is_taken(): void
    {
        $manager = $this->manager();
        $legacy = $this->legacyReader($manager['headers']);
        $card = ['cardSystemDoorId' => 'D1', 'cardSystemUntil' => '2031-01-01T00:00:00Z'];
        $refused = [
            ['lockPin', ['lockPin' => 10]],
            ['lockPin', ['lockPin' => 3]],
            ['lockOnLevel', ['lockOnLevel' => 'open']],
            ['lockOnLevel', ['lockOnLevel' => null]],
            ['openSeconds', ['openSeconds' => 61]],
            ['openSeconds', ['openSeconds' => 0]],
            ['cardSystemUrl', ['cardSystemUrl' => 'https://cards.example.org', ...$card]],
            ['cardSystemUrl', ['cardSystemUrl' => 'http://user:secret@cards.example.org', ...$card]],
            ['cardSystemUrl', ['cardSystemUrl' => 'http://cards.example.org/check?token=abc', ...$card]],
            ['cardSystemUrl', ['cardSystemUrl' => 'http://cards.example.org/'.str_repeat('a', 39), ...$card]],
            ['cardSystemDoorId', ['cardSystemDoorId' => 'door-one']],
            ['cardSystemDoorId', ['cardSystemDoorId' => str_repeat('D', 16)]],
            ['cardSystemUntil', ['cardSystemUntil' => 'tomorrow']],
            ['other', ['other' => 1]],
            ['greenLedPin', ['lockPin' => 5, 'greenLedPin' => 5]],
            ['exitButtonPin', ['exitButtonPin' => '6']],
        ];
        foreach ($refused as [$field, $values]) {
            $answer = $this->setSettings($manager['headers'], $legacy['id'], $values)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertSame(['settings.'.$field], array_keys((array) $answer->json('error.fields')), "{$field} is refused by its name, and nothing else is.");
        }
        $this->setSettings($manager['headers'], $legacy['id'], ['cardSystemUrl' => 'http://192.0.2.1/check'])->assertStatus(400)->assertJsonPath('error.fields', ['settings.cardSystemDoorId' => 'Set this too, since the card system\'s address is set.', 'settings.cardSystemUntil' => 'Set this too, since the card system\'s address is set.']);
        $this->assertSame(['lockPin' => null, 'openSeconds' => 5], self::withoutTags(array_intersect_key((array) $this->callOperation('GET', '/api/v1/hardware/'.$legacy['id'], headers: $manager['headers'])->json('settings'), ['lockPin' => true, 'openSeconds' => true])));
        $this->setSettings($manager['headers'], $legacy['id'], ['cardSystemUrl' => 'http://cards.example.org/'.str_repeat('a', 38), ...$card])->assertStatus(200)->assertJsonPath('settings.cardSystemDoorId', 'D1');
    }

    public function test_a_type_that_states_no_settings_is_answered_as_not_found_and_the_permission_is_asked(): void
    {
        $manager = $this->manager();
        $reader = $this->addReader($manager['headers']);
        $this->assertStringContainsString('"settings":{}', (string) $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $manager['headers'])->assertStatus(200)->getContent(), 'A type with none answers an empty object.');
        $this->setSettings($manager['headers'], $reader['id'], [])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $legacy = $this->legacyReader($manager['headers']);
        $viewer = $this->admin([Permission::AccessHardwareView]);
        $this->setSettings($viewer['headers'], $legacy['id'], ['lockPin' => 5])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * Set a piece's settings through the operation, as a client that read the piece first.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $hardwareId  The piece's id.
     * @param  array<string, mixed>  $values  The settings sent.
     * @return TestResponse<Response>
     */
    private function setSettings(array $as, string $hardwareId, array $values): TestResponse
    {
        $response = $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$hardwareId.'/settings', ['settings' => $values === [] ? new \stdClass : $values], $as);
        $this->app->forgetInstance(SetHardwareSettingsRequest::class);

        return $response;
    }
}
