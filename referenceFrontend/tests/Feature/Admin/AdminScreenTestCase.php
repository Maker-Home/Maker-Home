<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\ApiTransport;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FreshProofs;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * The base of the admin screens' tests: the frontend whole, through its kernel, with the API transport
 * faked by the answers the designed contract describes ({@see A}), and a person signed in who holds the
 * permissions a test names. The menu asks the API what the person may do on every page, and the clock of
 * the pages is the organization's, so both are scripted here.
 */
abstract class AdminScreenTestCase extends TestCase
{
    /** The signed-in person's id. */
    protected string $personId;

    /** The signed-in person's sign-in session. */
    protected string $sessionId;

    /** The fake transport every call of the request goes to. */
    protected RoutedApiTransport $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new RoutedApiTransport;
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->app->instance(ApiTransport::class, $this->api);
        $this->personId = A::id('signedIn');
        $this->sessionId = A::id('thisBrowser');
    }

    /**
     * Sign a person in who holds the permissions given, as the API answers them.
     *
     * @param  list<string>  $permissions  The permission keys the API says they hold.
     * @param  string  $timeZone  The organization's time zone.
     */
    protected function signInHolding(array $permissions, string $timeZone = 'UTC'): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->sessionId));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list(array_map(A::personPermission(...), $permissions)));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization($timeZone));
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
     * Assert that the menu does not offer an entry.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $label  What the entry would say.
     */
    protected static function assertMenuLacks(TestResponse $response, string $label): void
    {
        $response->assertDontSee('<span class="nav-link-title">'.$label.'</span>', false);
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
        $response->assertSessionHas(AdminAnswers::REFUSAL);
        $page = $this->get($form);
        $page->assertSee('data-testid="refusal"', false)->assertSee($message);
        $page->assertDontSee('A developer\'s message the page never shows.');
        if ($field !== null) {
            $this->assertMatchesRegularExpression('/<(input|select|textarea)[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="'.preg_quote($field, '/').'"/', (string) $page->getContent());
        }
    }

    /**
     * Answer an action with the API's demand for a fresh proof and then with its success, send the form
     * once, follow the browser to the frontend's page that links to the proof page, come back from it, and
     * press Finish: the form is sent a second
     * time, as it was typed, and that answer is what the test then reads.
     *
     * @param  string  $method  The action's HTTP method at the API.
     * @param  string  $apiPath  The action's path at the API.
     * @param  int  $status  The success's status.
     * @param  array<array-key, mixed>|null  $success  The success's body.
     * @param  string  $from  The form's address on the frontend.
     * @param  string  $formMethod  The form's method on the frontend.
     * @param  string  $action  The form's address it is sent to.
     * @param  array<string, mixed>  $input  What the form sends.
     * @param  string  $operationId  The operation the proof must be asked for.
     * @param  array<string, string>  $pathParameters  The record it must name.
     * @return TestResponse<Response> The answer to the second sending.
     */
    protected function sendThroughFreshProof(string $method, string $apiPath, int $status, ?array $success, string $from, string $formMethod, string $action, array $input, string $operationId, array $pathParameters): TestResponse
    {
        $this->api->answer($method, $apiPath, 403, A::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer($method, $apiPath, $status, $success);
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, A::freshProofRequest('https://server.mh.test/signIn/freshProof/theProof'));

        $first = $this->from($from)->call($formMethod, $action, $input);

        $asked = $this->api->callsTo('POST', '/api/v1/freshProofRequests');
        $this->assertCount(1, $asked);
        $body = $asked[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame($operationId, $body['operationId']);
        $this->assertSame($pathParameters, $body['pathParameters']);
        $this->assertSame('http://localhost/freshProof/return', $body['returnAddress']);
        $this->assertIsString($body['state']);
        $first->assertRedirect('http://localhost/freshProof/prove?state='.urlencode($body['state']));
        $this->get('/freshProof/prove?state='.urlencode($body['state']))->assertOk()
            ->assertSee('data-testid="giveProof"', false)->assertSee('href="https://server.mh.test/signIn/freshProof/theProof"', false);

        $finish = $this->get('/freshProof/return?state='.urlencode($body['state']));
        $finish->assertOk()->assertSee('data-testid="finishAction"', false)->assertSee('action="'.$action.'"', false);
        $this->assertNull(session(FreshProofs::SESSION_KEY.'.'.$body['state']), 'A waiting form is offered once.');
        $this->get('/freshProof/return?state='.urlencode($body['state']))->assertNotFound();

        $finish->assertSee('name="'.FreshProofs::STATE_FIELD.'" value="'.$body['state'].'"', false);
        foreach ($input as $typed) {
            if (is_string($typed) && $typed !== '') {
                $finish->assertDontSee('value="'.e($typed).'"', false);
            }
        }

        $again = $this->from('/freshProof/return')->call($formMethod, $action, [FreshProofs::STATE_FIELD => $body['state']]);
        $sent = $this->api->callsTo($method, $apiPath);
        $this->assertCount(2, $sent);
        $this->assertEquals($sent[0]['body'], $sent[1]['body'], 'The form is sent again as it was typed.');
        $this->assertEmpty(session(FreshProofs::OFFERED_KEY), 'A form offered again is sent once.');

        return $again;
    }
}
