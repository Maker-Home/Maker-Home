<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Models\People\Person;
use App\Services\SignInPages\SignInFlows;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A person suspended or merged away is answered as nobody through a first-party frontend (docs/design.md
 * SEC-16, MEM-21): before the password, their right password is refused exactly as a wrong one, after one
 * check of a hash; and with a handle still signed in from before, the browser is given no code.
 */
final class NobodyTest extends FrontendSignInTestCase
{
    public function test_a_suspended_persons_right_password_is_answered_as_an_address_nobody_has(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->suspend($person);

        $this->assertRefusedAsNobody($person);
    }

    public function test_a_merged_away_persons_right_password_is_answered_as_an_address_nobody_has(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $kept = $this->people->withSignIn();
        DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $person, $kept));

        $this->assertRefusedAsNobody($person, $address);
    }

    public function test_a_browser_still_signed_in_as_a_person_suspended_since_is_given_no_code(): void
    {
        $signedIn = $this->signedIn();
        $this->suspend($signedIn['person']);

        $this->askCode($signedIn['handle'])['response']->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
    }

    /**
     * That the person's right password is refused with the words of a wrong one after one check, and
     * signs nobody in.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $address  The address they signed in with; theirs now when null.
     */
    private function assertRefusedAsNobody(Person $person, ?string $address = null): void
    {
        $this->hasher->checks = 0;

        $refused = $this->signIn($address ?? $this->addressOf($person));

        $refused->assertStatus(422)->assertJsonPath('error.code', 'signInRefused')->assertJsonPath('error.message', SignInFlows::WRONG);
        $this->assertSame(1, $this->hasher->checks, 'One check of a hash, as for an address nobody has.');
        $this->assertSame([], $this->openSessionsOf($person));
    }

    /**
     * Suspend a person.
     *
     * @param  Person  $person  The person.
     */
    private function suspend(Person $person): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'Sample suspension.', ActedBy::person($this->people->person(50))));
    }
}
