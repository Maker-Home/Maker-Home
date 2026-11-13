<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\FreshProofs;

/**
 * The settings screens (docs/design.md OPS-9, OPS-16, SEC-59) through the whole frontend, the API
 * answering as the designed contract describes listSettings, readSetting, setSetting, patchSetting,
 * readOrganization and requestFreshProof.
 */
final class SettingsScreensTest extends SystemScreenTestCase
{
    public function test_the_list_shows_each_setting_and_the_organization_and_hides_a_secrets_value(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('organization.name', 'A sample place'),
            self::setting('signIn.tokenSeconds', 600),
            self::setting('providers.mail.key', null, secret: true, isSet: true),
            self::setting('organization.colors', ['primary' => 'blue'], structured: true),
        ], 'nextCursor' => 'theNextCursor']);

        $response = $this->get('/admin/settings')->assertOk();

        $response->assertSee('Sample organization')->assertSee('America/New_York')->assertSee('USD');
        $response->assertSee('A sample place')->assertSee('600')->assertSee('Secret, set')->assertSee('{"primary":"blue"}');
        $response->assertSee('href="http://localhost/admin/settings/organization.name"', false);
        $response->assertSee('href="http://localhost/admin/settings?cursor=theNextCursor"', false);
        $this->assertMatchesRegularExpression('#<time datetime="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z">[^<]+ E[SD]T</time>#', (string) $response->getContent());
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($response);
    }

    public function test_the_next_page_passes_the_apis_cursor_and_offers_the_first_page(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [], 'nextCursor' => null]);

        $this->get('/admin/settings?cursor=theNextCursor')->assertOk()->assertSee('href="http://localhost/admin/settings"', false);

        $this->assertSame('theNextCursor', self::queryOf($this->sent('GET', '/api/v1/settings')[0])['cursor']);
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_no_menu_entry(): void
    {
        $this->signInHolding();
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/settings', 403, 'permissionMissing', 'You may not see the settings.');

        $response = $this->get('/admin/settings')->assertForbidden();

        $response->assertSee('You may not see the settings.')->assertSee('data-code="permissionMissing"', false);
        $response->assertDontSee('<span class="nav-link-title">Settings</span>', false);
    }

    public function test_the_menu_offers_the_settings_to_a_person_who_may_view_them(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->homeWithNoQueues();
        $response = $this->get('/admin')->assertOk();

        $response->assertSee('<span class="nav-link-title">Settings</span>', false);
        $response->assertSee('href="http://localhost/admin/settings"', false);
        $this->assertCount(1, $this->sent('GET', '/api/v1/people/'.self::PERSON_ID.'/permissions'));
    }

    public function test_one_setting_shows_a_form_shaped_by_its_value(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600));

        $response = $this->get('/admin/settings/signIn.tokenSeconds')->assertOk();

        $response->assertSee('type="number"', false)->assertSee('value="600"', false)->assertSee('name="kind" value="integer"', false);
        $response->assertSee('name="_token"', false);
        self::assertNothingInline($response);
    }

    public function test_a_structured_setting_is_changed_part_by_part(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'blue'], structured: true));

        $response = $this->get('/admin/settings/organization.colors')->assertOk();

        $response->assertSee('action="http://localhost/admin/settings/organization.colors/patch"', false)->assertSee('name="patch"', false);
        $response->assertDontSee('name="value"', false);
    }

    public function test_saving_a_value_goes_through_the_fresh_proof_and_is_sent_again_once_it_is_given(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingManage);
        $this->freshProofNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->answer('PUT', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 900));

        $this->post('/admin/settings/signIn.tokenSeconds', ['kind' => 'integer', 'value' => '900'])
            ->assertRedirectContains('/freshProof/prove?state=');

        $asked = self::bodyOf($this->sent('POST', '/api/v1/freshProofRequests')[0]);
        $this->assertSame('setSetting', $asked['operationId']);
        $this->assertSame(['settingKey' => 'signIn.tokenSeconds'], $asked['pathParameters']);
        $this->assertSame('http://localhost/freshProof/return', $asked['returnAddress']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', $asked['state']);

        $this->sendAgainAfterTheProof('/admin/settings/signIn.tokenSeconds')->assertRedirect('http://localhost/admin/settings/signIn.tokenSeconds');

        $sets = $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->assertCount(2, $sets);
        $this->assertSame(['value' => 900], self::bodyOf($sets[1]));
        $this->assertSame('The setting signIn.tokenSeconds is saved.', session('admin.done'));
        $this->assertEmpty(session(FreshProofs::SESSION_KEY), 'The proof is taken once.');
        $this->assertEmpty(session(FreshProofs::OFFERED_KEY), 'The form is sent again once.');
    }

    public function test_a_value_marked_secret_is_sent_as_one_and_never_put_back_into_the_form(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingManage);
        $this->refuse('PUT', '/api/v1/settings/providers.mail.key', 422, 'malformed', 'Check the value.', ['value' => 'This is too short.']);

        $this->post('/admin/settings/providers.mail.key', ['kind' => 'text', 'value' => 'theSecretValue', 'secret' => '1'])
            ->assertRedirect('http://localhost/admin/settings/providers.mail.key');

        $this->assertSame(['value' => 'theSecretValue', 'secret' => true], self::bodyOf($this->sent('PUT', '/api/v1/settings/providers.mail.key')[0]));
        $this->assertNull(old('value'));
    }

    public function test_a_field_the_api_finds_at_fault_is_marked_on_the_form_with_what_was_typed(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingManage);
        $this->organizationIn();
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 422, 'malformed', 'Check the value.', ['value' => 'This must be at least 60.']);
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600));

        $this->post('/admin/settings/signIn.tokenSeconds', ['kind' => 'integer', 'value' => '5'])->assertRedirect('http://localhost/admin/settings/signIn.tokenSeconds');
        $this->assertSame(['value' => 5], self::bodyOf($this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds')[0]));

        $response = $this->get('/admin/settings/signIn.tokenSeconds')->assertOk();
        $response->assertSee('Check the value.')->assertSee('This must be at least 60.')->assertSee('is-invalid', false)->assertSee('value="5"', false);
        self::assertNothingInline($response);
    }

    public function test_a_change_in_place_sends_the_parts_typed(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingManage);
        $this->answer('PATCH', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'green'], structured: true));

        $this->post('/admin/settings/organization.colors/patch', ['patch' => '{"primary": "green", "accent": null}'])
            ->assertRedirect('http://localhost/admin/settings/organization.colors');

        $this->assertSame(['patch' => ['primary' => 'green', 'accent' => null]], self::bodyOf($this->sent('PATCH', '/api/v1/settings/organization.colors')[0]));
        $this->assertSame('The setting organization.colors is changed.', session('admin.done'));
    }

    public function test_a_change_in_place_that_is_not_a_json_object_is_not_sent(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingManage);

        $this->post('/admin/settings/organization.colors/patch', ['patch' => '["primary"]'])->assertRedirect('http://localhost/admin/settings/organization.colors');

        $this->assertSame([], $this->sent('PATCH', '/api/v1/settings/organization.colors'));
        $this->assertSame('["primary"]', old('patch'));
    }

    public function test_the_apis_refusal_of_a_change_in_place_is_shown_in_its_own_words(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingManage);
        $this->refuse('PATCH', '/api/v1/settings/organization.name', 422, 'notStructured', 'This setting is not changed part by part.');

        $this->post('/admin/settings/organization.name/patch', ['patch' => '{"a": 1}']);

        $this->assertSame(['code' => 'notStructured', 'message' => 'This setting is not changed part by part.', 'fields' => []], session('admin.refusal'));
    }

    public function test_a_return_from_the_proof_page_with_another_state_does_nothing(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingManage);
        $this->freshProofNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->post('/admin/settings/signIn.tokenSeconds', ['kind' => 'integer', 'value' => '900']);

        $this->get('/freshProof/return?state=notTheState')->assertNotFound()->assertSee('data-testid="nothingToFinish"', false);

        $this->assertCount(1, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds'));
    }

    public function test_a_refused_request_for_a_proof_is_shown_and_nothing_waits(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingManage);
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 403, 'freshProofNeeded');
        $this->refuse('POST', '/api/v1/freshProofRequests', 422, 'returnAddressRefused', 'That address to come back to is not one this app registered.');

        $this->post('/admin/settings/signIn.tokenSeconds', ['kind' => 'integer', 'value' => '900'])->assertRedirect('http://localhost/admin/settings/signIn.tokenSeconds');

        $this->assertSame('returnAddressRefused', session('admin.refusal')['code'] ?? null);
        $this->assertEmpty(session(FreshProofs::SESSION_KEY));
    }

    /**
     * A setting as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  string|int|bool|array<string, string>|null  $value  Its value.
     * @param  bool  $secret  Whether it is a secret.
     * @param  bool  $isSet  Whether it is set.
     * @param  bool  $structured  Whether it is changed in place.
     * @return array<string, mixed>
     */
    private static function setting(string $key, string|int|bool|array|null $value, bool $secret = false, bool $isSet = true, bool $structured = false): array
    {
        return ['key' => $key, 'secret' => $secret, 'isSet' => $isSet, 'structured' => $structured, 'value' => $value, 'updatedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)];
    }
}
