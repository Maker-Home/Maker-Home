<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\ApiTransport;
use App\ApiClient\PermissionKey;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The base of the admin screens' tests: the whole frontend through its kernel, a person signed in, and
 * the API faked by answers shaped as the contract describes them, by method and path. What the
 * person may do is the API's answer to readCurrentToken and listPersonPermissions, scripted by
 * {@see holding()}, which also scripts the organization, whose time zone ({@see ZONE}) times are shown in.
 * A person's record says by default that they have no photo and no private photo, so a page reads none.
 */
abstract class AdminTestCase extends TestCase
{
    /** The signed-in person's id. */
    protected const string ME = 'MeMeMeMeMeMeMeMeMeMe01';

    /** Another person's id. */
    protected const string OTHER = 'OtherOtherOtherOther01';

    /** A third person's id. */
    protected const string THIRD = 'ThirdThirdThirdThird01';

    /** The version tag of a person as {@see person()} gives them, which a form drawn from that read sends back. */
    protected const string PERSON_TAG = '"r0024204e8560936eef9b5d4c5f915194"';

    /** The organization's time zone, which is not UTC, so a moment shown in UTC is told apart. */
    protected const string ZONE = 'America/New_York';

    /** The API, faked. */
    protected ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freshApi();
    }

    /**
     * Fake the API afresh, with nothing scripted but what every page reads: the organization, the
     * person's saved views, of which there are none, and the catalogue of reports, refused. A photo is read only where a record says there is one,
     * so a read nobody scripted fails the test.
     */
    private function freshApi(): void
    {
        $this->api = new ScriptedApi;
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"r2075fba10ea7ead977323eb1dde1b2bf"', 'name' => 'Sample organization', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        // Every person keeps saved views of what they may open, so a list or a report reads them.
        $this->api->always('GET', '/api/v1/savedViews', 200, self::page([]));
        // A list's Export asks the catalogue of the reports the person may run; refused, it is drawn as the
        // permission to run reports alone says, so a test of what Export offers scripts the catalogue itself.
        $this->api->always('GET', '/api/v1/reports', 403, self::refusal('permissionMissing', 'You may not list the reports.'));
        // The membership page of the admin's tests reads its free months: none given.
        $this->api->always('GET', '/api/v1/memberships/MemberMemberMember0001/freeMonthGrants', 200, self::page([]));
        // Every portal page reads the person's open payment cases for its banner: none.
        $this->api->always('GET', '/api/v1/people/'.self::ME.'/recoveryCases', 200, self::page([]));
        $this->app->instance(ApiTransport::class, $this->api);
    }

    /**
     * Assert that a page draws every control a person lacks the permission for, disabled, in place of
     * leaving it out (docs/codingStandards.md, Pages), as {@see AdminScreenTestCase::assertControlsDisabledNotLeftOut()}
     * does for the screens scripted that way: the page is drawn twice, from answers scripted afresh
     * before each, for a person who holds every permission there is and then for one who holds the
     * page's view permissions alone, each drawing with its controllers made afresh. Each control the
     * first drawing names by its `data-testid` is in the second too, but those that go with a record or a
     * field the person is not shown (SEC-10).
     *
     * @param  string  $url  The page's address.
     * @param  list<PermissionKey>  $viewPermissions  The permissions that open the page.
     * @param  \Closure(): void  $script  Scripts the API's answers for one drawing of the page.
     * @param  list<string>  $leftOutWithTheirRecord  The `data-testid`s of the controls left out with their record or field.
     */
    protected function assertControlsDisabledNotLeftOut(string $url, array $viewPermissions, \Closure $script, array $leftOutWithTheirRecord = []): void
    {
        $pages = [];
        foreach ([PermissionKey::cases(), $viewPermissions] as $permissions) {
            $this->freshApi();
            $this->app->forgetScopedInstances();
            foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            $this->holding(...$permissions);
            $script();
            $pages[] = (string) $this->get($url)->assertOk()->getContent();
        }

        self::assertSame([], AdminScreenTestCase::controlsLeftOut($pages[0], $pages[1], $leftOutWithTheirRecord), 'Each of these is left out for want of a permission, where it should be drawn disabled.');
    }

    /**
     * Sign a person in who holds these permissions, as the API answers it.
     *
     * @param  PermissionKey  ...$permissions  What they may do.
     */
    protected function holding(PermissionKey ...$permissions): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->always('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"r6d73549a04af20d32ca36d82f949f66a"',
            'person' => ['id' => self::ME, 'etag' => '"re789d222ee5440625781c88b160cb32a"', 'name' => AdminScreenTestCase::ACCOUNT_NAME],
            'signInAddress' => AdminScreenTestCase::ACCOUNT_ADDRESS,
            'grantedPermissions' => array_map(static fn (PermissionKey $permission): string => $permission->value, array_values($permissions)),
            'clientId' => 'ClientClientClientCli01',
            'personalTokenId' => null,
            'scopes' => ['everything'],
            'issuedAt' => self::at('-10 days'),
            'expiresAt' => self::at('+10 minutes'),
            'signInSessionId' => 'SessionSessionSession01',
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => null,
            'teaching' => false,
            'schedulesSessions' => false,
            'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"rc68adfd60457f1654d92cd8696bc7432"', 'name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
    }

    /**
     * Answer every read of the sections of a person's page with nothing to show, wherever a test scripts
     * nothing else for it ({@see PersonPageAnswers}): a test of one section or card of the page scripts
     * what it shows and leaves the rest to these.
     *
     * @param  string  $personId  The person the page shows.
     */
    protected function answerOtherSections(string $personId): void
    {
        foreach (PersonPageAnswers::emptySections($personId) as [$path, $status, $body]) {
            $this->api->always('GET', $path, $status, $body);
        }
    }

    /**
     * Assert that a page draws a control disabled for want of a permission, as `<x-permitted-action>`
     * draws it (docs/codingStandards.md, Pages): every element of its `data-testid` is a button that
     * cannot be pressed, with the kit's sentence as its title, so no working control of it is drawn.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $testid  The control's `data-testid`.
     */
    public static function assertControlDisabled(TestResponse $response, string $testid): void
    {
        $controls = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR)->querySelectorAll('[data-testid="'.$testid.'"]');
        self::assertGreaterThan(0, count($controls), 'The page draws '.$testid.'.');
        foreach ($controls as $control) {
            self::assertSame('BUTTON', $control->tagName, $testid.' is drawn as a disabled button.');
            self::assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
            self::assertSame(NoPermission::WORDS, $control->getAttribute('title'), $testid.' says the person does not have permission for it.');
        }
    }

    /**
     * A moment as the API writes it, some time from now: answers are made from the test's clock and
     * never carry a fixed date.
     *
     * @param  string  $relative  How far from now, as PHP reads it (`-2 hours`).
     */
    protected static function at(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d\\TH:i:s\\Z');
    }

    /**
     * A moment as every page shows it, some time from now: in the organization's zone, with the zone
     * named. It is worked out here with PHP's own clock arithmetic, never with the frontend's helper.
     *
     * @param  string  $relative  How far from now, as PHP reads it (`-2 hours`).
     */
    protected static function shown(string $relative): string
    {
        return (new \DateTimeImmutable(self::at($relative)))->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i T');
    }

    /**
     * A day as the API writes it, some time from today.
     *
     * @param  string  $relative  How far from today, as PHP reads it (`-34 years`).
     */
    protected static function on(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d');
    }

    /**
     * A page of a list as the API answers it.
     *
     * @param  list<array<string, mixed>>  $items  The items.
     * @param  ?string  $nextCursor  The next page's cursor; null on the last.
     * @return array{items: list<array<string, mixed>>, previousCursor: null, nextCursor: ?string}
     */
    protected static function page(array $items, ?string $nextCursor = null): array
    {
        return ['items' => $items, 'previousCursor' => null, 'nextCursor' => $nextCursor];
    }

    /**
     * A refusal as the API answers it.
     *
     * @param  string  $code  Its code.
     * @param  string  $message  The sentence for the person.
     * @param  array<string, string>  $fields  The fields at fault.
     * @return array{error: array{code: string, message: string, devMessage: string, fields: array<string, string>|\stdClass}}
     */
    protected static function refusal(string $code, string $message, array $fields = []): array
    {
        return ['error' => ['code' => $code, 'message' => $message, 'devMessage' => 'A developer message that no page shows.', 'fields' => $fields === [] ? new \stdClass : $fields]];
    }

    /**
     * A person as an admin who sees every class reads them.
     *
     * @param  string  $id  Their id.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    protected static function person(string $id, array $fields = []): array
    {
        return [
            'id' => $id,
            'etag' => '"r0024204e8560936eef9b5d4c5f915194"',
            'displayName' => 'Sample Person',
            'legalName' => 'Sample Person',
            'email' => 'sample@example.org',
            'phone' => '+15555550100',
            'postalAddress' => null,
            'emergencyContact' => null,
            'contactPoints' => [['channel' => 'email', 'plugin' => null, 'address' => 'sample@example.org', 'working' => true, 'suppressionReason' => null, 'linkedBy' => null]],
            'guardians' => [],
            'guardianOf' => [],
            'inChargeElsewhere' => false,
            'photoUrl' => null,
            'dateOfBirth' => self::on('-34 years'),
            'under18' => false,
            'signInAddress' => null,
            'secondFactorSetUp' => false,
            'householdId' => null,
            'suspended' => false,
            'suspension' => null,
            'createdAt' => self::at('-10 days'),
            'updatedAt' => self::at('-9 days'),
            ...$fields,
        ];
    }

    /**
     * A plan as the API answers it.
     *
     * @param  string  $id  Its id.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    protected static function plan(string $id, array $fields = []): array
    {
        return [
            'id' => $id,
            'etag' => '"r0024204e8560936eef9b5d4c5f915194"',
            'name' => 'Sample plan',
            'price' => ['amount' => 2500, 'currency' => 'USD'],
            'term' => 'monthly',
            'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600,
            'firstTermStartsAfterProgram' => null, 'needsApproval' => false,
            'publicCanBuy' => true,
            'description' => null,
            'createdAt' => self::at('-10 days'),
            'updatedAt' => self::at('-9 days'),
            'areas' => [],
            'hours' => [],
            ...$fields,
        ];
    }

    /**
     * A membership as the API answers it.
     *
     * @param  string  $id  Its id.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    protected static function membership(string $id, array $fields = []): array
    {
        return [
            'id' => $id,
            'etag' => '"r0024204e8560936eef9b5d4c5f915194"',
            'person' => ['id' => self::OTHER, 'etag' => '"r3b6283bef362957fe54c678be3180eab"', 'name' => 'Sample Person'],
            'plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"r0d74609254833564eb64100cd5eaad8c"', 'name' => 'Sample plan'],
            'householdId' => null,
            'startedOn' => self::on('-10 days'),
            'paidThrough' => self::on('+20 days'),
            'endsOn' => null,
            'canceledAt' => null,
            'status' => 'good',
            'firstTermStartsAfterProgram' => null, 'firstTermStartsBy' => null, 'assignedWithoutCharge' => false,
            'assignment' => null,
            'inChargeElsewhere' => false,
            'lastBroughtAt' => null,
            'freeMonthsLeft' => 0,
            'pendingPlanChange' => null,
            'createdAt' => self::at('-10 days'),
            'updatedAt' => self::at('-9 days'),
            ...$fields,
        ];
    }

    /**
     * The answer's page, with every form on it carrying the forgery token.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected static function assertEveryFormCarriesTheToken(TestResponse $response): void
    {
        $html = (string) $response->getContent();
        $posts = preg_match_all('/<form\b[^>]*method="post"[^>]*>/i', $html);
        $tokens = preg_match_all('/<form\b[^>]*method="post"[^>]*>\s*<input type="hidden" name="_token"/i', $html);
        self::assertGreaterThan(0, $posts);
        self::assertSame($posts, $tokens, 'Every form that changes something carries the forgery token first.');
    }

    /**
     * The answer's page carries nothing inline and no color of its own.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected static function assertNothingInline(TestResponse $response): void
    {
        $html = (string) $response->getContent();
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
    }
}
