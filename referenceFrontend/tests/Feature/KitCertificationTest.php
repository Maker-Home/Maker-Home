<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Enums\CertificationState;
use App\Http\Middleware\ContentSecurityHeaders;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Psr\Clock\ClockInterface;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A certification's card of the kit (resources/views/components/certification.blade.php) in each state a
 * person can stand in with one, with its days, how it was granted, the next class and its one button;
 * and its page in the kit (/components/certifications).
 */
final class KitCertificationTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private const string ZONE = 'America/Chicago';

    private ScriptedApi $api;

    public function test_a_current_one_says_valid_until_its_day_and_how_it_was_granted_and_names_no_class(): void
    {
        $html = (string) $this->blade('<x-certification name="Laser cutter" state="current" valid-until="2030-01-31" grant-method="class" granted-on="2029-02-01" course="Laser cutter refresher" href="/events/anEvent" />');

        $this->assertSeeInOrderIn($html, [
            '<article class="mh-cert" aria-labelledby="certificationName" data-testid="certification">',
            '<div class="mh-cert__body">',
            '<p class="mh-cert__title" id="certificationName">Laser cutter</p>',
            '<p class="mh-cert__meta" data-testid="certificationDays">Valid until <time datetime="2030-01-31">31 January 2030</time></p>',
            '<p class="mh-cert__meta" data-testid="certificationGranted">Granted for a class, <time datetime="2029-02-01">1 February 2029</time></p>',
            '</div>',
            '<div class="mh-cert__side">',
            '<p class="mh-cert__state" data-testid="certificationState">Current</p>',
            '<a class="btn btn-outline-primary btn-sm" href="/events/anEvent" data-mh-modal data-mh-page data-testid="certificationDetails">Details<span class="visually-hidden"> of the next class for Laser cutter</span></a>',
            '</div>',
            '</article>',
        ]);
        $this->assertStringNotContainsString('mh-cert__class', $html, 'A current one needs no class.');
        $this->assertStringNotContainsString('refresher', $html);
    }

    public function test_one_with_no_end_says_it_does_not_expire_and_one_with_no_link_draws_no_button(): void
    {
        $html = (string) $this->blade('<x-certification name="Orientation" state="current" />');

        $this->assertMatchesRegularExpression('#<p class="mh-cert__meta" data-testid="certificationDays">\s*Does not expire\s*</p>#', $html);
        $this->assertStringNotContainsString('Valid until', $html);
        $this->assertStringNotContainsString('data-testid="certificationGranted"', $html);
        $this->assertStringNotContainsString('<a ', $html, 'Nothing to open, so no button.');
        $this->assertStringNotContainsString('<button', $html);
    }

    public function test_one_due_for_renewal_is_amber_and_names_its_next_class_in_the_organizations_zone(): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now())->setTimezone(new \DateTimeZone('UTC'));
        $starts = $now->modify('+9 days')->setTime(2, 30);
        $shown = $starts->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i T');
        $this->assertNotSame($starts->format('j M Y, H:i'), $starts->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i'), 'The zone moves the time, so the test would see it ignored.');

        $html = (string) $this->blade('<x-certification name="Wood lathe" :state="\App\Enums\CertificationState::DueForRenewal" valid-until="2030-03-04" course="Wood lathe refresher" :next-class="$starts" href="/events/anEvent" />', ['starts' => $starts]);

        $this->assertSeeInOrderIn($html, [
            'Valid until <time datetime="2030-03-04">4 March 2030</time>',
            '<p class="mh-cert__class" data-testid="certificationClass">Next class: Wood lathe refresher, <time datetime="'.$starts->format('Y-m-d\TH:i:s\Z').'">'.$shown.'</time>',
            '<p class="mh-cert__state mh-cert__state--due" data-testid="certificationState">Due for renewal</p>',
            'Details',
        ]);
    }

    public function test_an_expired_one_is_red_says_when_it_ended_and_until_when_it_can_be_renewed_and_that_no_class_is_scheduled(): void
    {
        $html = (string) $this->blade('<x-certification name="Welding" state="expired" valid-until="2030-01-31" renewable-until="2030-05-01" grant-method="hand" granted-on="2029-01-01" course="Welding refresher" />');

        $this->assertSeeInOrderIn($html, [
            '<p class="mh-cert__meta" data-testid="certificationDays">',
            '<span>Expired <time datetime="2030-01-31">31 January 2030</time></span>',
            '<span>Renew by <time datetime="2030-05-01">1 May 2030</time></span>',
            '</p>',
            'Granted by hand, <time datetime="2029-01-01">1 January 2029</time>',
            '<p class="mh-cert__class" data-testid="certificationClass">Welding refresher: no class scheduled',
            '<p class="mh-cert__state mh-cert__state--stopped" data-testid="certificationState">Expired</p>',
        ]);
        $this->assertStringNotContainsString('Valid until', $html);
        $this->assertStringNotContainsString('Next class', $html);
    }

    public function test_a_lapsed_one_is_grey_and_says_when_it_ended(): void
    {
        $html = (string) $this->blade('<x-certification name="Metal lathe" state="lapsed" valid-until="2028-06-30" renewable-until="2028-09-28" course="Metal lathe basics" />');

        $this->assertSeeInOrderIn($html, [
            '<p class="mh-cert__meta" data-testid="certificationDays">Expired <time datetime="2028-06-30">30 June 2028</time></p>',
            'Metal lathe basics: no class scheduled',
            '<p class="mh-cert__state mh-cert__state--none" data-testid="certificationState">Lapsed</p>',
        ]);
        $this->assertStringNotContainsString('Renew by', $html, 'A lapsed one can no longer be renewed.');
    }

    public function test_a_revoked_one_is_red_and_says_when_and_why(): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now());
        $html = (string) $this->blade('<x-certification name="CNC router" state="revoked" :revoked-at="$at" reason="Left it running." valid-until="2030-01-31" grant-method="import" />', ['at' => $now]);

        $this->assertSeeInOrderIn($html, [
            '<p class="mh-cert__meta" data-testid="certificationDays">Revoked <time datetime="'.$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z').'">',
            '<p class="mh-cert__reason" data-testid="certificationReason">Reason: Left it running.</p>',
            '<p class="mh-cert__meta" data-testid="certificationGranted">Imported</p>',
            '<p class="mh-cert__state mh-cert__state--stopped" data-testid="certificationState">Revoked</p>',
        ]);
        $this->assertStringNotContainsString('Valid until', $html, 'A revoked one is valid until no day.');
    }

    public function test_one_not_held_is_grey_with_no_days_and_no_grant_and_names_the_class_that_grants_it(): void
    {
        $html = (string) $this->blade('<x-certification name="Vinyl cutter" state="notHeld" valid-until="2030-01-31" grant-method="hand" course="Vinyl cutter basics" href="/events/anEvent" />');

        $this->assertSeeInOrderIn($html, [
            '<p class="mh-cert__title" id="certificationName">Vinyl cutter</p>',
            'Vinyl cutter basics: no class scheduled',
            '<p class="mh-cert__state mh-cert__state--none" data-testid="certificationState">Not held</p>',
            'Details',
        ]);
        $this->assertStringNotContainsString('data-testid="certificationDays"', $html);
        $this->assertStringNotContainsString('data-testid="certificationGranted"', $html);
    }

    public function test_each_state_is_written_in_words_beside_its_dot_so_colour_is_never_the_only_sign(): void
    {
        foreach (CertificationState::cases() as $state) {
            $html = (string) $this->blade('<x-certification name="Sample" :state="$state" />', ['state' => $state]);

            $this->assertStringContainsString('<p class="'.$state->classes().'" data-testid="certificationState">'.$state->word().'</p>', $html, $state->value);
        }
    }

    public function test_a_day_the_card_cannot_read_is_shown_as_it_came_and_every_value_is_escaped(): void
    {
        $html = (string) $this->blade('<x-certification name="<b>Sample</b>" state="revoked" reason="<i>why</i>" />');
        $odd = (string) $this->blade('<x-certification name="Sample" state="current" valid-until="2030-02-30" />');

        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('<i>', $html);
        $this->assertSame(1, substr_count($html, '&lt;b&gt;Sample&lt;/b&gt;'));
        $this->assertStringContainsString('Reason: &lt;i&gt;why&lt;/i&gt;', $html);
        $this->assertStringContainsString('Valid until 2030-02-30</p>', $odd);
        $this->assertStringNotContainsString('<time', $odd);
    }

    public function test_the_page_puts_its_own_buttons_on_the_side_after_details(): void
    {
        $html = (string) $this->blade('<x-certification name="Sample" state="current" href="/a"><x-slot:actions><a class="btn btn-sm" href="/b">Revoke</a></x-slot:actions></x-certification>');

        $this->assertSeeInOrderIn($html, ['<div class="mh-cert__side">', 'Current', 'href="/a"', 'Details', 'href="/b">Revoke</a>', '</div>', '</article>']);
    }

    public function test_the_sheet_draws_the_side_past_a_rule_from_36rem_and_under_a_level_rule_below(): void
    {
        $sheet = (string) file_get_contents(public_path('assets/app.css'));

        $roster = strpos($sheet, '/* ---------- The roster:');
        $cards = strpos($sheet, '/* ---------- A certification\'s card:');
        $this->assertNotFalse($roster);
        $this->assertNotFalse($cards);
        $this->assertGreaterThan($roster, $cards, 'The card\'s section follows the roster\'s.');
        $this->assertMatchesRegularExpression('#\.mh-cert__side \{[^}]*border-top: 1px solid var\(--mh-line\);#', $sheet);
        $this->assertMatchesRegularExpression('#@media \(min-width: 36rem\) \{\s*\.mh-cert \{\s*grid-template-columns: minmax\(0, 1fr\) auto;[^}]*\}\s*\.mh-cert__side \{[^}]*border-left: 1px solid var\(--mh-line\);#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-cert__state--due \{\s*color: var\(--tblr-warning\);#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-cert__state--stopped \{\s*color: var\(--tblr-danger\);#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-cert__state--none \{\s*color: var\(--mh-muted\);#', $sheet);
    }

    public function test_the_kit_page_draws_each_state_under_the_policy_with_nothing_inline(): void
    {
        $response = $this->get('/components/certifications')->assertOk();
        $html = (string) $response->getContent();
        $details = route('kit.modal', [], false);

        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        $this->assertStringContainsString('<body class="mh-portal mh-area-member" data-mh-layout="', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSeeInOrderIn($html, [
            'data-testid="certificationParts"',
            'data-testid="sampleCertificationCurrent"', 'Valid until <time', 'Granted for a class', '>Current</p>',
            'data-testid="sampleCertificationNoEnd"', 'Does not expire', 'Imported', '>Current</p>',
            'data-testid="sampleCertificationDue"', 'Valid until <time', 'Next class: Wood lathe refresher, <time', '>Due for renewal</p>', 'Details',
            'data-testid="sampleCertificationExpired"', 'Expired <time', 'Renew by <time', 'Granted by hand', 'data-testid="sampleCertificationExpiredNote">Note: Signed off after a supervised weld test.</p>', 'Welding refresher: no class scheduled', '>Expired</p>',
            'data-testid="sampleCertificationLapsed"', 'Expired <time', 'Next class: Metal lathe basics', '>Lapsed</p>', 'Details',
            'data-testid="sampleCertificationRevoked"', 'Revoked <time', 'Reason: ', '>Revoked</p>',
            'data-testid="sampleCertificationNotHeld"', 'Next class: Vinyl cutter basics', '>Not held</p>', 'Details',
        ]);
        $this->assertSame(3, substr_count($html, 'href="'.$details.'" data-mh-modal'), 'Each of the three Details buttons opens the kit\'s sample form.');
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'The card calls nothing.');
    }

    public function test_the_component_page_leads_to_the_certification_parts(): void
    {
        foreach (['/components', '/components/portal', '/components/admin'] as $path) {
            $html = (string) $this->get($path)->assertOk()->getContent();

            $this->assertStringContainsString('data-testid="certificationPartsLink"', $html, $path);
            $this->assertStringContainsString('href="'.route('kit.certifications').'"', $html, $path);
        }
    }

    public function test_the_certification_parts_do_not_exist_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $page = $app->make(Kernel::class)->handle(Request::create('/components/certifications'));
        } finally {
            putenv('MH_ENVIRONMENT='.$previous);
            $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = $previous;
        }

        $this->assertSame(404, $page->getStatusCode());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"r487cf47f7a0a5c4cc13d66bf7caf2cef"', 'name' => 'Sample organization', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }

    /**
     * Assert that the markup holds each text, in order, as it is written.
     *
     * @param  string  $html  The page or part.
     * @param  list<string>  $texts  The texts, in the order they must stand.
     */
    private function assertSeeInOrderIn(string $html, array $texts): void
    {
        $from = 0;
        foreach ($texts as $text) {
            $at = strpos($html, $text, $from);
            $this->assertNotFalse($at, 'The markup holds "'.$text.'" after what came before it.');
            $from = $at + strlen($text);
        }
    }
}
