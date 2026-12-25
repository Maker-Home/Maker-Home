<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Events\Dispatcher;
use Illuminate\Log\Context\Repository;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * The sign-in store in the browser's session: signing in keeps the token under a new session id and a new forgery
 * secret and forgets what was typed before, a renewal replaces the token in place and is in the store before the
 * request ends, and signing out forgets everything under a new id (SEC-21).
 */
final class SessionSignInStoreTest extends TestCase
{
    private Store $session;

    private Repository $context;

    public function test_the_page_to_go_back_to_is_taken_once_under_its_named_key(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);

        $store->keepReturnTo('/portal/badge');

        $this->assertSame('/portal/badge', $this->session->get('signIn.returnTo'));
        $this->assertSame('/portal/badge', $store->takeReturnTo());
        $this->assertNull($store->takeReturnTo());
    }

    public function test_the_page_to_go_on_to_after_a_set_up_is_kept_under_its_named_key_and_lasts_through_the_sign_in(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $store->keepReturnTo('/admin');

        $store->signIn(new TokenGrant('access', 'refresh', time() + 600));
        $store->keepAfterSetUp('/admin/people');

        $this->assertSame('/admin/people', $this->session->get('signIn.afterSetUp'));
        $this->assertSame('/admin', $store->takeReturnTo(), 'A new session id keeps what the session held.');
    }

    public function test_signing_in_keeps_the_token_under_a_new_session_id_and_a_new_forgery_secret(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $id = $this->session->getId();
        $secret = $this->session->token();
        $grant = new TokenGrant('access', 'refresh', time() + 600);

        $store->signIn($grant);

        $this->assertNotSame($id, $this->session->getId());
        $this->assertNotSame($secret, $this->session->token());
        $this->assertEquals($grant, $store->grant());
    }

    public function test_signing_in_forgets_what_was_typed_and_flashed_for_whoever_was_here_before(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $this->session->flash('admin.refusal', ['code' => 'notFound', 'message' => 'Not found.', 'fields' => []]);
        $this->session->flashInput(['name' => 'Typed by the person before']);
        $this->session->ageFlashData();
        $this->session->flash('admin.done', 'Saved.');

        $store->signIn(new TokenGrant('access', 'refresh', time() + 600));

        $this->assertFalse($this->session->has('admin.refusal'));
        $this->assertFalse($this->session->has('admin.done'));
        $this->assertNull($this->session->getOldInput('name'));
        $this->assertSame([], $this->session->get('_flash.new'));
        $this->assertSame([], $this->session->get('_flash.old'));
    }

    public function test_a_renewal_replaces_the_token_in_place(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $store->signIn(new TokenGrant('access', 'refresh', time() + 10));
        $id = $this->session->getId();
        $renewed = new TokenGrant('access2', 'refresh2', time() + 600);

        $store->renew($renewed);

        $this->assertSame($id, $this->session->getId());
        $this->assertEquals($renewed, $store->grant());
    }

    public function test_signing_out_forgets_everything_under_a_new_session_id(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $store->signIn(new TokenGrant('access', 'refresh', time() + 600));
        $store->keepReturnTo('/admin');
        $id = $this->session->getId();

        $store->signOut();

        $this->assertNull($store->grant());
        $this->assertNull($store->takeReturnTo());
        $this->assertNotSame($id, $this->session->getId());
    }

    public function test_a_stored_value_of_another_shape_is_no_sign_in_and_no_page(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $this->session->put(SessionSignInStore::GRANT, 'text');
        $this->session->put(SessionSignInStore::RETURN_TO, ['/admin']);

        $this->assertNull($store->grant());
        $this->assertNull($store->takeReturnTo());
    }

    public function test_a_request_that_held_a_token_has_served_a_signed_in_person_after_the_sign_in_ends(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $this->assertFalse($store->servedSignedIn());
        $store->signIn(new TokenGrant('access', 'refresh', time() + 600));

        $store->signOut();

        $this->assertNull($store->grant());
        $this->assertTrue($store->servedSignedIn());
        $this->assertFalse((new SessionSignInStore($this->session, new Repository(new Dispatcher)))->servedSignedIn(), 'The next request starts without the note.');
    }

    public function test_nobody_is_signed_in_in_a_new_session(): void
    {
        $this->assertNull((new SessionSignInStore($this->session, $this->context))->grant());
    }

    public function test_a_renewal_is_in_the_store_before_the_request_ends_and_the_request_still_has_what_was_flashed_for_it(): void
    {
        $handler = new ArraySessionHandler(10);
        $session = new Store('test', $handler);
        $session->start();
        $session->flash('admin.done', 'Saved.');
        $session->ageFlashData();
        $session->flash('admin.next', 'For the next page.');
        $store = new SessionSignInStore($session, $this->context);

        $store->renew(new TokenGrant('newAccess', 'newRefresh', time() + 600));

        $written = unserialize((string) $handler->read($session->getId()));
        $this->assertIsArray($written);
        $this->assertSame('newRefresh', $written['signIn']['grant']['refreshToken'] ?? null);
        $this->assertArrayNotHasKey('done', $written['admin'] ?? [], 'What was flashed for this request is not kept for the next one.');
        $this->assertSame('For the next page.', $written['admin']['next'] ?? null);
        $this->assertSame('Saved.', $session->get('admin.done'), 'This request still has what was flashed for it.');
        $this->assertSame('For the next page.', $session->get('admin.next'));
        $this->assertSame('newRefresh', $store->grant()?->refreshToken);

        $session->save();
        $next = new Store('test', $handler, $session->getId());
        $next->start();
        $this->assertNull($next->get('admin.done'));
        $this->assertSame('For the next page.', $next->get('admin.next'));
    }

    public function test_a_request_notes_that_it_asked_for_a_renewal_and_another_request_has_not(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $this->assertFalse($store->renewalTriedThisRequest());

        $store->noteRenewalTried();

        $this->assertTrue($store->renewalTriedThisRequest());
        $this->assertFalse((new SessionSignInStore($this->session, new Repository(new Dispatcher)))->renewalTriedThisRequest());
        $this->assertFalse($this->session->has(SessionSignInStore::RENEWAL_TRIED));
    }

    public function test_an_unanswered_renewal_is_kept_for_the_next_request_until_a_renewal_or_a_new_sign_in(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $store->signIn(new TokenGrant('access', 'refresh', time() + 600));

        $store->noteRenewalUnanswered(1000);

        $this->assertSame(1000, (new SessionSignInStore($this->session, new Repository(new Dispatcher)))->renewalUnansweredAt());
        $store->renew(new TokenGrant('access2', 'refresh2', time() + 600));
        $this->assertNull($store->renewalUnansweredAt());
        $store->noteRenewalUnanswered(2000);
        $store->signIn(new TokenGrant('access3', 'refresh3', time() + 600));
        $this->assertNull($store->renewalUnansweredAt());
    }

    public function test_a_sign_in_is_in_the_store_under_its_new_id_before_the_request_ends(): void
    {
        $handler = new ArraySessionHandler(10);
        $session = new Store('test', $handler);
        $session->start();
        $store = new SessionSignInStore($session, $this->context);

        $store->signIn(new TokenGrant('access', 'refresh', time() + 600));

        $written = unserialize((string) $handler->read($session->getId()));
        $this->assertIsArray($written);
        $this->assertSame('refresh', $written['signIn']['grant']['refreshToken'] ?? null, 'The entry under the old id is gone the moment the new one is given, so the new one is written at once.');
    }

    public function test_an_unanswered_renewal_is_in_the_store_before_the_request_ends(): void
    {
        $handler = new ArraySessionHandler(10);
        $session = new Store('test', $handler);
        $session->start();
        $store = new SessionSignInStore($session, $this->context);
        $store->signIn(new TokenGrant('access', 'refresh', time() + 600));

        $store->noteRenewalUnanswered(1000);

        $written = unserialize((string) $handler->read($session->getId()));
        $this->assertIsArray($written);
        $this->assertSame(1000, $written['signIn']['renewalUnansweredAt'] ?? null, 'The rest it gives the token address holds whatever ends the request.');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->context = new Repository(new Dispatcher);
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->session->start();
    }
}
