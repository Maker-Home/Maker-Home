<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\People\SignInAddressResult;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\Message;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The notices that read what the people part recorded (docs/design.md MSG-2, MEM-14, MEM-21, NTF-9): a
 * changed sign-in address tells the old address as well as the new one and every channel the person
 * has; a merge tells the person kept and the sign-in address it released, and moves the merged person's
 * messages and chat accounts to the person kept.
 */
final class SecurityNoticeTest extends NotificationsTestCase
{
    public function test_a_changed_sign_in_address_tells_the_old_address_the_new_one_and_every_channel(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->withSignIn();
        $this->assertTrue($this->app->make(PersonRepository::class)->confirmEmail($person, $this->emailOf($person)), 'A separate address takes messages once its link is pressed (MEM-21).');
        $account = $this->tieChat($person, $chat);
        $signIns = $this->app->make(SignInAddressRepository::class);
        $old = (string) $signIns->findForPerson($person)?->value;
        $new = 'changed-'.bin2hex(random_bytes(4)).'@example.org';
        $this->assertSame(SignInAddressResult::Changed, DB::transaction(fn (): SignInAddressResult => $signIns->changeOwnAddress($person, $new)));
        [$hook, $about] = end($this->hooks->announced) ?: [null, []];
        $this->assertSame(HookName::SignInAddressChanged, $hook);
        $announced = $this->hook(HookName::SignInAddressChanged, $about);

        $this->listen($announced);
        $this->listen($announced);

        $this->assertCount(1, $this->outbox->to($old), 'The old address is told, once.');
        $this->assertCount(1, $this->outbox->to($new), 'The new address is told.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($person)), 'The address messages go to is told.');
        $this->assertCount(1, $this->outbox->to($account), 'Every channel the person has is told.');
        $this->assertSame(4, count($this->messagesOf($person)));
        $this->assertSame([$old], (new Message)->newQuery()->where('person_id', $person->id)->where('address', $old)->pluck('address')->all(), 'The message to the old address is on the person\'s record.');
    }

    public function test_a_merge_tells_the_person_kept_and_the_released_address_and_moves_the_records(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $kept = $this->people->withSignIn();
        $this->assertTrue($this->app->make(PersonRepository::class)->confirmEmail($kept, $this->emailOf($kept)), 'A separate address takes messages once its link is pressed (MEM-21).');
        $merged = $this->people->withSignIn();
        $this->assertTrue($this->app->make(PersonRepository::class)->confirmEmail($merged, $this->emailOf($merged)), 'A separate address takes messages once its link is pressed (MEM-21).');
        $released = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($merged)?->value;
        $this->tieChat($merged, $chat);
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $merged->public_id]));
        $this->assertCount(2, $this->messagesOf($merged), 'The address messages go to and the sign-in address.');

        $result = DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));
        $this->assertNotInstanceOf(Refusal::class, $result);
        [$hook, $about] = end($this->hooks->announced) ?: [null, []];
        $this->assertSame(HookName::PersonMerged, $hook);
        $this->listen($this->hook(HookName::PersonMerged, $about));

        $this->assertSame([], $this->messagesOf($merged));
        $this->assertSame(0, (new ChatAccount)->newQuery()->where('person_id', $merged->id)->count());
        $this->assertSame(1, (new ChatAccount)->newQuery()->where('person_id', $kept->id)->count(), 'The chat account moved to the person kept.');
        $merges = (new Message)->newQuery()->where('person_id', $kept->id)->where('notification_key', 'people.merged')->orderBy('id')->pluck('address')->all();
        $keptSignIn = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($kept)?->value;
        $this->assertSame([$released, $keptSignIn, $this->emailOf($kept)], $merges, 'The released sign-in address first, then the one kept, then the address messages go to.');
        $keys = (new Message)->newQuery()->where('person_id', $kept->id)->orderBy('id')->pluck('notification_key')->all();
        $this->assertSame(['security.passwordChanged', 'security.passwordChanged', 'people.merged', 'people.merged', 'people.merged'], $keys, 'The merged person\'s messages moved, the notice to their sign-in address among them.');
    }
}
