<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\Suspensions;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;

/**
 * A person suspended or merged away, with a link open in a browser (docs/design.md MEM-10, MEM-14,
 * SEC-16): the link is answered as one that does not work, when it is opened and when it is pressed or
 * sets a password, and nobody is signed in and nothing changed; a link asked for the address is
 * answered as for anybody, and none goes.
 */
final class NobodyTest extends FrontendSignInLinksTestCase
{
    public function test_a_person_suspended_after_their_link_was_opened_is_answered_as_nobody(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);
        $handle = $this->opened(self::secretOf($issued->address));
        $this->suspend($person);

        $this->press($handle)->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->pass('openedLinks', ['secret' => self::secretOf($issued->address)])->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn'])->assertStatus(202);
        $this->workQueue();

        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address), 'No link goes.');
    }

    public function test_a_person_merged_away_after_their_reset_link_was_opened_is_answered_as_nobody(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $handle = $this->opened(self::secretOf($issued->address));
        $kept = $this->people->withSignIn();
        DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $person, $kept));

        $this->pass('newPasswords', ['password' => 'set after the merge'], $handle)->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');

        $this->assertFalse($this->app->make(Passwords::class)->matches($person, 'set after the merge'), 'No password was set.');
        $this->assertSame([], $this->openSessionsOf($kept));
        $this->assertSame([], $this->openSessionsOf($person));
    }

    /**
     * Suspend a person, as an admin would.
     *
     * @param  Person  $person  The person.
     */
    private function suspend(Person $person): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($person, 'Sample suspension.', ActedBy::person($this->people->person(50))));
    }
}
