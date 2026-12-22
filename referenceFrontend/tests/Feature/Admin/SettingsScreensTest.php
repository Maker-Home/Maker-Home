<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Settings\SetOrganizationLogo;
use App\Http\Middleware\RespondToModal;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * The list of settings and the organization's card (docs/design.md OPS-9, OPS-16) through the whole
 * frontend, the API answering as the contract describes listSettings, readOrganization, setOrganizationLogo
 * and removeOrganizationLogo. A setting's own page is {@see SettingPageTest}'s.
 */
final class SettingsScreensTest extends SystemScreenTestCase
{
    public function test_the_list_shows_each_setting_and_the_organization_and_hides_a_secrets_value(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('organization.name', 'A sample place'),
            self::setting('signIn.tokenSeconds', 600, type: 'integer'),
            self::setting('plugins.mail.key', null, secret: true, isSet: true),
            self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/settings')->assertOk();

        $response->assertSee('Sample organization')->assertSee('America/New_York')->assertSee('USD');
        $response->assertSee('A sample place')->assertSee('10 minutes (600 seconds)')->assertSee('Secret, set')->assertSee('<code>{"primary":"blue"}</code>', false);
        $response->assertSee('<a href="http://localhost/admin/settings/organization.name?from=%2Fadmin%2Fsettings">Organization name', false)->assertDontSee('<code>organization.name</code>', false);
        $response->assertSee('Plugins mail key')->assertDontSee('>plugins.mail.key</a>', false);
        $this->assertMatchesRegularExpression('#<time datetime="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z">[^<]+ E[SD]T</time>#', (string) $response->getContent());
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($response);
    }

    public function test_the_organization_card_shows_the_logo_with_upload_and_remove_behind_its_question_and_the_header_draws_it(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->respond('GET', '/api/v1/organization', 200, A::organization('America/New_York', A::organizationLogo()));
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/settings')->assertOk()->getContent();

        $card = InPlace::part($html, 'organizationCard');
        $logo = 'src="http://localhost/organization/logos/'.A::id('logo').'" width="320" height="80" alt="Sample organization"';
        $this->assertStringContainsString('<dt class="col-sm-3">Logo</dt>', $card);
        $this->assertStringContainsString('<img class="mh-organization-logo" '.$logo.'>', $card);
        $this->assertStringContainsString('action="http://localhost/admin/organization/logo" enctype="multipart/form-data"', $card);
        $this->assertStringContainsString('data-mh-target="organizationCard siteBrand"', $card);
        $this->assertMatchesRegularExpression('#<input type="file" class="form-control w-auto mw-100" id="organization-logo" name="logo"\s+accept="image/png,image/jpeg,image/webp"#', $card);
        $this->assertStringNotContainsString('data-mh-picture', $card, 'The logo is sent as chosen, never redrawn.');
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" data-testid="uploadLogo">Upload</button>', $card);
        $this->assertStringContainsString('PNG, JPEG or WebP, up to 1 MB. Shown in every page\'s header and on the sign-in pages.</div>', $card);
        $this->assertStringContainsString('Remove the logo?', $card);
        $this->assertStringNotContainsString('disabled', $card);
        $this->assertStringContainsString('<img class="mh-header__logo" src="http://localhost/organization/logos/'.A::id('logo').'" alt="" width="320" height="80" data-testid="organizationLogo"><span class="mh-header__name">Sample organization</span>', InPlace::part($html, 'siteBrand'));
    }

    public function test_without_a_logo_the_card_says_the_header_shows_the_name_and_offers_no_remove(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $card = InPlace::part((string) $this->get('/admin/settings')->assertOk()->getContent(), 'organizationCard');

        $this->assertStringContainsString('None. The header shows the name.', $card);
        $this->assertStringContainsString('data-testid="uploadLogo">Upload</button>', $card);
        $this->assertStringNotContainsString('removeLogo', $card);
    }

    public function test_a_person_who_may_not_change_the_settings_is_drawn_upload_and_remove_disabled(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->respond('GET', '/api/v1/organization', 200, A::organization('America/New_York', A::organizationLogo()));
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $card = InPlace::part((string) $this->get('/admin/settings')->assertOk()->getContent(), 'organizationCard');

        InPlace::assertDisabledIn($card, 'uploadLogo');
        InPlace::assertDisabledIn($card, 'removeLogo');
        $this->assertStringContainsString('<fieldset disabled="">', $card, 'The file field is drawn inside a disabled fieldset.');
        $this->assertControlsDisabledNotLeftOut('/admin/settings', [PermissionKey::SystemSettingView], function (): void {
            $this->respond('GET', '/api/v1/organization', 200, A::organization('America/New_York', A::organizationLogo()));
            $this->respond('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        });
    }

    public function test_an_upload_sends_the_file_as_chosen_and_redraws_the_card_and_the_brand_in_place(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->respond('PUT', '/api/v1/organization/logo', 200, A::organization('America/New_York', A::organizationLogo()));
        $page = 'http://localhost/admin/settings';
        $bytes = self::tinyPng();

        $this->call('POST', '/admin/organization/logo', [], [], [SetOrganizationLogo::FILE_FIELD => UploadedFile::fake()->createWithContent('logo.png', $bytes)], InPlace::pressed('organizationCard siteBrand', $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);

        $sent = $this->sent('PUT', '/api/v1/organization/logo');
        $this->assertCount(1, $sent);
        $this->assertSame($bytes, $sent[0]->body(), 'The bytes go to the API as they were chosen.');
        $this->assertNull(session('admin.done'));
    }

    public function test_a_file_the_server_refuses_is_said_in_the_card_in_its_words_and_nothing_else_is_lost(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->refuse('PUT', '/api/v1/organization/logo', 422, 'fileRefused', 'That file is not a PNG, JPEG or WebP picture.');
        $page = 'http://localhost/admin/settings';

        $this->call('POST', '/admin/organization/logo', [], [], [SetOrganizationLogo::FILE_FIELD => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')], InPlace::pressed('organizationCard siteBrand', $page))
            ->assertRedirect($page);
        $html = (string) $this->get($page, InPlace::read('organizationCard siteBrand'))->assertOk()->getContent();

        $card = InPlace::part($html, 'organizationCard');
        $this->assertStringContainsString('That file is not a PNG, JPEG or WebP picture.', $card);
        $this->assertMatchesRegularExpression('#class="form-control w-auto mw-100 is-invalid" id="organization-logo"#', $card);
        $this->assertStringContainsString('<dt class="col-sm-3">Name</dt>', $card);
        $this->assertStringNotContainsString('For the developer only', $html);
    }

    public function test_remove_sends_the_removal_once_and_says_so(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->respond('DELETE', '/api/v1/organization/logo', 204);
        $page = 'http://localhost/admin/settings';

        $this->call('DELETE', '/admin/organization/logo', [], [], [], InPlace::pressed('organizationCard siteBrand', $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);

        $this->assertCount(1, $this->sent('DELETE', '/api/v1/organization/logo'));
        $this->assertNull(session('admin.done'));
    }

    public function test_a_value_reads_in_words_with_the_unit_its_key_names(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('incomingWebhookMaxBytes', 1048576, type: 'integer'),
            self::setting('outboundHttpMaxBytes', 1000, type: 'integer'),
            self::setting('keyAddressKeepDays', 1, type: 'integer'),
            self::setting('frontendKeyPasswordChecksPerMinute', 120, type: 'integer'),
            self::setting('keyVolumeFactor', 12000, type: 'integer'),
            self::setting('checkoutPaused', false, type: 'boolean'),
            self::setting('frontAddressHeader', ''),
            self::setting('alertDestination', null, isSet: false),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/settings')->assertOk();

        $response->assertSee('<span>1 MB (1,048,576 bytes)</span>', false)->assertSee('<span>1,000 bytes</span>', false)->assertSee('<span>1 day</span>', false);
        $response->assertSee('<span>120 a minute</span>', false)->assertSee('<span>12,000</span>', false)->assertSee('<span>Off</span>', false);
        $response->assertSee('<span class="text-secondary">Empty</span>', false)->assertSee('<span class="text-secondary">Not set</span>', false);
        $response->assertSee('Frontend key password checks per minute');
    }

    public function test_counting_expiring_certifications_as_class_demand_is_listed_in_its_own_words_with_its_line(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('demandCountsExpiring', false, type: 'boolean'),
            self::setting('demandThreshold', 3, type: 'integer'),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $this->get('/admin/settings')->assertOk()
            ->assertSeeTextInOrder(['Count expiring certifications as class demand', 'Turn this on when more certifications expire.', 'Demand threshold']);
    }

    public function test_the_reasons_to_join_are_listed_in_their_own_words_with_their_line(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('organizationPostalAddress', ''),
            self::setting('organizationReasonsToJoin', ''),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $this->get('/admin/settings')->assertOk()
            ->assertSeeTextInOrder(['Organization postal address', 'Reasons to join', 'Shown on the Become a member page under What membership includes, and to a person who is not signed in and opens something for members.']);
    }

    public function test_every_page_is_read_and_the_settings_stand_in_the_menus_groups_under_a_search_by_name_and_key(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('backupKeepCount', 7, type: 'integer'),
            self::setting('doorUnlockMaxSeconds', 10, type: 'integer', overrides: ['group' => 'access']),
        ], 'previousCursor' => null, 'nextCursor' => 'theNextCursor']);
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('organizationHeadline', 'Make things', overrides: ['group' => 'opsSettings']),
            self::setting('ageBands', [0, 16, 18], type: 'structured', overrides: ['group' => 'opsSettings', 'itemType' => 'integer']),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/settings?search=AGE+bands')->assertOk()->getContent();

        $calls = $this->sent('GET', '/api/v1/settings');
        $this->assertCount(2, $calls);
        $this->assertSame(['limit' => '200'], self::queryOf($calls[0]));
        $this->assertSame(['cursor' => 'theNextCursor', 'limit' => '200'], self::queryOf($calls[1]));
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $groups = [];
        foreach ($document->querySelectorAll('#settingGroups [data-mh-filter-group]') as $group) {
            $keys = [];
            foreach ($group->querySelectorAll('tr[data-mh-filter-item]') as $row) {
                $keys[] = $row->getAttribute('data-key').($row->hasAttribute('hidden') ? ' hidden' : '');
            }
            $groups[(string) $group->querySelector('.card-title')?->textContent.($group->hasAttribute('hidden') ? ' hidden' : '')] = $keys;
        }
        $this->assertSame([
            'Access hidden' => ['doorUnlockMaxSeconds hidden'],
            'Ops Settings' => ['ageBands', 'organizationHeadline hidden'],
            'Sys Settings hidden' => ['backupKeepCount hidden'],
        ], $groups, 'The groups stand in the menu\'s order, each setting by its name, and the search sent hides what it drops.');
        $this->assertSame('Age bands ageBands', $document->querySelector('tr[data-key="ageBands"]')?->getAttribute('data-mh-filter-text'));
        $field = $document->querySelector('form[data-mh-filter-box="settingGroups"] input[type="search"][name="search"]');
        $this->assertSame('AGE bands', $field?->getAttribute('value'));
        $this->assertTrue($document->querySelector('[data-mh-filter-empty]')?->hasAttribute('hidden'), 'A search that keeps a setting says no "no match".');
    }

    public function test_a_plugins_id_shows_the_plugins_name_and_a_destination_its_name_beside_its_id(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemPluginView, PermissionKey::MessagesMessageTransportView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('alertTransport', A::id('chat'), overrides: ['pluginCapability' => 'messageTransportInterface']),
            self::setting('alertDestination', 'C0001', overrides: ['transportSetting' => 'alertTransport']),
            self::setting('challengePlugin', 'gonePlugin', overrides: ['pluginCapability' => 'challengeInterface']),
        ], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/plugins', 200, A::list([PluginAnswers::withSettings([
            'id' => A::id('chat'), 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'name' => 'Sample chat', 'capability' => 'messageTransportInterface', 'interfaceVersion' => '1', 'accessRuleVersion' => null, 'state' => 'inUse', 'fits' => true, 'unfitReason' => null, 'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => ['carriesChat', 'postsToDestinations'], 'settings' => [], 'leastAuthority' => null, 'incomingWebhookUrl' => null, 'listensTo' => [], 'recentFaultCount' => 0,
        ])]));
        $this->respond('GET', '/api/v1/messageTransports/'.A::id('chat').'/destinations', 200, A::list([
            ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c4"', 'destination' => 'C0001', 'name' => '#alerts', 'private' => false, 'pinMaxLength' => null],
        ]));

        $document = HTMLDocument::createFromString((string) $this->get('/admin/settings')->assertOk()->getContent(), LIBXML_NOERROR);

        $this->assertSame('Sample chat', trim((string) $document->querySelector('tr[data-key="alertTransport"] [data-testid="settingNamed"]')?->textContent));
        $this->assertSame('#alerts (C0001)', trim((string) $document->querySelector('tr[data-key="alertDestination"] [data-testid="settingNamed"]')?->textContent));
        $this->assertNull($document->querySelector('tr[data-key="challengePlugin"] [data-testid="settingNamed"]'), 'An id no plugin listed is shown as it is.');
        $this->assertStringContainsString('gonePlugin', (string) $document->querySelector('tr[data-key="challengePlugin"]')?->textContent);
        $this->assertCount(1, $this->sent('GET', '/api/v1/plugins'), 'The plugins are read once for the page.');
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_no_menu_entry(): void
    {
        $this->signInHolding();
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/settings', 403, 'permissionMissing', 'You may not see the settings.');

        $response = $this->get('/admin/settings')->assertForbidden();

        $response->assertSee('You may not see the settings.')->assertSee('data-code="permissionMissing"', false);
        $response->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Settings</span>', false);
    }

    public function test_the_menu_offers_the_settings_to_a_person_who_may_view_them(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->homeWithNoTaskLists();
        $response = $this->get('/admin')->assertOk();

        $response->assertSee('<span class="nav-link-title">Settings</span>', false);
        $response->assertSee('href="http://localhost/admin/settings"', false);
        $this->assertCount(1, $this->sent('GET', '/api/v1/tokens/current'));
        $this->assertSame([], $this->sent('GET', '/api/v1/people/'.self::PERSON_ID.'/permissions'));
    }

    /**
     * A picture of one clear pixel, a whole PNG made here, so no picture file is kept with the tests.
     */
    private static function tinyPng(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0)).$chunk('IDAT', (string) gzcompress("\0\0\0\0\0")).$chunk('IEND', '');
    }

    /**
     * A setting as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  string|int|bool|array<array-key, mixed>|\stdClass|null  $value  Its value, as JSON writes it.
     * @param  bool  $secret  Whether it is a secret.
     * @param  bool  $isSet  Whether it is set.
     * @param  string  $type  The type it is declared with.
     * @param  array<string, mixed>  $overrides  Fields to change, such as a default that is not the value.
     * @return array<string, mixed>
     */
    private static function setting(string $key, string|int|bool|array|\stdClass|null $value, bool $secret = false, bool $isSet = true, string $type = 'text', array $overrides = []): array
    {
        return ['etag' => '"r9eea4b9bb0ba3900c44bf53df6c5e28f"', ...['key' => $key, 'secret' => $secret, 'isSet' => $isSet, 'type' => $type, 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $value, 'updatedAt' => $isSet ? gmdate('Y-m-d\TH:i:s\Z', time() - 3600) : null, 'default' => $secret ? null : $value], ...$overrides];
    }
}
