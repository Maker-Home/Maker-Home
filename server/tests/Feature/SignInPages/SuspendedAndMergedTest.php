<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Services\SignInPages\SignInLinks;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;

/**
 * A suspended person, and a person merged into another, on the sign-in pages (docs/design.md MEM-10,
 * MEM-14, SEC-16): each signs in with nothing and is answered exactly as an address nobody has, after
 * the same work. The right password is answered as a wrong one after one check of the hash; asking for
 * a link sends none; a link made before is refused at the press.
 */
final class SuspendedAndMergedTest extends SignInPagesTestCase
{
    public function test_a_suspended_person_is_answered_as_an_address_nobody_has(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $before = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);
        $this->suspend($person);

        $this->assertRefusedAsNobody($person, $address);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($before->address));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')), 'A link made before the suspension signs nobody in.');
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_a_person_merged_into_another_is_answered_as_an_address_nobody_has(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $before = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $kept = $this->people->withSignIn();
        DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $person, $kept));

        $this->assertRefusedAsNobody($person, $address);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($before->address));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => 'set after the merge', 'passwordAgain' => 'set after the merge'])));
        $this->assertSame([], $this->openSessionsOf($kept));
    }

    /**
     * That a person's right password is answered as a wrong one after one check, and a link asked for
     * their address goes nowhere.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address they signed in with.
     */
    private function assertRefusedAsNobody(Person $person, string $address): void
    {
        $this->cookie = null;
        $this->hasher->checks = 0;
        $refused = $this->signInWithPassword($address);

        $this->assertSame('/signIn', $this->pathOf($refused));
        $this->follow($refused)->assertSee('That address and password do not go together.');
        $this->assertSame(1, $this->hasher->checks, 'One check of a hash, as for an address nobody has.');
        $this->assertSame([], $this->openSessionsOf($person));
        $sent = count($this->notifier->sent);
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->browse('POST', '/signIn/reset', ['address' => $address]);
        $this->workQueue();
        $this->assertCount($sent, $this->notifier->sent, 'No link is sent.');
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address));
    }

    /**
     * Suspend a person, as an admin would.
     *
     * @param  Person  $person  The person.
     */
    private function suspend(Person $person): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'Sample suspension.', ActedBy::person($this->people->person(50))));
    }
}
