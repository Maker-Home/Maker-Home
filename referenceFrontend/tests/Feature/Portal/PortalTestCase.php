<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The base of the portal's tests: the frontend whole, through its kernel, with the API faked by answers
 * shaped as the contract describes them, and a member signed in whose own record, with their memberships
 * and their balance, the API answers as a test scripts it. It stands on the admin screens' base for the fake transport and the
 * dialog that confirms it is you, which the portal shares.
 */
abstract class PortalTestCase extends AdminScreenTestCase
{
    /** The version tag of a person as {@see personResponse()} gives them, which a form drawn from that record sends back. */
    protected const string MEMBER_TAG = '"r477a2f1ff840283b724a591f1c027bd8"';

    /**
     * Give what a page that lists a person's agreements reads of every member, which a test scripts
     * itself only to say something else: no agreement. The home and the profile read them with the
     * record ({@see self::agreementsIncluded()}). The person's record says by default that they have neither
     * photo, so the profile reads none; it reads their certifications, which by default they hold none of. The
     * Billing page draws the card Recurring, which by default holds nothing. The security page reads
     * what a personal token may be limited to, which by default is every choice, each usable.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/recurringItems', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/personalTokenScopes', 200, A::personalTokenScopes());
    }

    /**
     * Give what the page of classes reads after what a person teaches, for a test of its teaching: no
     * program to come to and no request for a class, each until a test scripts its own. A program read the
     * test scripts is given first, to the reads of teaching.
     */
    protected function giveClassesReads(): void
    {
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionRequests', 200, A::list([]));
    }

    /**
     * Give what the Billing page reads beside the person's record, for a test of the membership's card on it:
     * nothing owed, no next charge, no invoice, no payment and no saved card, each until a test scripts its own.
     */
    protected function givePaymentsReads(): void
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $person = '/api/v1/people/'.$this->personId;
        $this->api->fallback('GET', $person.'/account', 200, ['personId' => $this->personId, 'etag' => '"r00aec2b22318e0f181af59192a0f8655"', 'legacySubscriptions' => [], 'billingDay' => null, 'nextCharge' => null,
            'owed' => $money(0), 'overdue' => $money(0), 'inCredit' => $money(0), 'savedMethod' => null, 'things' => []]);
        $this->api->fallback('GET', $person.'/invoices', 200, A::list([]));
        $this->api->fallback('GET', $person.'/payments', 200, A::list([]));
        $this->api->fallback('GET', $person.'/paymentMethods', 200, A::list([]));
    }

    /**
     * The person's balance as their own record carries it, each amount in minor units of US dollars.
     *
     * @param  int  $owed  What they owe.
     * @param  int  $overdue  What of that is overdue.
     * @param  int  $inCredit  What they have in credit.
     * @return array<string, mixed>
     */
    protected static function balanceResponse(int $owed = 0, int $overdue = 0, int $inCredit = 0): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return [
            'owed' => $money($owed),
            'overdue' => $money($overdue),
            'inCredit' => $money($inCredit),
            'awaitingDecision' => $money(0),
        ];
    }

    /**
     * Forget what this test's application kept of the requests before (the answers not yet given, the
     * person read, the controllers made), so the next page is drawn afresh from the answers scripted
     * next, as a browser's next request is: for a test of a press that reads its page again after it.
     */
    protected function drawAfresh(): void
    {
        $this->api->forgetResponses();
        $this->asANewRequest();
    }

    /**
     * Sign a member in, whose own record the API answers with these fields and the memberships it carries.
     * The token in use says they are on a family account where the record names a household, as the
     * server answers it. The organization defines no field of its own, and the member has asked for no
     * reimbursement, unless a test answers otherwise.
     *
     * @param  array<string, mixed>  $fields  Fields of their record in place of the defaults.
     * @param  list<array<string, mixed>>  $memberships  Their memberships not ended, the newest first.
     * @param  list<string>  $permissions  The permission keys the API says they hold through a role; none
     *                                     for a member with no role.
     * @param  array<string, mixed>  $token  Fields of the read of who is calling in place of the defaults.
     */
    protected function signInAsMember(array $fields = [], array $memberships = [], array $permissions = [], array $token = []): void
    {
        $record = self::personResponse($this->personId, ['memberships' => $memberships, ...self::agreementsIncluded([]), ...$fields]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, $token + ['onFamilyAccount' => ($record['household'] ?? null) !== null]
            + A::currentToken($this->personId, $this->signInSessionId, $permissions, (string) $record['displayName'], is_string($record['signInAddress']) ? $record['signInAddress'] : null));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, $record);
        $this->api->fallback('GET', '/api/v1/profileFields', 200, A::list([]));
        // Billing lists their reimbursement requests; none, unless a test answers otherwise.
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/reimbursementRequests', 200, A::list([]));
    }

    /**
     * What a person's own record carries when it is read with their agreements included: the
     * agreements' first page, and the two includes a person may be given of themselves.
     *
     * @param  list<array<string, mixed>>  $agreements  Where they stand in each agreement, as listPersonAgreements answers it.
     * @return array<string, mixed>
     */
    protected static function agreementsIncluded(array $agreements): array
    {
        return ['included' => ['agreements' => A::list($agreements)], 'includable' => ['messages', 'agreements'], 'includeWaiting' => []];
    }

    /**
     * What a person's own record carries when it is read with their agreements included and the server
     * could not read them just then: offered, and not given.
     *
     * @return array<string, mixed>
     */
    protected static function agreementsNotGiven(): array
    {
        return ['included' => new \stdClass, 'includable' => ['messages', 'agreements'], 'includeWaiting' => []];
    }

    /**
     * What a browser sends of a form as the page drew it: every control that is not disabled, a file or a
     * button, a box only where it is ticked, by name, as the server reads it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The form's id.
     * @return array<array-key, mixed>
     */
    protected static function sentAsDrawn(string $html, string $id): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById($id);
        self::assertNotNull($form, 'The page draws the form '.$id.'.');
        $pairs = [];
        foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $control) {
            $type = strtolower((string) $control->getAttribute('type'));
            if ($control->hasAttribute('disabled') || $control->closest('fieldset[disabled]') !== null || in_array($type, ['file', 'submit', 'button'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && ! $control->hasAttribute('checked'))) {
                continue;
            }
            $value = match (strtolower($control->tagName)) {
                'textarea' => $control->textContent,
                'select' => ($control->querySelector('option[selected]') ?? $control->querySelector('option'))?->getAttribute('value') ?? '',
                default => $control->getAttribute('value') ?? '',
            };
            $pairs[] = rawurlencode((string) $control->getAttribute('name')).'='.rawurlencode((string) $value);
        }
        parse_str(implode('&', $pairs), $sent);

        return $sent;
    }

    /**
     * A person as they read their own record: every field their own relationship lets them see.
     *
     * @param  string  $id  Their id.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    protected static function personResponse(string $id, array $fields = []): array
    {
        return [
            'id' => $id,
            'etag' => '"r477a2f1ff840283b724a591f1c027bd8"',
            'displayName' => 'Sample Member',
            'legalName' => 'Sample Member',
            'email' => 'member@example.org',
            'phone' => '+15555550100',
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sample City', 'region' => 'Sample Region', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199', 'relationship' => 'Friend'],
            'contactPoints' => [],
            'guardians' => [],
            'guardianOf' => [],
            'inChargeElsewhere' => false,
            'photoUrl' => null,
            'dateOfBirth' => self::day('-34 years'),
            'under18' => false,
            'signInAddress' => 'member@example.org',
            'secondFactorSetUp' => false,
            'householdId' => null,
            'suspended' => false,
            'createdAt' => A::MOMENT,
            'updatedAt' => A::MOMENT,
            'memberships' => [],
            'balance' => self::balanceResponse(),
            ...$fields,
        ];
    }

    /**
     * A membership as the person's record carries it.
     *
     * @param  string  $standing  Its standing.
     * @param  string  $planName  Its plan's name.
     * @return array<string, mixed>
     */
    protected static function membershipResponse(string $standing, string $planName = 'Sample plan'): array
    {
        return [
            'id' => A::id('membership'.$standing),
            'etag' => '"reba6aaf4785a460f805ab19dca53982f"',
            'person' => A::personSummary('signedIn', 'Sample Member'),
            'plan' => ['id' => A::id('plan'), 'etag' => '"red5adb497f18db9c794c378e8785a6cd"', 'name' => $planName],
            'householdId' => null,
            'startedOn' => self::day('-10 days'),
            'paidThrough' => self::day('+20 days'),
            'endsOn' => null,
            'canceledAt' => null,
            'status' => $standing,
            'firstTermStartsAfterProgram' => null, 'firstTermStartsBy' => null, 'assignedWithoutCharge' => false,
            'assignment' => null,
            'inChargeElsewhere' => false,
            'lastBroughtAt' => null,
            'freeMonthsLeft' => 0,
            'pendingPlanChange' => null,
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
     * Assert that the account menu, under the person's name, offers an entry.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $label  What the entry says.
     */
    protected static function assertAccountMenuOffers(TestResponse $response, string $label): void
    {
        self::assertStringContainsString('<span class="nav-link-title">'.$label.'</span>', self::accountMenuOf($response), 'The account menu offers '.$label.'.');
    }

    /**
     * A page as drawn, less the account menu's Developer group, whose API documentation is the one admin
     * page offered to everyone signed in (`docs/reference/architecture.md`, API-9).
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    protected static function outsideDeveloperGroup(TestResponse $response): string
    {
        return (string) preg_replace('#<details\b[^>]*data-testid="accountDeveloper"[^>]*>.*?</details>#s', '', (string) $response->getContent());
    }

    /**
     * The account menu of a page, as drawn: the person's name, their own entries, the way to their sign-in
     * and security, and the sign-out form.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    protected static function accountMenuOf(TestResponse $response): string
    {
        if (preg_match('#<details\b[^>]*data-testid="accountMenu"[^>]*>.*?data-mh-sign-out.*?</form>#s', (string) $response->getContent(), $menu) !== 1) {
            self::fail('The page draws no account menu.');
        }

        return $menu[0];
    }

    /**
     * The member's menu bar of a page, as drawn: from the menu to the header's right side, which holds
     * the switch and the account menu.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    protected static function barOf(TestResponse $response): string
    {
        $html = (string) $response->getContent();
        if (preg_match('#data-testid="portalNavigation".*?(?=<div class="mh-header__actions">|</header>)#s', $html, $bar) !== 1) {
            self::fail('The page draws no member\'s menu.');
        }

        return $bar[0];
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
        $response->assertHeader('Cache-Control', 'no-cache, private');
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
