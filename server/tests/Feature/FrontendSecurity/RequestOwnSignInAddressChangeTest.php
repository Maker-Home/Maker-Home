<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Contracts\People\SignInAddressRepository;
use App\Models\People\Person;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The operation requestOwnSignInAddressChange (docs/design.md MEM-21, SEC-16, SEC-59, R95, R241): a person
 * signed in through a first-party frontend asks to change their own sign-in address, with a reauthentication
 * each time. A link goes to the new address and nothing changes until it is opened there. While the undo
 * of their last own change can still be pressed, a further one is refused `undoPending` and nothing is
 * sent; the answer is not to be stored.
 */
final class RequestOwnSignInAddressChangeTest extends FrontendSecurityTestCase
{
    public function test_a_proven_ask_sends_a_link_to_the_new_address_and_changes_nothing_yet(): void
    {
        $browser = $this->throughFrontend();
        $path = $this->pathOf($browser['person'], 'ownSignInAddressChanges');
        $old = $this->addressOf($browser);
        $new = self::newAddress();

        $unproven = $this->callOperation('POST', $path, ['address' => $new], $browser['headers']);
        $pushedUnproven = $this->waitingJobs();
        $this->proven($browser['session'], 'requestOwnSignInAddressChange', $browser['person']);
        $asked = $this->callOperation('POST', $path, ['address' => $new], $browser['headers']);
        $this->workQueue();

        $unproven->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $pushedUnproven, 'Nothing is sent without the reauthentication.');
        $asked->assertStatus(202);
        $this->assertSame('', $asked->getContent());
        $this->assertSame('no-store', $asked->headers->get('Cache-Control'));
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new), 'The new address is asked to confirm.');
        $this->assertSame($old, $this->addressOf($browser), 'The address changes only once the link is opened.');
        $this->callOperation('POST', $path, ['address' => self::newAddress()], $browser['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    public function test_while_the_undo_of_the_last_own_change_can_be_pressed_a_further_one_is_refused_and_nothing_is_sent(): void
    {
        $browser = $this->throughFrontend();
        DB::transaction(function () use ($browser): void {
            $this->app->make(SignInAddressRepository::class)->changeOwnAddress($browser['person'], self::newAddress(), $browser['session']->publicId());
        });
        $this->workQueue();
        $sent = count($this->notifier->sent);
        $this->proven($browser['session'], 'requestOwnSignInAddressChange', $browser['person']);
        $third = self::newAddress();

        $refused = $this->callOperation('POST', $this->pathOf($browser['person'], 'ownSignInAddressChanges'), ['address' => $third], $browser['headers']);
        $this->workQueue();

        $refused->assertStatus(409)->assertJsonPath('error.code', 'undoPending');
        $this->assertStringContainsString('You can change it again after', (string) $refused->json('error.message'));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $third));
        $this->assertCount($sent, $this->notifier->sent, 'Nothing more is sent.');
    }

    public function test_an_undeclared_field_and_an_address_that_is_none_are_refused_and_send_nothing(): void
    {
        $browser = $this->throughFrontend();
        $this->proven($browser['session'], 'requestOwnSignInAddressChange', $browser['person']);
        $path = $this->pathOf($browser['person'], 'ownSignInAddressChanges');

        $undeclared = $this->callOperation('POST', $path, ['address' => self::newAddress(), 'currentPassword' => self::PASSWORD], $browser['headers']);
        $notAnAddress = $this->callOperation('POST', $path, ['address' => 'not an address'], $browser['headers']);

        $undeclared->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['currentPassword'], array_keys((array) $undeclared->json('error.fields')));
        $notAnAddress->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['address'], array_keys((array) $notAnAddress->json('error.fields')));
        $this->assertSame(0, $this->waitingJobs());
    }

    /**
     * A new address nobody has.
     */
    private static function newAddress(): string
    {
        return 'new-'.Str::lower(Str::random(10)).'@example.org';
    }

    /**
     * The person's sign-in address now.
     *
     * @param  array{person: Person}  $browser  The browser as signed in.
     */
    private function addressOf(array $browser): ?string
    {
        return $this->app->make(SignInAddressRepository::class)->findForPerson($browser['person'])?->value;
    }
}
