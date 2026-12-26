<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The frontend's own `/.well-known/security.txt`: the organization's security contact as the API answers it, with an
 * expiry a fixed time ahead of the moment it is read and a copy a visitor may keep, not found while no contact is set,
 * and unavailable and kept by nobody while the API cannot say.
 */
final class SecurityContactTest extends TestCase
{
    public function test_the_contact_is_published_with_an_expiry_ahead_of_now_and_may_be_kept(): void
    {
        $this->organizationAnswers(200, ['etag' => '"rc894bcadd5ddc11f95df824785e0b081"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => 'mailto:security@example.org', 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $now = CarbonImmutable::instance($this->app->make(ClockInterface::class)->now())->utc()->startOfSecond();
        $this->travelTo($now);

        $response = $this->get('/.well-known/security.txt');

        $response->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame("Contact: mailto:security@example.org\nExpires: {$now->addDays(30)->format('Y-m-d\TH:i:s\Z')}\n", $response->getContent());
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_kept_answer_names_no_browser_so_it_sets_no_cookie_and_leaves_the_session_alone(): void
    {
        $this->organizationAnswers(200, ['etag' => '"rc894bcadd5ddc11f95df824785e0b081"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => 'mailto:security@example.org', 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->app->make('session.store')->flash('securityContactSample', 'kept for the next page');

        $response = $this->get('/.well-known/security.txt');

        $response->assertOk();
        $this->assertSame([], $response->headers->all('set-cookie'));
        $this->assertSame([], $response->headers->getCookies());
        $this->assertSame('kept for the next page', $this->app->make('session.store')->get('securityContactSample'));
    }

    public function test_while_no_contact_is_set_the_file_is_not_found(): void
    {
        $this->organizationAnswers(200, ['etag' => '"rc894bcadd5ddc11f95df824785e0b081"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);

        $response = $this->get('/.well-known/security.txt');

        $response->assertNotFound()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertStringNotContainsString('Contact:', (string) $response->getContent());
    }

    public function test_while_the_api_cannot_say_the_file_is_unavailable_and_kept_by_nobody(): void
    {
        $this->organizationAnswers(503, ['error' => ['code' => 'unavailable', 'message' => 'Later.', 'devMessage' => 'Down.', 'fields' => (object) []]]);

        $response = $this->get('/.well-known/security.txt');

        $response->assertStatus(503)->assertHeader('Retry-After', '60');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('Contact:', (string) $response->getContent());
    }

    /**
     * Script the API's answer to readOrganization.
     *
     * @param  int  $status  The answer's status.
     * @param  array<string, mixed>  $body  The answer's body.
     */
    private function organizationAnswers(int $status, array $body): void
    {
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->respond('GET', '/api/v1/organization', $status, $body));
    }
}
