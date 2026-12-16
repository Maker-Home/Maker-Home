<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\Catalogue\Permission;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * The operation requestSignInLink (docs/design.md SEC-16, SEC-20, R271): a link is asked for an address
 * typed and answered 202 with no body, not to be stored; the link a worker sends lands on the frontend
 * that asked, at its page for links on its own origin, while that is still a first-party frontend's when
 * it is sent, and else on the frontend on file; an address that is not one, a type that is not
 * one and a field the operation does not declare are refused before anything is pushed; and a key
 * without the mark asks for nothing.
 */
final class RequestSignInLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_sign_in_link_is_asked_answered_as_declared_and_lands_on_the_frontend(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);

        $response = $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn']);

        $response->assertStatus(202);
        $this->assertSame('', $response->getContent());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNull($response->headers->get(FirstPartyCall::HANDLE_HEADER), 'A request that leaves nothing in a new browser\'s session keeps none.');
        $this->assertSame(1, $this->waitingJobs());
        $this->workQueue();
        $sent = $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address);
        $this->assertCount(1, $sent);
        $this->assertStringStartsWith($this->frontend->origin.'/sign-in/link?secret=', (string) ($sent[0]->secrets['link'] ?? ''));
    }

    public function test_a_reset_link_is_asked_by_its_type_and_lands_on_the_frontend(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);

        $this->pass('linkRequests', ['address' => $address, 'type' => 'passwordReset'])->assertStatus(202);
        $this->workQueue();

        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address));
        $sent = $this->notifier->to(SignInPagesNotices::RESET_LINK, $address);
        $this->assertCount(1, $sent);
        $this->assertStringStartsWith($this->frontend->origin.'/sign-in/link?secret=', (string) ($sent[0]->secrets['link'] ?? ''));
    }

    public function test_a_link_whose_frontends_key_is_revoked_before_it_is_sent_lands_on_the_frontend_on_file(): void
    {
        $address = $this->addressOf($this->people->withSignIn());
        $this->pass('linkRequests', ['address' => $address, 'type' => 'passwordReset'])->assertStatus(202);
        $onFile = null;

        // Among the test's frontends alone, every other key revoked, this frontend's among them.
        $link = $this->app->make(OnlyFrontends::class)->among(function () use (&$onFile): void {
            $onFile = $this->frontends->make()->origin;
        }, function () use ($address): string {
            $this->workQueue();

            return (string) ($this->notifier->to(SignInPagesNotices::RESET_LINK, $address)[0]->secrets['link'] ?? '');
        });

        $this->assertStringStartsWith($onFile.'/sign-in/link?secret=', $link);
    }

    public function test_an_address_that_is_not_one_a_type_that_is_not_one_and_an_undeclared_field_are_refused_and_nothing_is_pushed(): void
    {
        $address = $this->addressOf($this->people->withSignIn());

        $this->pass('linkRequests', ['address' => 'not an address', 'type' => 'signIn'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['address']]]);
        $this->pass('linkRequests', ['address' => $address, 'type' => 'setUp'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->pass('linkRequests', ['address' => $address])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn', 'landsAt' => 'https://elsewhere.example.org/signIn/link'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['landsAt']]]);

        $this->assertSame(0, $this->waitingJobs());
    }

    public function test_a_frontends_key_without_the_mark_asks_for_nothing(): void
    {
        $unmarked = $this->app->make(IntegrationKeyService::class)->make('Unmarked', [Permission::SystemCallerAddressState], null, null, $this->people->person()->publicId());
        $address = $this->addressOf($this->people->withSignIn());
        $sessions = DB::table('laravel_sessions')->count();

        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn'], more: [KeyOnlyCallerIdentifier::KEY_HEADER => $unmarked->text->text()])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');

        $this->assertSame(0, $this->waitingJobs());
        $this->assertSame($sessions, DB::table('laravel_sessions')->count());
    }
}
