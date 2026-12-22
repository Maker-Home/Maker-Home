<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Referrals\ListReferrals;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The referral program on the Referrals page (docs/design.md REF-1, REF-2, OPS-9), with the client faked: the
 * card Referral program with whether referrals are on and the reward, its Edit, drawn disabled for a person who
 * may not set settings; the form with its four fields as the settings stand; and its Save, which sends only the
 * settings changed, each with its tag, and redraws the card.
 */
final class ReferralProgramScreensTest extends AdminTestCase
{
    /** The four settings as the API holds them, by key. */
    private const array SETTINGS = ['referralsOn' => true, 'referralReward' => 'credit', 'referralFreeMonths' => 2, 'referralCreditAmount' => 2500];

    /**
     * A setting as the API reads it.
     *
     * @param  string  $key  Its key.
     * @param  string|int|bool  $value  Its value.
     * @return array<string, mixed>
     */
    private static function setting(string $key, string|int|bool $value): array
    {
        $type = match (true) {
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            default => 'text',
        };

        return ['key' => $key, 'etag' => '"r'.substr(md5($key), 0, 32).'"', 'secret' => false, 'isSet' => true, 'type' => $type, 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $value, 'updatedAt' => A::MOMENT, 'default' => $value];
    }

    /**
     * Answer each read of the four settings.
     */
    private function answerSettings(): void
    {
        foreach (self::SETTINGS as $key => $value) {
            $this->api->respond('GET', '/api/v1/settings/'.$key, 200, self::setting($key, $value));
        }
    }

    public function test_the_card_says_whether_referrals_are_on_and_the_reward_with_edit_opening_its_form_in_place(): void
    {
        $this->holding(PermissionKey::MembersReferralView, PermissionKey::SystemSettingView, PermissionKey::SystemSettingEdit);
        $this->answerSettings();
        $this->api->respond('GET', '/api/v1/referrals', 200, A::list([]));

        $card = InPlace::part((string) $this->get('/admin/referrals')->assertOk()->getContent(), ListReferrals::PROGRAM);

        $this->assertMatchesRegularExpression('#Referrals</dt>\s*<dd class="mh-fact__value">\s*<span class="mh-fact__line">On</span>#', $card);
        $this->assertStringContainsString('<span class="mh-fact__line">$25.00 credit</span>', $card);
        $this->assertStringContainsString('href="http://localhost/admin/referrals/program" data-mh-modal="" data-mh-target="referralProgram"', $card);
    }

    public function test_edit_is_disabled_for_a_person_who_may_not_set_settings(): void
    {
        $this->holding(PermissionKey::MembersReferralView, PermissionKey::SystemSettingView);
        $this->answerSettings();
        $this->api->respond('GET', '/api/v1/referrals', 200, A::list([]));

        self::assertControlDisabled($this->get('/admin/referrals')->assertOk(), 'editReferralProgram');
    }

    public function test_the_card_says_the_kits_sentence_and_reads_nothing_for_a_person_who_may_not_read_the_settings(): void
    {
        $this->holding(PermissionKey::MembersReferralView);
        $this->api->respond('GET', '/api/v1/referrals', 200, A::list([]));

        $card = InPlace::part((string) $this->get('/admin/referrals')->assertOk()->getContent(), ListReferrals::PROGRAM);

        $this->assertStringContainsString(NoPermission::WORDS, $card);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/referralsOn'));
    }

    public function test_the_form_draws_the_four_fields_as_the_settings_stand(): void
    {
        $this->holding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingEdit);
        $this->answerSettings();

        $html = (string) $this->get('/admin/referrals/program')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="on" value="on" checked#', $html);
        $this->assertMatchesRegularExpression('#name="reward" value="credit" checked#', $html);
        $this->assertMatchesRegularExpression('#name="freeMonths"[^>]*value="2"#', $html);
        $this->assertMatchesRegularExpression('#name="creditAmount"[^>]*value="25.00"#', $html);
        $this->assertStringContainsString('Credit, in USD', $html);
        $this->assertStringContainsString('name="etag[referralCreditAmount]" value="&quot;r'.substr(md5('referralCreditAmount'), 0, 32).'&quot;"', $html);
    }

    public function test_save_sends_only_the_settings_changed_each_with_its_tag_and_redraws_the_card(): void
    {
        $this->holding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingEdit);
        $this->api->respond('PUT', '/api/v1/settings/referralReward', 200, self::setting('referralReward', 'freeMonths'));
        $this->api->respond('PUT', '/api/v1/settings/referralFreeMonths', 200, self::setting('referralFreeMonths', 3));
        $tags = array_combine(array_keys(self::SETTINGS), array_map(static fn (string $key): string => '"r'.substr(md5($key), 0, 32).'"', array_keys(self::SETTINGS)));

        $this->post('/admin/referrals/program', [
            'on' => 'on', 'reward' => 'freeMonths', 'freeMonths' => '3', 'creditAmount' => '25.00',
            'drawnOn' => 'on', 'drawnReward' => 'credit', 'drawnFreeMonths' => '2', 'drawnCreditAmount' => '25.00',
            'etag' => $tags,
        ], InPlace::pressed(ListReferrals::PROGRAM, 'http://localhost/admin/referrals'))->assertNoContent();

        $puts = array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] === 'PUT'));
        $this->assertSame(['/api/v1/settings/referralReward', '/api/v1/settings/referralFreeMonths'], array_column($puts, 'path'));
        $this->assertSame([['value' => 'freeMonths'], ['value' => 3]], array_column($puts, 'body'));
        $this->assertSame($tags['referralFreeMonths'], $puts[1]['headers']['If-Match'] ?? null);
    }
}
