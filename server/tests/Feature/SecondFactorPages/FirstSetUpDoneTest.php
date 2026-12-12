<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\Permissions\SystemAdmins;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FirstParty\MarkedFrontend;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * Where Done leads on the recovery codes of a first set-up that nothing kept leads on from (docs/design.md
 * section 5, OPS-31): to the first-party frontend's home, the earliest registered where there are more,
 * and to the factors page where none is registered; a frontend whose key was revoked or whose client
 * was removed is passed over; a sign-in's kept address still wins, and a later set-up or new codes lead
 * to the factors page.
 */
final class FirstSetUpDoneTest extends SecondFactorPagesTestCase
{
    public function test_done_after_a_first_set_up_from_the_one_time_link_leads_to_the_frontends_home(): void
    {
        $confirmed = $this->firstSetUpFromTheOneTimeLink();

        $origin = null;
        $done = $this->doneAmong($confirmed, function () use (&$origin): void {
            $origin = $this->frontend()->origin;
        });

        $this->assertSame($origin.'/', $done);
    }

    public function test_done_leads_to_the_factors_page_where_no_frontend_is_registered(): void
    {
        $confirmed = $this->firstSetUpFromTheOneTimeLink();

        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $this->doneAmong($confirmed, static function (): void {}));
    }

    public function test_done_leads_to_the_earliest_registered_of_two_frontends(): void
    {
        $confirmed = $this->firstSetUpFromTheOneTimeLink();

        $earliest = null;
        $done = $this->doneAmong($confirmed, function () use (&$earliest): void {
            $earliest = $this->frontend()->origin;
            $this->travel(5)->seconds();
            $this->frontend();
        });

        $this->assertSame($earliest.'/', $done);
    }

    public function test_a_frontend_whose_key_was_revoked_is_not_the_frontend(): void
    {
        $confirmed = $this->firstSetUpFromTheOneTimeLink();

        $live = null;
        $done = $this->doneAmong($confirmed, function () use (&$live): void {
            $this->app->make(IntegrationKeyService::class)->revoke($this->frontend()->key);
            $this->travel(5)->seconds();
            $live = $this->frontend()->origin;
        });

        $this->assertSame($live.'/', $done);
    }

    public function test_a_removed_client_is_not_the_frontend(): void
    {
        $confirmed = $this->firstSetUpFromTheOneTimeLink();

        $live = null;
        $done = $this->doneAmong($confirmed, function () use (&$live): void {
            $this->app->make(ClientService::class)->remove($this->frontend()->client);
            $this->travel(5)->seconds();
            $live = $this->frontend()->origin;
        });

        $this->assertSame($live.'/', $done);
    }

    public function test_the_address_a_sign_in_kept_still_wins_over_the_frontends_home(): void
    {
        $admin = $this->people->withSignIn();
        $this->givePassword($admin);
        $this->app->make(SystemAdmins::class)->grant($admin);
        $client = $this->callers->client();
        $this->browse('GET', '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-of-the-sample-client-'.Str::random(8),
            'scope' => 'everything',
        ]));
        $this->signInWithPassword($this->addressOf($admin));
        $confirmed = $this->authenticatorConfirmed();

        $done = $this->doneAmong($confirmed, function (): void {
            $this->frontend();
        });

        $this->assertSame('/oauth/authorize', parse_url($done, PHP_URL_PATH));
    }

    public function test_a_later_set_up_leads_to_the_factors_page(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]);
        $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);
        $confirmed = $this->authenticatorConfirmed();

        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $this->doneAmong($confirmed, function (): void {
            $this->frontend();
        }));
    }

    public function test_new_recovery_codes_lead_to_the_factors_page(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);
        $made = $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $this->assertSame(SecondFactorPagesAddresses::RECOVERY_CODES, $this->pathOf($made));

        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $this->doneAmong($made, function (): void {
            $this->frontend();
        }));
    }

    /**
     * Where Done leads on the recovery codes page a confirmed set-up sent the browser to, in a world where
     * the only first-party frontends are the ones a test registers. The run's other tests share this
     * database and keep their marked keys, so every one is revoked inside a transaction that is rolled
     * back once the page is drawn; the set-up itself ran outside it, as the pages run.
     *
     * @param  TestResponse<Response>  $confirmed  The answer that sent the browser to the recovery codes.
     * @param  \Closure(): void  $frontends  Registers the test's frontends.
     */
    private function doneAmong(TestResponse $confirmed, \Closure $frontends): string
    {
        $keys = $this->app->make(IntegrationKeyService::class);
        DB::beginTransaction();
        try {
            foreach ($keys->liveFrontendKeys() as $key) {
                if ($key->client_id !== null) {
                    $keys->revoke($key);
                }
            }
            $frontends();
            $page = (string) $this->follow($confirmed)->getContent();
        } finally {
            DB::rollBack();
        }
        $this->assertSame(1, preg_match('#<a href="([^"]+)">Done</a>#', $page, $done));

        return html_entity_decode($done[1] ?? '', ENT_QUOTES | ENT_HTML5);
    }

    /**
     * A first-party frontend registered now: its client, its marked key and its origin.
     */
    private function frontend(): MarkedFrontend
    {
        return $this->app->make(MarkedFrontends::class)->make();
    }

    /**
     * A new system admin opens the one-time link `mh admin add` printed, sets a password and confirms an
     * authenticator app: the answer that sends them to their recovery codes.
     *
     * @return TestResponse<Response>
     */
    private function firstSetUpFromTheOneTimeLink(): TestResponse
    {
        $address = 'admin-'.Str::lower(Str::random(10)).'@example.org';
        [$exitCode, $output] = $this->runCommand('mh:admin:add', ['address' => $address, '--name' => 'Sample Admin', '--for' => $this->people->person()->public_id]);
        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(1, preg_match('#https://\S+/signIn/links?\?secret=([A-Za-z0-9_-]{43})#', $output, $printed), $output);
        $this->follow($this->browse('GET', '/signIn/links?secret='.($printed[1] ?? '')));
        $led = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);
        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $this->pathOf($led));

        return $this->authenticatorConfirmed();
    }

    /**
     * Begin an authenticator app's set-up and confirm its first code: the answer that sends the browser to
     * the recovery codes.
     *
     * @return TestResponse<Response>
     */
    private function authenticatorConfirmed(): TestResponse
    {
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $page->getContent(), $shown));
        $secret = str_replace(' ', '', ($shown[1] ?? ''));
        $confirmed = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($secret)]);
        $this->assertSame(SecondFactorPagesAddresses::RECOVERY_CODES, $this->pathOf($confirmed));

        return $confirmed;
    }
}
