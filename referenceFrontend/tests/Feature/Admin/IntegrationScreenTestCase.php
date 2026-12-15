<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\ApiTransport;
use App\ApiClient\PermissionKey;
use App\Contracts\RandomSource;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FixedRandomSource;
use Tests\Support\ScriptedApiTransport;
use Tests\TestCase;

/**
 * The base of the admin screens' tests: the whole frontend through its kernel, a person signed in, and
 * the API faked by answers shaped as the contract describes them (api/openapi.json), each
 * scripted by its operation's method and path ({@see ScriptedApiTransport}).
 *
 * What the person may do is the API's answer: {@see holding()} scripts `readCurrentToken` and
 * `listPersonPermissions`, which the menu and the pages ask.
 */
abstract class IntegrationScreenTestCase extends TestCase
{
    /** The signed-in person's id. */
    protected const string PERSON_ID = 'AdminPersonId000000001';

    /** The organization's time zone, which is not UTC, so a moment shown in UTC is told apart. */
    protected const string ZONE = 'America/New_York';

    /** The API as the test scripts it. */
    protected ScriptedApiTransport $api;

    /** The moment the test runs at, to the minute, which every moment in an answer is built from. */
    private static ?CarbonImmutable $now = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $now = CarbonImmutable::now()->utc()->startOfMinute();
        self::$now = $now;
        $this->travelTo($now);
        $this->freshApi();
        $this->app->instance(RandomSource::class, new FixedRandomSource);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', $now->getTimestamp() + 600))->toArray()]);
    }

    /**
     * Fake the API afresh, with nothing scripted but the organization, which every page reads.
     */
    private function freshApi(): void
    {
        $this->api = new ScriptedApiTransport;
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"r704244d02164282b47a959a9f1fda4b1"', 'name' => 'Sample organization', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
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
     * Script the API to say the person holds these permissions, and no other.
     *
     * @param  PermissionKey  ...$permissions  The permissions.
     */
    protected function holding(PermissionKey ...$permissions): void
    {
        $this->api->always('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"r62a6d8efb96f114c6b902ed64513ee90"',
            'person' => ['id' => self::PERSON_ID, 'etag' => '"rfc2041dd3c02c034f21b35fba6eb9617"', 'name' => AdminScreenTestCase::ACCOUNT_NAME],
            'signInAddress' => AdminScreenTestCase::ACCOUNT_ADDRESS,
            'grantedPermissions' => array_map(static fn (PermissionKey $permission): string => $permission->value, array_values($permissions)),
            'clientId' => 'FrontendClientId000001',
            'personalTokenId' => null,
            'scopes' => ['everything'],
            'issuedAt' => self::at('-1 minute'),
            'expiresAt' => self::at('+9 minutes'),
            'signInSessionId' => 'SignInSessionId0000001',
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => null,
            'teaching' => false,
            'schedulesSessions' => false,
            'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
    }

    /**
     * A moment as the API writes it, relative to the test's own.
     *
     * @param  string  $change  How far from the test's moment, as `-1 day` or `+2 hours`.
     */
    protected static function at(string $change): string
    {
        return self::moment($change)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * A moment as the pages show it, relative to the test's own: in the organization's zone, which is
     * not UTC, with the zone named, worked out with Carbon and never with the frontend's helper.
     *
     * @param  string  $change  How far from the test's moment.
     */
    protected static function shown(string $change): string
    {
        return self::moment($change)->setTimezone(self::ZONE)->format('j M Y, H:i T');
    }

    /**
     * A moment relative to the test's own.
     *
     * @param  string  $change  How far from it.
     *
     * @throws \LogicException Before the test has set its moment.
     */
    private static function moment(string $change): CarbonImmutable
    {
        if (self::$now === null) {
            throw new \LogicException('The test sets its moment before it builds answers.');
        }

        return self::$now->modify($change);
    }

    /**
     * An answer in the API's refusal envelope.
     *
     * @param  string  $code  The refusal's code.
     * @param  string  $message  The sentence for the person.
     * @param  array<string, string>  $fields  Each field at fault.
     * @return array<string, mixed>
     */
    protected static function refusal(string $code, string $message, array $fields = []): array
    {
        return ['error' => [
            'code' => $code,
            'message' => $message,
            'devMessage' => 'A message for the developer that no page shows.',
            'fields' => $fields === [] ? new \stdClass : $fields,
        ]];
    }

    /**
     * An answer that asks for a reauthentication.
     *
     * @return array<string, mixed>
     */
    protected static function reauthenticationNeeded(): array
    {
        return self::refusal('reauthenticationNeeded', 'This needs you to prove it is you again.');
    }

    /** The id of the reauthentication the API begins. */
    protected const string REAUTHENTICATION_ID = 'FreshProofRequestId001';

    /**
     * Script the API's answer to beginning a reauthentication for the dialog, and to giving it.
     */
    protected function reauthenticationAddressAnswered(): void
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, [
            'id' => self::REAUTHENTICATION_ID,
            'etag' => '"r3f8b55518e0bd8f4ad1bf1e57d5de2fc"',
            'action' => 'Change a plugin.',
            'records' => [],
            'ways' => ['authenticatorCode', 'recoveryCode'],
            'passwordInUse' => false,
            'passkeyOptions' => null,
            'elsewhere' => false,
            'expiresAt' => self::at('+10 minutes'),
        ]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION_ID.'/answers', 204);
    }

    /**
     * The state of the dialog drawn last, which its answer carries: the dialog kept for the page a form
     * goes back to, or, for a page drawn under its dialog in the same request, the newest kept.
     */
    protected function askedState(): string
    {
        $dialog = session(Reauthentications::DIALOG_KEY);
        $waiting = session(Reauthentications::SESSION_KEY);
        $state = is_array($dialog) ? ($dialog['state'] ?? null) : (is_array($waiting) ? array_key_last($waiting) : null);
        self::assertIsString($state, 'A dialog was drawn.');

        return $state;
    }

    /**
     * Answer, with a code, the dialog drawn over a page that only reads: the reauthentication is given at `/confirm`.
     *
     * @return TestResponse<Response> The answer, which leads back to the page.
     */
    protected function confirmThePage(): TestResponse
    {
        return $this->post(Reauthentications::PAGE_ANSWER_PATH, [Reauthentications::STATE_FIELD => $this->askedState(), Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);
    }

    /**
     * Answer the dialog drawn last with a code, at the form's own address: the reauthentication is given and the
     * form sent again in that one request.
     *
     * @param  string  $method  The form's method.
     * @param  string  $action  The form's address.
     * @return TestResponse<Response> The answer to the dialog's answer, which sent the form.
     */
    protected function sendAgainAfterTheReauthentication(string $method, string $action): TestResponse
    {
        return $this->call($method, $action, [Reauthentications::STATE_FIELD => $this->askedState(), Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);
    }

    /**
     * The page keeps the frontend's rules: nothing inline, no style, every form that sends a change
     * carries the forgery token, and the developer's message is nowhere.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    protected static function assertAnAdminPage(TestResponse $response): void
    {
        $html = (string) $response->getContent();
        self::assertStringContainsString('data-testid="adminNavigation"', $html);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        self::assertStringNotContainsString('A message for the developer', $html);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        preg_match_all('#<form\b[^>]*method="post"[^>]*>(.*?)</form>#is', $html, $forms);
        foreach ($forms[1] as $form) {
            self::assertStringContainsString('name="_token"', $form, 'Every form that sends a change carries the forgery token.');
        }
    }

    /**
     * The menu offers an entry as a link, or does not: an entry the person lacks the permission for is
     * drawn disabled, with no link.
     *
     * @param  TestResponse<Response>  $response  An admin page.
     * @param  string  $label  The entry's words.
     * @param  bool  $offered  Whether it should be a link.
     */
    protected static function assertMenuOffers(TestResponse $response, string $label, bool $offered): void
    {
        $found = preg_match('#<a class="nav-link"[^>]*><span class="nav-link-title">'.preg_quote($label, '#').'</span>#', (string) $response->getContent()) === 1;
        self::assertSame($offered, $found, $offered ? "The menu offers {$label}." : "The menu does not offer {$label}.");
    }

    /**
     * The one call made to an operation.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}
     */
    protected function onlyCallTo(string $method, string $path): array
    {
        $calls = $this->api->callsTo($method, $path);
        self::assertCount(1, $calls, "One call to {$method} {$path}.");

        return $calls[0];
    }
}
