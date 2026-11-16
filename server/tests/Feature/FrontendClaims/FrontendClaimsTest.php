<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendClaims;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Models\People\Person;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\Passwords;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FrontendSignInLinks\FrontendSignInLinksTestCase;

/**
 * Claiming a record through a first-party frontend (docs/design.md MIG-4, W-72, API-13, SEC-16, SEC-32):
 * opening a claim's link says nothing of the record; claiming sets up the sign-in with the link's
 * address and signs the browser in; the second of two who share an address is refused without learning
 * why and asks for a link to an address of their own, answered the same whatever is on file; and the
 * operations refuse what they do not declare, and keep neither the secret nor the password.
 */
final class FrontendClaimsTest extends FrontendSignInLinksTestCase
{
    /** Where the operations are, under the API. */
    private const string CLAIMS = '/api/v1/frontendClaims/';

    public function test_opening_says_nothing_of_the_record_and_claiming_sets_up_the_sign_in(): void
    {
        $person = $this->people->person();
        $address = $this->onFile($person);
        $secret = self::secretOf($this->app->make(LinkMessages::class)->sendClaim($person, $address)->address);
        $password = 'a first password '.bin2hex(random_bytes(6));

        $opened = $this->claimCall('openedLinks', ['secret' => $secret]);
        $opened->assertStatus(200)->assertExactJson(['minPasswordLength' => 8, 'suggestedPasswordLength' => 15]);
        $this->claimCall('openedLinks', ['secret' => $secret, 'name' => 'x'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $claimed = $this->claimCall('claims', ['password' => $password], $this->handleOf($opened));

        $claimed->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertSame($address, $this->addressOf($person));
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, $password));
        $this->assertCount(1, $this->openSessionsOf($person));
        $kept = implode('', array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), [$opened, $claimed])).json_encode(DB::table('sessions')->get());
        $this->assertStringNotContainsString($secret, $kept);
        $this->assertStringNotContainsString($password, $kept);
        $this->claimCall('openedLinks', ['secret' => $secret])->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
    }

    public function test_the_second_of_two_who_share_an_address_is_refused_and_asks_for_its_own(): void
    {
        $first = $this->people->person();
        $address = $this->onFile($first);
        $second = $this->app->make(PersonRecords::class)->create(new NewPerson(name: 'Second Sample '.Str::random(6), email: $address));
        $messages = $this->app->make(LinkMessages::class);
        $firstSecret = self::secretOf($messages->sendClaim($first, $address)->address);
        $secondSecret = self::secretOf($messages->sendClaim($second, $address)->address);
        $this->claimCall('claims', ['password' => self::PASSWORD], $this->handleOf($this->claimCall('openedLinks', ['secret' => $firstSecret])))->assertStatus(200);

        $handle = $this->handleOf($this->claimCall('openedLinks', ['secret' => $secondSecret]));
        $refused = $this->claimCall('claims', ['password' => self::PASSWORD], $handle);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'claimNeedsOwnAddress');
        $this->assertStringNotContainsString($first->name, (string) $refused->getContent());
        $this->assertNull($this->app->make(SignInAddresses::class)->of($second));
        $taken = $this->claimCall('linkRequests', ['address' => $address], $this->handleOf($refused));
        $free = 'own-'.Str::lower(Str::random(10)).'@example.org';
        $asked = $this->claimCall('linkRequests', ['address' => $free], $this->handleOf($taken));
        $this->assertSame([$taken->getStatusCode(), $taken->getContent()], [$asked->getStatusCode(), $asked->getContent()]);
        $asked->assertStatus(202);
        $this->workQueue();
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $address), 'No further link went to the address another person signs in with.');
        $sent = $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $free);
        $this->assertCount(1, $sent);

        $ownHandle = $this->handleOf($this->claimCall('openedLinks', ['secret' => self::secretOf((string) $sent[0]->secrets['link'])]));
        $this->claimCall('claims', ['password' => self::PASSWORD], $ownHandle)->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertSame($free, $this->addressOf($second));
    }

    public function test_a_browser_with_no_claims_link_open_is_answered_that_the_link_does_not_work(): void
    {
        $this->claimCall('claims', ['password' => self::PASSWORD])->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->claimCall('linkRequests', ['address' => 'anyone@example.org'])->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->claimCall('openedLinks', ['secret' => str_repeat('A', 43)])->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->assertSame(0, $this->waitingJobs());
    }

    /**
     * Call one of the tag's operations through the test's frontend, for a browser.
     *
     * @param  string  $operation  The last segment of its path.
     * @param  array<string, mixed>  $body  The body.
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @return TestResponse<Response>
     */
    private function claimCall(string $operation, array $body, ?string $handle = null): TestResponse
    {
        return $this->callOperation('POST', self::CLAIMS.$operation, $body, $this->frontend->headers($handle, [TrustedCallerAddress::STATED_ADDRESS_HEADER => $this->statedAddress]));
    }

    /**
     * The address on file for a person's messages.
     *
     * @param  Person  $person  The person.
     */
    private function onFile(Person $person): string
    {
        $address = $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->assertIsString($address);

        return $address;
    }
}
