<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\System\OrganizationDetail;
use App\Http\Controllers\Api\CalendarFeeds\ReadCalendarFeed;
use App\Services\Settings\SettingsStore;
use App\Support\Access\AccessSettings;
use App\Support\CalendarFeeds\CalendarFeedUrls;
use App\Support\Feedback\FeedbackSettings;
use App\Support\Notifications\AdminMessageSettings;
use App\Support\People\PeopleSettings;
use App\Support\Refusal;
use App\Support\SessionReviews\SessionReviewSettings;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * The operation readOrganization (docs/design.md OPS-9, SEC-31, SEC-62): public, and all of it settings,
 * whose defaults name nobody; the security contact as its file's Contact line gives it; the headline of
 * the public home and the line under it, empty while unset; the reasons to join, null while unset; the postal address by its lines, none while unset; which of the name, time zone and currency
 * nobody has set; whether the Feedback button is drawn, on from the start; the organization's own terms for registering and canceling, as their settings say; the public calendar feed's address, built from the server's own and never the request's host;
 * the same answer to every caller.
 */
final class ReadOrganizationTest extends SystemTestCase
{
    public function test_it_answers_what_the_settings_say(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->swap(SettingsReader::class, new StaticSettings([
            ...$values,
            SystemSettings::ORGANIZATION_NAME => 'A Sample Workshop',
            SystemSettings::ORGANIZATION_TIME_ZONE => 'America/Chicago',
            SystemSettings::ORGANIZATION_CURRENCY => 'CAD',
            SystemSettings::SECURITY_CONTACT => 'security@example.org',
            SystemSettings::ORGANIZATION_HEADLINE => 'A sample headline',
            SystemSettings::ORGANIZATION_INTRODUCTION => 'A sample line under it.',
            SystemSettings::ORGANIZATION_REASONS_TO_JOIN => "Tools for members.\nClasses every week.",
            SystemSettings::ORGANIZATION_ABOUT_TEACHING => "Members teach the classes.\nPick a program below.",
            SystemSettings::ORGANIZATION_ABOUT_MEMBERSHIP => "## Visit first\nCome to an open night.",
            SystemSettings::ORGANIZATION_POSTAL_ADDRESS => "2201 Sample Row, Suite 3\nSampletown, FL 33601",
            PeopleSettings::AGE_BANDS => [0, 13, 21],
            AccessSettings::DOOR_UNLOCK_MAX_SECONDS => 27000,
            AdminMessageSettings::SENDER_NAME => 'The front desk',
            AdminMessageSettings::SENT_AS => 'admin',
            SessionTermsSettings::CANCEL_HOURS_BEFORE => 48,
            SessionTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE => 12,
            SessionReviewSettings::ASKED => false,
        ]));

        $response = $this->callOperation('GET', '/api/v1/organization');

        $response->assertStatus(200);
        $answer = (array) $response->json();
        $this->assertIsArray($answer['notSet'] ?? null, 'The answer says which details nobody has set.');
        unset($answer['notSet']);
        $this->assertSame([
            'name' => 'A Sample Workshop', 'timeZone' => 'America/Chicago', 'currency' => 'CAD', 'securityContact' => 'mailto:security@example.org',
            'headline' => 'A sample headline', 'introduction' => 'A sample line under it.', 'reasonsToJoin' => "Tools for members.\nClasses every week.", 'aboutTeaching' => "Members teach the classes.\nPick a program below.", 'aboutMembership' => "## Visit first\nCome to an open night.", 'postalAddress' => ['2201 Sample Row, Suite 3', 'Sampletown, FL 33601'], 'ageBands' => [0, 13, 21], 'waitlistMode' => 'everyone',
            'calendarFeedUrl' => $answer['calendarFeedUrl'],
            'readsAccessCards' => $answer['readsAccessCards'],
            'challengeRequired' => false,
            'referralsOn' => false,
            'doorUnlockMaxSeconds' => 27000,
            'gravatarEnabled' => true,
            'feedbackButton' => true,
            'adminMessageSender' => 'The front desk',
            'adminMessageSentAs' => 'admin',
            'firstTermStartsWithinDays' => 60,
            'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => true, 'cancelHoursBefore' => 48, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => false, 'pricingLevelChangeHoursBefore' => 12],
            // The logo and the transports are no settings: what the run's other tests left of them is given
            // as it stands, and their own tests prove them.
            ...array_intersect_key($answer, array_flip(['logo', 'chatTransportName', 'emailTransportName', 'textTransportName'])),
        ], ApiTestCase::withoutTags($answer));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_with_no_headline_or_introduction_set_both_read_empty(): void
    {
        $this->swap(SettingsReader::class, new StaticSettings($this->defaults()));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)
            ->assertJsonPath('headline', '')->assertJsonPath('introduction', '');
    }

    public function test_with_no_reasons_to_join_set_they_read_null(): void
    {
        $this->swap(SettingsReader::class, new StaticSettings($this->defaults()));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('reasonsToJoin', null);
    }

    public function test_with_no_text_about_teaching_or_membership_set_both_read_null(): void
    {
        $this->swap(SettingsReader::class, new StaticSettings($this->defaults()));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('aboutTeaching', null)->assertJsonPath('aboutMembership', null);
    }

    public function test_with_no_postal_address_set_it_reads_no_lines(): void
    {
        $this->swap(SettingsReader::class, new StaticSettings($this->defaults()));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('postalAddress', []);
    }

    public function test_a_person_signed_in_is_answered_the_same_as_a_visitor(): void
    {
        $this->swap(SettingsReader::class, new StaticSettings([
            ...$this->defaults(),
            SystemSettings::ORGANIZATION_HEADLINE => 'A sample headline',
            SystemSettings::ORGANIZATION_INTRODUCTION => 'A sample line under it.',
        ]));
        [, $as] = $this->person();

        $visitor = $this->callOperation('GET', '/api/v1/organization');
        $signedIn = $this->callOperation('GET', '/api/v1/organization', headers: $as);

        $visitor->assertStatus(200);
        $signedIn->assertStatus(200);
        $this->assertSame($visitor->json(), $signedIn->json());
        $this->assertSame('A sample headline', $signedIn->json('headline'));
        $this->assertSame('no-store', $signedIn->headers->get('Cache-Control'));
    }

    public function test_it_answers_the_public_calendar_feeds_address_from_the_servers_own(): void
    {
        config(['app.url' => 'https://members.example.org/']);
        $this->app->forgetInstance(CalendarFeedUrls::class);
        $feed = $this->app->make('router')->getRoutes()->getByAction(ReadCalendarFeed::class.'@__invoke');
        $this->assertNotNull($feed);

        $this->callOperation('GET', '/api/v1/organization', headers: ['Host' => 'mh-web'])->assertStatus(200)
            ->assertJsonPath('calendarFeedUrl', 'https://members.example.org/'.$feed->uri());
    }

    public function test_with_no_security_contact_set_it_says_none(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->swap(SettingsReader::class, new StaticSettings([...$values, SystemSettings::SECURITY_CONTACT => '']));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('securityContact', null);
    }

    public function test_a_detail_with_no_value_stored_is_not_set_and_one_set_to_its_starting_value_is(): void
    {
        $this->swap(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $store = $this->app->make(SettingsStore::class);
        $declarations = [];
        foreach (OrganizationDetail::cases() as $detail) {
            $declaration = $store->declared($detail->setting());
            $this->assertNotNull($declaration);
            $declarations[$detail->value] = $declaration;
            DB::transaction(static fn (): bool|Refusal => $store->unset($declaration));
        }

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('notSet', ['name', 'timeZone', 'currency']);

        $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): object => $store->set($declarations['timeZone'], $declarations['timeZone']->default)));
        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)
            ->assertJsonPath('timeZone', 'Etc/UTC')
            ->assertJsonPath('notSet', ['name', 'currency']);

        foreach (['name' => 'A Sample Workshop', 'currency' => 'CAD'] as $detail => $value) {
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(static fn (): object => $store->set($declarations[$detail], $value)));
        }
        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('notSet', []);
        foreach ($declarations as $declaration) {
            DB::transaction(static fn (): bool|Refusal => $store->unset($declaration));
        }
    }

    public function test_the_feedback_button_is_on_from_the_start_and_reads_off_once_set_off(): void
    {
        $this->assertTrue($this->app->make(SettingDeclarations::class)->find(FeedbackSettings::BUTTON)?->default);
        $this->swap(SettingsReader::class, new StaticSettings([...$this->defaults(), FeedbackSettings::BUTTON => false]));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('feedbackButton', false);
    }

    public function test_a_fresh_install_starts_neutral(): void
    {
        $declarations = $this->app->make(SettingDeclarations::class);

        $this->assertSame('Organization name', $declarations->find(SystemSettings::ORGANIZATION_NAME)?->default);
        $this->assertSame('Etc/UTC', $declarations->find(SystemSettings::ORGANIZATION_TIME_ZONE)?->default);
        $this->assertSame('XXX', $declarations->find(SystemSettings::ORGANIZATION_CURRENCY)?->default);
        $this->assertSame('', $declarations->find(SystemSettings::ORGANIZATION_HEADLINE)?->default);
        $this->assertSame('', $declarations->find(SystemSettings::ORGANIZATION_INTRODUCTION)?->default);
        $this->assertSame('', $declarations->find(SystemSettings::ORGANIZATION_REASONS_TO_JOIN)?->default);
        $this->assertSame('', $declarations->find(SystemSettings::ORGANIZATION_ABOUT_TEACHING)?->default);
        $this->assertSame('', $declarations->find(SystemSettings::ORGANIZATION_ABOUT_MEMBERSHIP)?->default);
    }

    /**
     * Every declared setting at its default.
     *
     * @return array<string, string|int|bool|array<array-key, mixed>>
     */
    private function defaults(): array
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }

        return $values;
    }
}
