<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\PanelChoices;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Purchases\PurchaseSessions;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Contracts\Session\Session;
use Tests\TestCase;

/**
 * A sign-in keeps none of what this browser kept for whoever started it (docs/design.md SEC-19): a seat a
 * visitor held, a joining, or a checkout, so the member who signs in after them never pays it; nor the
 * discount code and donation another person chose on a session's panel.
 */
final class SignInForgetsWhatWasKeptTest extends TestCase
{
    public function test_signing_in_forgets_the_seats_joinings_and_checkouts_the_browser_kept(): void
    {
        $session = $this->app->make(Session::class);
        $session->put(HeldPurchases::SESSION, ['eventxxxxxxxxxxxxxxxxx' => ['id' => 'visitorsPurchase', 'etag' => '"reec309ce815cb0044bd1077ba4e97f39"']]);
        $session->put(PurchaseSessions::SESSION, ['joiningxxxxxxxxxxxxxxx' => ['id' => 'joiningxxxxxxxxxxxxxxx', 'etag' => '"r6c43ff9a1ec827c03f6af46ca9ada4de"']]);
        $session->put(CheckoutSessions::SESSION, ['checkoutxxxxxxxxxxxxxx' => ['id' => 'checkoutxxxxxxxxxxxxxx', 'etag' => '"r68b29a36984737d54c8e2496ce04f6ee"']]);
        $session->put('portal.somethingElse', 'kept');

        $this->app->make(SessionSignInStore::class)->signIn(new TokenGrant('access', 'refresh', time() + 600));

        foreach ([HeldPurchases::SESSION, PurchaseSessions::SESSION, CheckoutSessions::SESSION] as $key) {
            $this->assertFalse($session->has($key), "A sign-in forgets {$key}.");
        }
        $this->assertSame('kept', $session->get('portal.somethingElse'), 'What is not kept for whoever started it stays.');
        $this->assertSame('access', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
    }

    public function test_signing_in_over_another_persons_panel_choices_starts_with_none(): void
    {
        $session = $this->app->make(Session::class);
        $sessionId = 'eventxxxxxxxxxxxxxxxxx';
        $choices = new PanelChoices($session);
        $choices->keepCode($sessionId, 'SAMPLE-SPRING');
        $choices->keepDonation($sessionId, 'pricexxxxxxxxxxxxxxxxx', 1250, 'USD');

        $this->app->make(SessionSignInStore::class)->signIn(new TokenGrant('access', 'refresh', time() + 600));

        $this->assertFalse($session->has(PanelChoices::SESSION), 'A sign-in forgets the choices made on sessions\' panels.');
        $this->assertNull($choices->code($sessionId));
        $this->assertNull($choices->donation($sessionId));
    }
}
