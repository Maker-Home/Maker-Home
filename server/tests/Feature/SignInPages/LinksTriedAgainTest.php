<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddresses;
use App\Enums\SignInPages\LinkKind;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAddressRequests;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Notifications\NotificationsTestCase;

/**
 * A link that works for days is tried again when its transport cannot take it now, through the real
 * notifications part (docs/design.md MEM-21, NTF-7, R95, R249): the undo of a changed sign-in address
 * and the link that confirms an address for messages. A link that works for minutes is still given up at
 * once.
 */
final class LinksTriedAgainTest extends NotificationsTestCase
{
    public function test_only_the_two_links_that_work_for_days_are_lasting_links(): void
    {
        $catalogue = $this->app->make(NotificationCatalogue::class);
        $lasting = [];
        foreach (SignInPagesNotices::entries() as $entry) {
            if ($catalogue->find($entry->key)?->lastingLink === true) {
                $lasting[] = $entry->key;
            }
        }

        $this->assertSame([SignInPagesNotices::UNDO_LINK, SignInPagesNotices::MESSAGE_ADDRESS_LINK], $lasting);
    }

    public function test_an_undo_the_transport_cannot_take_now_is_tried_again_and_a_link_arrives(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $old = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;
        $new = 'moved-'.Str::lower(Str::random(10)).'@example.org';
        $addresses = $this->app->make(SignInAddresses::class);
        DB::transaction(fn (): mixed => $addresses->changeOwn($person, $new));
        $change = $addresses->latestChangeEndingSessions($person);
        $this->assertNotNull($change);
        $this->outbox->unavailable[$old] = 1;

        $tried = 0;
        foreach (range(1, 2) as $try) {
            try {
                $this->asJob(function () use ($change): void {
                    $this->app->make(SignInAddressRequests::class)->sendUndo($change->public_id);
                });
            } catch (MessageNotYetSent) {
                $tried++;
            }
        }

        $this->assertSame(1, $tried, 'The first try is left for the job to try again.');
        $carried = $this->outbox->to($old);
        $this->assertCount(1, $carried, 'The second try brings a link.');
        $this->assertStringContainsString('/signIn/links?secret=', $carried[0]->text);
        $this->assertSame([['email', 'failed'], ['email', 'sent']], $this->channelStates($person), 'The first message, whose link nobody will have, is not left waiting.');
    }

    public function test_a_message_addresss_link_the_transport_cannot_take_now_is_tried_again(): void
    {
        $this->transport();
        $person = $this->people->person();
        $address = 'typed-'.Str::lower(Str::random(10)).'@example.org';
        $this->outbox->unavailable[$address] = 1;

        $tried = 0;
        foreach (range(1, 2) as $try) {
            try {
                $this->asJob(function () use ($person, $address): void {
                    $this->app->make(LinkMessages::class)->sendMessageAddress($person, $address);
                });
            } catch (MessageNotYetSent) {
                $tried++;
            }
        }

        $this->assertSame(1, $tried);
        $this->assertCount(1, $this->outbox->to($address));
    }

    public function test_a_sign_in_link_the_transport_cannot_take_now_is_given_up_at_once(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;
        $this->outbox->unavailable[$address] = 1;

        $this->asJob(function () use ($person): void {
            $this->app->make(LinkMessages::class)->sendToSignInAddress($person, LinkKind::SignIn);
        });

        $this->assertSame([['email', 'failed']], $this->channelStates($person), 'Worth nothing by the time a retry comes.');
    }
}
