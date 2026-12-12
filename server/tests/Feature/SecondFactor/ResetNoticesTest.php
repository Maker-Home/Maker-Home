<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\HookName;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\SecondFactor\ResetToSystemAdmins;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\ActedBy;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Notifications\NotificationsTestCase;

/**
 * The notices of a reset second factor (docs/design.md SEC-61, NTF-9): a reset made through the second
 * factor part's own service announces its hook, and the notifications part's own listener, given that
 * hook, tells the person on every channel they have and every system admin, and tells nobody else.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ResetNoticesTest extends NotificationsTestCase
{
    #[Group('slow')]
    public function test_a_reset_tells_the_person_on_every_channel_and_each_system_admin(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $factors = $this->app->make(SecondFactorService::class);
        $admins = $this->app->make(SystemAdmins::class);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $chat);
        $this->setUpAuthenticator($factors, $person);
        $resetBy = $this->knownPerson();
        $otherAdmin = $this->knownPerson();
        $bystander = $this->knownPerson();
        DB::transaction(static function () use ($admins, $resetBy, $otherAdmin): void {
            $admins->grant($resetBy);
            $admins->grant($otherAdmin);
        });
        $before = count($this->hooks->announced);

        $this->assertTrue(DB::transaction(static fn (): true|Refusal => $factors->reset($person, ActedBy::person($resetBy))));
        $announced = array_slice($this->hooks->announced, $before);
        $this->assertCount(1, $announced);
        [$name, $about] = $announced[0] ?? [HookName::PersonMerged, []];
        $this->assertSame(HookName::SecondFactorReset, $name);
        $this->listen($this->hook($name, $about));

        $this->assertSame(ResetToSystemAdmins::class, $this->app->make(NotificationCatalogue::class)->find('security.secondFactorResetToAdmins')?->receivers);
        $this->assertSame([['email', 'sent'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account));
        foreach ([$resetBy, $otherAdmin] as $admin) {
            $keys = array_map(static fn (Message $message): string => (string) $message->notification_key, $this->messagesOf($admin));
            $this->assertSame(['security.secondFactorResetToAdmins'], $keys);
            $this->assertCount(1, $this->outbox->to($this->emailOf($admin)));
        }
        $this->assertSame([], $this->messagesOf($bystander));
        $this->assertNotContains('security.secondFactorResetToAdmins', array_map(static fn (Message $message): string => (string) $message->notification_key, $this->messagesOf($person)));
    }

    /**
     * Set up an authenticator app for a person through the part's own service.
     *
     * @param  SecondFactorService  $factors  The part's service.
     * @param  Person  $person  The person.
     */
    private function setUpAuthenticator(SecondFactorService $factors, Person $person): void
    {
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertInstanceOf(FactorSetUp::class, $factors->setUpAuthenticator($person, 'Phone', $secret, (new Google2FA)->getCurrentOtp($secret)));
    }
}
