<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\ApiTransport;
use App\ApiClient\PermissionKey;
use App\Contracts\RandomSource;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\FixedRandomSource;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * The base of the admin screens' tests: the frontend whole, through its kernel, with the API transport faked by the
 * answers the contract describes ({@see A}), and a person signed in who holds the permissions a test names.
 *
 * The menu asks the API what the person may do on every page, and the clock of the pages is the organization's, so both
 * are scripted here; the calendar the member's pages draw has nothing on it unless a test scripts its own.
 */
abstract class AdminScreenTestCase extends TestCase
{
    /** The name the account menu shows for the signed-in person, as readPerson answers it. */
    public const string ACCOUNT_NAME = 'Account Holder';

    /** The version tag the contract's samples give a record (Tests\Support\Admin\ContractAnswers), which a form drawn from one sends back. */
    protected const string SAMPLE_TAG = '"rbe701ba0d5e06b83a2dac5f435fad6dd"';

    /** The server's words for a save over a version changed since it was opened (`changedSinceRead`). */
    protected const string CHANGED_SINCE = 'Someone changed this since you opened it. Open it again and make your change there.';

    /** The sign-in address the account menu shows for the signed-in person. */
    public const string ACCOUNT_ADDRESS = 'account.holder@example.org';

    /** The signed-in person's id. */
    protected string $personId;

    /** The signed-in person's sign-in session. */
    protected string $signInSessionId;

    /** The fake transport every call of the request goes to. */
    protected RoutedApiTransport $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new RoutedApiTransport;
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->app->instance(ApiTransport::class, $this->api);
        // Every random value a page makes is known: a dialog's state drawn at random could hold, by chance,
        // a value a test asserts the dialog does not hold.
        $this->app->instance(RandomSource::class, new FixedRandomSource);
        $this->personId = A::id('signedIn');
        $this->signInSessionId = A::id('thisBrowser');
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::ownRecord($this->personId));
        // Every portal page reads the person's open payment cases for its banner: none, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/recoveryCases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([]));
        // Every person keeps saved views of what they may open, so a list or a report reads them.
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([]));
        // A list's Export asks the catalogue of the reports the person may run; refused, it is drawn as the
        // permission to run reports alone says, so a test of what Export offers scripts the catalogue itself.
        $this->api->fallback('GET', '/api/v1/reports', 403, A::refusal('permissionMissing', 'You may not list the reports.', permission: 'reports.report.view'));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areaBusyTimes', 200, A::list([]));
        // How public checkout stands, which a paying form reads to draw the check it asks: open, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/checkoutState', 200, ['etag' => '"r9f15c8fa3597f5980383226fbabd486a"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
        // The ways to pay a paying form reads for what it pays: one plugin, which draws no choice, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"r9a9e6c2f9002b4f02065281e92d972f2"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => true]], 'nextCursor' => null, 'previousCursor' => null]);
        // The visitor's home reads the mailing lists that take a sign-up for its card.
        $this->api->fallback('GET', '/api/v1/mailingLists', 200, A::list([]));
        // Both homes read the announcements for their card: none, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/announcements', 200, A::list([]));
        // A paying page's donation line reads the donation items offered: none, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([]));
        // A program's form offers the organization's own fields its instructors can be let edit: none, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/profileFields', 200, A::list([]));
        // A role's form offers the certifications in use as what the role needs: none, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        // The forms that give and change a role offer the programs a holding can be limited to: none, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        // A program's and a certification's Edit offer the documents they may carry: none, unless a test says otherwise.
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
    }

    /**
     * The signed-in person's own record as readPerson answers it, which the admin layout's account menu
     * shows: a test that scripts its own answer for the record is answered that first.
     *
     * @param  string  $id  The person's id.
     * @return array<string, mixed>
     */
    public static function ownRecord(string $id): array
    {
        return ['id' => $id, 'etag' => '"raf078cdb7c6ce6961184290e33597375"', 'displayName' => self::ACCOUNT_NAME, 'signInAddress' => self::ACCOUNT_ADDRESS];
    }

    /**
     * Sign a person in who holds the permissions given, as the API answers them.
     *
     * @param  list<string>  $permissions  The permission keys the API says they hold.
     * @param  string  $timeZone  The organization's time zone.
     * @param  string  $name  Their name, as the read of who is calling answers it.
     * @param  ?string  $signInAddress  The address they sign in with, as the same read answers it.
     */
    protected function signInHolding(array $permissions, string $timeZone = 'UTC', string $name = self::ACCOUNT_NAME, ?string $signInAddress = self::ACCOUNT_ADDRESS): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->signInSessionId, $permissions, $name, $signInAddress));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization($timeZone));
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
            $this->api->fallback('GET', $path, $status, $body);
        }
    }

    /**
     * Assert that a page keeps the rules of every page: a status, no style attribute, no style element,
     * no inline script, and nothing kept along the way.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  int  $status  The status it should have.
     */
    protected static function assertAdminPage(TestResponse $response, int $status = 200): void
    {
        $response->assertStatus($status);
        $response->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $response->getContent();
        self::assertStringContainsString('data-testid="adminNavigation"', $html);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        preg_match_all('/<form\b[^>]*method="post"[^>]*>(.*?)<\/form>/is', $html, $forms);
        foreach ($forms[1] as $form) {
            self::assertStringContainsString('name="_token"', $form, 'Every form carries the forgery token.');
        }
    }

    /**
     * Assert that a page draws every control a person lacks the permission for, disabled, in place of
     * leaving it out (`codingStandards.md`, Pages). The page is drawn twice, from answers the test
     * scripts afresh before each: for a person who holds every permission there is, then for one who
     * holds the page's view permissions alone. Each drawing makes its controllers afresh, since a route
     * keeps the controller it made, and with it what the first drawing's person may do. Each control the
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
            $this->api->forgetResponses();
            $this->app->forgetScopedInstances();
            foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            $this->signInHolding(array_map(static fn (PermissionKey $key): string => $key->value, $permissions));
            $script();
            $pages[] = (string) $this->get($url)->assertOk()->getContent();
        }

        self::assertSame([], self::controlsLeftOut($pages[0], $pages[1], $leftOutWithTheirRecord), 'Each of these is left out for want of a permission, where it should be drawn disabled.');
    }

    /**
     * The controls a page drawn for a person who holds every permission names by their `data-testid`,
     * which the page drawn for a person who holds fewer has no element of.
     *
     * @param  string  $everything  The page drawn for a person who holds every permission.
     * @param  string  $fewer  The same page drawn for a person who holds fewer.
     * @param  list<string>  $leftOutWithTheirRecord  The `data-testid`s that may be missing, since their record or field is not shown.
     * @return list<string> The `data-testid`s left out, once each, in the order the first page draws them.
     */
    public static function controlsLeftOut(string $everything, string $fewer, array $leftOutWithTheirRecord = []): array
    {
        $drawn = [];
        foreach (HTMLDocument::createFromString($everything, LIBXML_NOERROR)->querySelectorAll('a[data-testid], button[data-testid], input[data-testid], select[data-testid], textarea[data-testid], summary[data-testid], form[data-testid]') as $control) {
            $drawn[] = (string) $control->getAttribute('data-testid');
        }
        $kept = [];
        foreach (HTMLDocument::createFromString($fewer, LIBXML_NOERROR)->querySelectorAll('[data-testid]') as $element) {
            $kept[(string) $element->getAttribute('data-testid')] = true;
        }

        return array_values(array_unique(array_filter(
            $drawn,
            static fn (string $testid): bool => ! isset($kept[$testid]) && ! in_array($testid, $leftOutWithTheirRecord, true),
        )));
    }

    /**
     * Assert that the menu offers an entry.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $label  What the entry says.
     */
    protected static function assertMenuOffers(TestResponse $response, string $label): void
    {
        $response->assertSee('<span class="nav-link-title">'.$label.'</span>', false);
    }

    /**
     * Assert that the menu draws an entry disabled, for a person who lacks the permission for its page
     * (`docs/reference/frontend.md`, Controls a person may not use): its words in a `span` marked `aria-disabled`, with the kit's
     * sentence as its title, and no link of it.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $label  What the entry says.
     */
    protected static function assertMenuDisables(TestResponse $response, string $label): void
    {
        $document = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $disabled = false;
        foreach ($document->querySelectorAll('.nav-link-title') as $title) {
            if ($title->textContent !== $label) {
                continue;
            }
            self::assertNull($title->closest('a'), 'The menu draws no link of '.$label.'.');
            $entry = $title->closest('span[aria-disabled="true"]');
            $disabled = $disabled || ($entry !== null && $entry->getAttribute('title') === NoPermission::WORDS);
        }
        self::assertTrue($disabled, 'The menu draws '.$label.' disabled, saying the person does not have permission for it.');
    }

    /**
     * Assert that a page draws a control disabled for want of a permission, as `<x-permitted-action>`
     * draws it (`docs/reference/frontend.md`, Controls a person may not use): every element of its `data-testid` is a button that
     * cannot be pressed, with the kit's sentence as its title, so no working control of it is drawn.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $testid  The control's `data-testid`.
     */
    protected static function assertControlDisabled(TestResponse $response, string $testid): void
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
     * Assert where the admin menu draws an entry: under a group's heading, or with no heading.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $label  What the entry says.
     * @param  ?string  $group  The group's heading, or null for an entry drawn with no heading.
     */
    public static function assertMenuEntryIn(TestResponse $response, string $label, ?string $group): void
    {
        $entry = null;
        foreach (self::adminMenu($response)->querySelectorAll('.nav-link-title') as $title) {
            if ($title->textContent === $label) {
                $entry = $title;
            }
        }
        self::assertNotNull($entry, 'The admin menu offers '.$label.'.');
        $details = $entry->closest('details.mh-menu__group');
        self::assertSame($group, $details?->querySelector('.mh-menu__heading')?->textContent, $label.' stands '.($group === null ? 'with no heading' : 'in '.$group).'.');
    }

    /**
     * Assert whether the admin menu draws a group under its heading, and whether open.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $group  The group's heading.
     * @param  ?bool  $open  Whether it is open; null to assert that the group is not drawn under a heading.
     */
    public static function assertMenuGroup(TestResponse $response, string $group, ?bool $open): void
    {
        $found = null;
        foreach (self::adminMenu($response)->querySelectorAll('details.mh-menu__group') as $details) {
            if ($details->querySelector('.mh-menu__heading')?->textContent === $group) {
                $found = $details;
            }
        }
        if ($open === null) {
            self::assertNull($found, 'The group '.$group.' is not drawn under a heading.');

            return;
        }
        self::assertNotNull($found, 'The group '.$group.' is drawn.');
        self::assertSame($open, $found->hasAttribute('open'), 'The group '.$group.' is '.($open ? 'open' : 'closed').'.');
    }

    /**
     * The admin menu of a page, read as the browser reads it.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    private static function adminMenu(TestResponse $response): Element
    {
        $document = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        $menu = $document->querySelector('[data-testid="adminNavigation"]');
        self::assertNotNull($menu, 'The page draws the admin menu.');

        return $menu;
    }

    /**
     * Assert that an action came back to its form with the API's refusal, and that the form, opened
     * again, shows it in the API's words and marks the field at fault.
     *
     * @param  TestResponse<Response>  $response  The action's answer.
     * @param  string  $form  The form's address.
     * @param  string  $message  The API's sentence.
     * @param  ?string  $field  The field at fault, by its input's id, or null for none.
     */
    protected function assertBackWithRefusal(TestResponse $response, string $form, string $message, ?string $field = null): void
    {
        $response->assertRedirect($form);
        $response->assertSessionHas(AdminFeedback::REFUSAL);
        $page = $this->get($form);
        $page->assertSee('data-testid="refusal"', false)->assertSee($message);
        $page->assertDontSee('A developer\'s message the page never shows.');
        if ($field !== null) {
            $this->assertMatchesRegularExpression('/<(input|select|textarea)[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="'.preg_quote($field, '/').'"/', (string) $page->getContent());
        }
    }

    /**
     * Answer an action with the API's demand for a reauthentication and then with its success, send the form
     * once, see the browser go back to the form's page with the dialog kept for it, and answer the dialog
     * once with a code: the reauthentication is given and the form sent a second time, as it was typed, in that one
     * request, and its answer is what the test then reads.
     *
     * @param  string  $method  The action's HTTP method at the API.
     * @param  string  $apiPath  The action's path at the API.
     * @param  int  $status  The success's status.
     * @param  array<array-key, mixed>|null  $success  The success's body.
     * @param  string  $from  The form's address on the frontend.
     * @param  string  $formMethod  The form's method on the frontend.
     * @param  string  $action  The form's address it is sent to.
     * @param  array<string, mixed>  $input  What the form sends.
     * @param  string  $operationId  The operation the reauthentication must be begun for.
     * @param  array<string, string>  $pathParameters  The record it must name.
     * @return TestResponse<Response> The answer to the dialog's answer, which sent the form.
     */
    protected function sendThroughReauthentication(string $method, string $apiPath, int $status, ?array $success, string $from, string $formMethod, string $action, array $input, string $operationId, array $pathParameters): TestResponse
    {
        $this->api->respond($method, $apiPath, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond($method, $apiPath, $status, $success);
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $first = $this->from($from)->call($formMethod, $action, $input);

        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $begun);
        $this->assertSame(['operationId' => $operationId, 'pathParameters' => $pathParameters], $begun[0]['body']);
        $first->assertRedirect($from);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'The form\'s page draws the dialog.');
        $this->assertSame($action, $dialog['sendTo'], 'The dialog\'s answer goes to the form\'s own address.');
        $this->assertSame($formMethod, $dialog['method']);
        $this->assertSame(A::REAUTHENTICATION_ACTION, $dialog['action'], 'The dialog says in the server\'s words what is about to be done.');
        $state = $dialog['state'];
        $this->assertIsString($state);
        // The state is random bytes in base64, which may hold any short value by chance, and no typed text.
        $shown = (string) json_encode(array_diff_key($dialog, ['state' => true]));
        foreach ($input as $typed) {
            if (is_string($typed) && $typed !== '') {
                $this->assertStringNotContainsString($typed, $shown, 'What was typed is never in the dialog.');
            }
        }

        $again = $this->from($from)->call($formMethod, $action, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $given = $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers');
        $this->assertCount(1, $given, 'The reauthentication is given once.');
        $this->assertSame(['way' => 'authenticatorCode', 'answer' => '123456'], $given[0]['body']);
        $sent = $this->api->callsTo($method, $apiPath);
        $this->assertCount(2, $sent);
        $this->assertEquals($sent[0]['body'], $sent[1]['body'], 'The form is sent again as it was typed, on the one press of Confirm.');
        $this->assertNull(session(Reauthentications::SESSION_KEY.'.'.$state), 'A waiting form is sent once.');

        return $again;
    }
}
