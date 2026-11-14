<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\PendingSignIn;
use App\Support\SignIn\TokenGrant;
use Illuminate\Events\Dispatcher;
use Illuminate\Log\Context\Repository;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

final class SessionSignInStoreTest extends TestCase
{
    private Store $session;

    private Repository $context;

    public function test_a_started_sign_in_is_taken_once(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $pending = new PendingSignIn('verifier', 'state', '/portal');

        $store->keepPending($pending);

        $this->assertEquals($pending, $store->takePending());
        $this->assertNull($store->takePending());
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
        $store->keepPending(new PendingSignIn('verifier', 'state', '/'));
        $id = $this->session->getId();

        $store->signOut();

        $this->assertNull($store->grant());
        $this->assertNull($store->takePending());
        $this->assertNotSame($id, $this->session->getId());
    }

    public function test_a_stored_value_that_is_not_an_array_is_no_sign_in(): void
    {
        $store = new SessionSignInStore($this->session, $this->context);
        $this->session->put(SessionSignInStore::GRANT, 'text');
        $this->session->put(SessionSignInStore::PENDING, null);

        $this->assertNull($store->grant());
        $this->assertNull($store->takePending());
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

    #[\Override]
    protected function setUp(): void
    {
        $this->context = new Repository(new Dispatcher);
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->session->start();
    }
}
