<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\AddressVoucher;
use App\Enums\CredentialKind;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Support\Audit\Actor;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Tests\Support\FirstParty\MarkedFrontend;

/**
 * `mh oneoff people-through-key` (docs/design.md SEC-29, SEC-19): everyone who signed in or set a
 * password through one frontend's key since a moment, found in the audit trail by the key that vouched,
 * for the written response to a frontend's host that was read. A person who signed in through another
 * frontend, or only before the moment, is not listed; a key not on file and a moment that does not read
 * are refused; and the command writes nothing.
 */
final class PeopleThroughKeyTest extends FrontendSignInTestCase
{
    public function test_everyone_who_signed_in_or_set_a_password_through_the_key_since_the_moment_is_listed(): void
    {
        $before = $this->signedIn()['person'];
        $this->travel(5)->minutes();
        $since = now()->utc()->toIso8601ZuluString();
        $this->travel(1)->minutes();
        $signedIn = $this->signedIn()['person'];
        $setPassword = $this->people->withSignIn();
        $this->setPasswordThrough($this->frontend, $setPassword);
        [$other] = $this->newFrontend();
        $elsewhere = $this->people->withSignIn();
        $this->setPasswordThrough($other, $elsewhere);
        $entries = DB::table('audit_entries')->count();

        [$exit, $output] = $this->runCommand('mh:oneoff:people-through-key', ['integrationKeyId' => $this->frontend->key->public_id, 'since' => $since]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('2 people used the key '.$this->frontend->key->short_code, $output);
        $this->assertMatchesRegularExpression('/'.$signedIn->public_id.'\s*\|\s*signed in\s*\|/', $output);
        $this->assertMatchesRegularExpression('/'.$setPassword->public_id.'\s*\|\s*set a password\s*\|/', $output);
        $this->assertStringNotContainsString($before->public_id, $output, 'Before the moment is not looked at.');
        $this->assertStringNotContainsString($elsewhere->public_id, $output, 'Another frontend\'s key vouched for that one.');
        $this->assertSame($entries, DB::table('audit_entries')->count(), 'It reads and writes nothing.');
    }

    public function test_a_key_not_on_file_and_a_moment_that_does_not_read_are_refused(): void
    {
        [$noKey, $refusedKey] = $this->runCommand('mh:oneoff:people-through-key', ['integrationKeyId' => 'notAKeyOnFile', 'since' => now()->toIso8601ZuluString()]);
        [$noMoment, $refusedMoment] = $this->runCommand('mh:oneoff:people-through-key', ['integrationKeyId' => $this->frontend->key->public_id, 'since' => 'not a moment']);

        $this->assertSame([1, 1], [$noKey, $noMoment], $refusedKey.$refusedMoment);
        $this->assertStringContainsString('No integration key on file has the id notAKeyOnFile.', $refusedKey);
        $this->assertStringContainsString('since is a moment in ISO 8601', $refusedMoment);
    }

    /**
     * Set a person's password as a call through a frontend does: the system's doing, vouched for by the
     * frontend's key.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     * @param  Person  $person  The person.
     */
    private function setPasswordThrough(MarkedFrontend $frontend, Person $person): void
    {
        $actor = new Actor(
            origin: ActorOrigin::Request,
            kind: ActorKind::System,
            credentialKind: CredentialKind::None,
            requestId: $this->app->make(PublicIdGenerator::class)->next()->value,
            cause: 'frontendSignIn',
            statedAddress: $this->browserAddress,
            connectionAddress: '203.0.113.9',
            addressVouchedBy: AddressVoucher::FrontendKey,
            vouchingIntegrationKeyId: $frontend->key->public_id,
        );
        $this->app->make(ActorContext::class)->actingAs($actor, fn (): mixed => $this->app->make(Passwords::class)->set($person, 'a new password of the sample kind'));
    }
}
