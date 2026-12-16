<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\SecretFields;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Where a sign-in secret could land in the frontend's session or on a page, and does not (docs/design.md
 * LOG-3, SEC-18, D199): a link's landing address is not kept as the previous address, a field that
 * carries a secret is never flashed back for a form, and a failure on a request that takes one is drawn
 * as the plain error page with debug on. A pager's links carry no such field, nor a card's number.
 */
final class SecretFieldsTest extends TestCase
{
    /** A link's secret, as it would arrive in a landing page's query. */
    private const string LINK_SECRET = 'theLinksSecretWhichIsNeverKept0123456789';

    /** A typed password. */
    private const string PASSWORD = 'aTypedPasswordNeverKept';

    public function test_a_pagers_links_carry_no_field_kept_out_a_cards_number_among_them(): void
    {
        $query = ['search' => 'kept'] + array_fill_keys(SecretFields::KEPT_OUT, 'aValueNeverCarried');
        $this->app->instance('request', Request::create('/admin/aList', 'GET', $query + ['cursor' => 'thisPage']));

        $pager = (string) $this->blade('<x-pager cursor="nextPage" />');

        $this->assertStringContainsString('search=kept', $pager, 'A field of the list is kept.');
        $this->assertStringContainsString('cursor=nextPage', $pager);
        $this->assertContains('cardNumber', SecretFields::KEPT_OUT);
        $this->assertFalse(str_contains($pager, 'aValueNeverCarried'), 'No link carries a secret field, nor a card\'s number.');
    }

    public function test_the_address_of_a_sign_in_links_landing_is_not_kept_in_the_session(): void
    {
        $this->get('/somePage')->assertOk();

        $this->get('/sign-in/link?secret='.self::LINK_SECRET);

        $this->assertStringEndsWith('/somePage', (string) $this->browserSession()->previousUrl());
        $this->assertStringNotContainsString(self::LINK_SECRET, $this->storedEntry());
    }

    public function test_the_address_of_a_reauthentications_links_landing_is_not_kept_in_the_session(): void
    {
        $this->get('/confirm/link?secret='.self::LINK_SECRET);

        $this->assertStringNotContainsString(self::LINK_SECRET, $this->storedEntry());
    }

    public function test_any_address_with_a_secret_in_its_query_is_not_kept(): void
    {
        $this->get('/SignIn/Link?secret='.self::LINK_SECRET);
        $this->get('/somePage?secret='.self::LINK_SECRET);

        $this->assertStringNotContainsString(self::LINK_SECRET, $this->storedEntry());
    }

    public function test_the_address_of_any_other_page_is_kept_as_laravel_keeps_it(): void
    {
        $this->get('/somePage?view=all')->assertOk();

        $this->assertStringEndsWith('/somePage?view=all', (string) $this->browserSession()->previousUrl());
    }

    public function test_a_secret_field_flashed_for_a_form_is_never_kept_and_the_address_is(): void
    {
        $this->post('/aRefusedForm', ['address' => 'a@example.org', 'password' => self::PASSWORD, 'passwordInUse' => self::PASSWORD, 'answer' => self::PASSWORD, 'code' => '123456', 'recoveryCode' => 'abcd-efgh'])
            ->assertRedirect();

        $this->assertSame(['address' => 'a@example.org'], $this->browserSession()->getOldInput());
        $this->assertStringNotContainsString(self::PASSWORD, $this->storedEntry());
    }

    public function test_a_secret_field_is_not_flashed_back_after_a_failed_validation(): void
    {
        $this->post('/aValidatedForm', ['address' => 'a@example.org', 'password' => self::PASSWORD])->assertRedirect();

        $this->assertSame(['address' => 'a@example.org'], $this->browserSession()->getOldInput());
    }

    public function test_a_failure_on_a_sign_in_page_is_drawn_as_the_plain_error_page_with_debug_on(): void
    {
        config(['app.debug' => true]);

        $response = $this->post('/sign-in/a-failing-page', ['address' => 'a@example.org', 'password' => self::PASSWORD]);

        $response->assertStatus(500);
        $response->assertSee('data-testid="errorPage"', false);
        $response->assertDontSee('A failure on a sign-in page.');
        $this->assertStringNotContainsString(self::PASSWORD, (string) $response->getContent());
    }

    public function test_a_failure_on_any_page_sent_a_secret_field_is_drawn_as_the_plain_error_page_with_debug_on(): void
    {
        config(['app.debug' => true]);

        $response = $this->post('/admin/aFailingForm', ['name' => 'A thing', 'answer' => self::PASSWORD]);

        $response->assertStatus(500);
        $response->assertDontSee('A failure on an admin form.');
        $this->assertStringNotContainsString(self::PASSWORD, (string) $response->getContent());
    }

    public function test_a_failure_on_a_page_that_takes_no_secret_is_still_laravels_own_with_debug_on(): void
    {
        config(['app.debug' => true]);

        $response = $this->post('/admin/aFailingForm', ['name' => 'A plain value']);

        $response->assertStatus(500);
        $response->assertSee('A failure on an admin form.');
    }

    public function test_an_http_failure_on_a_sign_in_page_keeps_its_own_page(): void
    {
        $this->get('/sign-in/no-such-page')->assertNotFound();
    }

    public function test_a_session_reviews_a_waiting_lists_and_a_dearer_options_pages_are_link_landings(): void
    {
        foreach (['/session-reviews/Ab12Cd34', '/waitlist/Ab12Cd34', '/option-payment/Ab12Cd34', '/option-payment/Ab12Cd34/open'] as $path) {
            $this->assertTrue(SecretFields::inUrl(Request::create($path)), $path.' sends no referrer and is never kept.');
        }
    }

    public function test_the_fields_are_named_once_and_taken_out_by_name(): void
    {
        $this->assertSame(['address' => 'a@example.org', 'name' => 'A'], SecretFields::without(['address' => 'a@example.org', 'password' => 'x', 'secret' => 'y', 'name' => 'A']));
        $this->assertTrue(SecretFields::inRequest(Request::create('/portal/security/password', 'POST')));
        $this->assertTrue(SecretFields::inRequest(Request::create('/confirm', 'POST')));
        $this->assertTrue(SecretFields::inRequest(Request::create('/admin/people', 'POST', ['passwordInUse' => 'x'])));
        $this->assertFalse(SecretFields::inRequest(Request::create('/admin/people', 'POST', ['name' => 'A'])));
        $this->assertFalse(SecretFields::inRequest(Request::create('/sign-in-somewhere-else', 'GET')));
    }

    /**
     * The browser's session as the frontend holds it.
     */
    private function browserSession(): EncryptedStore
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);

        return $session;
    }

    /**
     * The browser's session's entry as it was written to the session store, decrypted.
     */
    private function storedEntry(): string
    {
        $session = $this->browserSession();
        $entry = $session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId()));
        $this->assertIsString($entry);

        return $entry;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->get('/somePage', static fn (): string => 'a page');
        Route::middleware('web')->post('/aRefusedForm', static function (Request $request): RedirectResponse {
            $request->session()->flash('_old_input', $request->request->all());

            return new RedirectResponse('/somePage');
        });
        Route::middleware('web')->post('/aValidatedForm', static function (Request $request): string {
            $request->validate(['address' => ['required', 'integer']]);

            return 'valid';
        });
        Route::middleware('web')->post('/sign-in/a-failing-page', static fn (): never => throw new \LogicException('A failure on a sign-in page.'));
        Route::middleware('web')->post('/admin/aFailingForm', static fn (): never => throw new \LogicException('A failure on an admin form.'));
    }
}
