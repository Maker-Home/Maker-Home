<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\ApiTransport;
use App\ApiClient\PermissionKey;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The base of the admin screens' tests: the whole frontend through its kernel, a person signed in, and
 * the API faked by answers shaped as the contract describes them, by method and path. What the
 * person may do is the API's answer to readCurrentToken and listPersonPermissions, scripted by
 * {@see holding()}, which also scripts the organization, whose time zone ({@see ZONE}) times are shown in.
 * A person's page reads the orientation photo, which by default none of the three people has.
 */
abstract class AdminTestCase extends TestCase
{
    /** The signed-in person's id. */
    protected const string ME = 'MeMeMeMeMeMeMeMeMeMe01';

    /** Another person's id. */
    protected const string OTHER = 'OtherOtherOtherOther01';

    /** A third person's id. */
    protected const string THIRD = 'ThirdThirdThirdThird01';

    /** The organization's time zone, which is not UTC, so a moment shown in UTC is told apart. */
    protected const string ZONE = 'America/New_York';

    /** The API, faked. */
    protected ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Sample organization', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone']);
        foreach ([self::ME, self::OTHER, self::THIRD] as $personId) {
            $this->api->always('GET', '/api/v1/people/'.$personId.'/orientationPhoto', 404, self::refusal('notFound', 'There is no such photo.'));
        }
        // Every person keeps saved views of what they may open, so a list or a report reads them.
        $this->api->always('GET', '/api/v1/savedViews', 200, self::page([]));
        $this->app->instance(ApiTransport::class, $this->api);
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
            'personId' => self::ME,
            'personName' => AdminScreenTestCase::ACCOUNT_NAME,
            'signInAddress' => AdminScreenTestCase::ACCOUNT_ADDRESS,
            'permissionsHeld' => array_map(static fn (PermissionKey $permission): string => $permission->value, array_values($permissions)),
            'clientId' => 'ClientClientClientCli01',
            'personalTokenId' => null,
            'scope' => 'everything',
            'issuedAt' => self::at('-10 days'),
            'expiresAt' => self::at('+10 minutes'),
            'signInSessionId' => 'SessionSessionSession01',
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => null,
            'teaching' => false,
            'schedulesClasses' => false,
            'onFamilyAccount' => false, 'member' => false,
        ]);
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone']);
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
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    protected static function page(array $items, ?string $nextCursor = null): array
    {
        return ['items' => $items, 'nextCursor' => $nextCursor];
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
            'name' => 'Sample Person',
            'email' => 'sample@example.org',
            'phone' => '+15555550100',
            'postalAddress' => null,
            'emergencyContact' => null,
            'contactPoints' => [['channel' => 'email', 'pluginId' => null, 'pluginName' => null, 'address' => 'sample@example.org', 'working' => true, 'notWorkingReason' => null, 'tiedBy' => null]],
            'guardians' => [],
            'guardianOf' => [],
            'inChargeElsewhere' => false,
            'dateOfBirth' => self::on('-34 years'),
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
            'name' => 'Sample plan',
            'price' => ['amount' => 2500, 'currency' => 'USD'],
            'term' => 'monthly',
            'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600,
            'needsApproval' => false,
            'publicCanBuy' => true,
            'description' => null,
            'createdAt' => self::at('-10 days'),
            'updatedAt' => self::at('-9 days'),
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
            'person' => ['id' => self::OTHER, 'name' => 'Sample Person'],
            'plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'name' => 'Sample plan'],
            'householdId' => null,
            'startedOn' => self::on('-10 days'),
            'paidThrough' => self::on('+20 days'),
            'endsOn' => null,
            'canceledAt' => null,
            'standing' => 'good',
            'assignedWithoutCharge' => false,
            'assignment' => null,
            'inChargeElsewhere' => false,
            'lastBroughtAt' => null,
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
