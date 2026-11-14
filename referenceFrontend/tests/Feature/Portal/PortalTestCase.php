<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The base of the portal's tests: the frontend whole, through its kernel, with the API faked by answers
 * shaped as the contract describes them, and a member signed in whose own record and memberships the API
 * answers as a test scripts them. It stands on the admin screens' base for the fake transport and the
 * dialog that confirms it is you, which the portal shares.
 */
abstract class PortalTestCase extends AdminScreenTestCase
{
    /**
     * Sign a member in, whose own record the API answers with these fields and whose memberships it lists.
     *
     * @param  array<string, mixed>  $fields  Fields of their record in place of the defaults.
     * @param  list<array<string, mixed>>  $memberships  Their memberships, the newest first.
     */
    protected function signInAsMember(array $fields = [], array $memberships = []): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, $fields));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/memberships', 200, A::list($memberships));
    }

    /**
     * A person as they read their own record: every field their own relationship lets them see.
     *
     * @param  string  $id  Their id.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    protected static function personAnswer(string $id, array $fields = []): array
    {
        return [
            'id' => $id,
            'name' => 'Sample Member',
            'email' => 'member@example.org',
            'phone' => '+15555550100',
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sample City', 'region' => 'Sample Region', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199', 'relationship' => 'Friend'],
            'contactPoints' => [],
            'guardians' => [],
            'guardianOf' => [],
            'inChargeElsewhere' => false,
            'dateOfBirth' => self::day('-34 years'),
            'signInAddress' => 'member@example.org',
            'secondFactorSetUp' => false,
            'householdId' => null,
            'suspended' => false,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
            ...$fields,
        ];
    }

    /**
     * A membership as the API lists it.
     *
     * @param  string  $standing  Its standing.
     * @param  string  $planName  Its plan's name.
     * @return array<string, mixed>
     */
    protected static function membershipAnswer(string $standing, string $planName = 'Sample plan'): array
    {
        return [
            'id' => A::id('membership'.$standing),
            'person' => A::personSummary('signedIn', 'Sample Member'),
            'plan' => ['id' => A::id('plan'), 'name' => $planName],
            'householdId' => null,
            'startedOn' => self::day('-10 days'),
            'paidThrough' => self::day('+20 days'),
            'endsOn' => null,
            'canceledAt' => null,
            'standing' => $standing,
            'assignment' => null,
            'inChargeElsewhere' => false,
            'lastBroughtAt' => null,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A day as the API writes it, some time from today by the test's clock.
     *
     * @param  string  $relative  How far from today, as PHP reads it (`-34 years`).
     */
    protected static function day(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d');
    }

    /**
     * Assert that a page keeps the rules of every portal page: its status, the portal's layout, nothing
     * kept along the way, no style attribute, no style element, no inline script, and the forgery token in
     * every form that changes something.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  int  $status  The status it should have.
     */
    protected static function assertPortalPage(TestResponse $response, int $status = 200): void
    {
        $response->assertStatus($status);
        $response->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $response->getContent();
        self::assertStringContainsString('data-testid="portalNavigation"', $html);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        preg_match_all('/<form\b[^>]*method="post"[^>]*>(.*?)<\/form>/is', $html, $forms);
        foreach ($forms[1] as $form) {
            self::assertStringContainsString('name="_token"', $form, 'Every form carries the forgery token.');
        }
    }
}
