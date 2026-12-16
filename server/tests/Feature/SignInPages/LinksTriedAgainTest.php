<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Services\JobQueue\QueuePayloads;
use App\Services\Notifications\QueuedJobTries;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAddressRequests;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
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
        $old = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $new = 'moved-'.Str::lower(Str::random(10)).'@example.org';
        $addresses = $this->app->make(SignInAddressRepository::class);
        DB::transaction(fn (): mixed => $addresses->changeOwnAddress($person, $new));
        $change = $addresses->findLatestChangeEndingSessions($person);
        $this->assertNotNull($change);
        $this->outbox->unavailable[$old] = 1;

        $tried = 0;
        foreach (range(1, 2) as $try) {
            try {
                $this->asJob(function () use ($change): void {
                    $this->app->make(SignInAddressRequests::class)->sendUndo($change->public_id, null);
                });
            } catch (MessageNotYetSent) {
                $tried++;
            }
        }

        $this->assertSame(1, $tried, 'The first try is left for the job to try again.');
        $carried = $this->outbox->to($old);
        $this->assertCount(1, $carried, 'The second try brings a link.');
        $this->assertMatchesRegularExpression('#/(?:signIn/links|sign-in/link)\?secret=[A-Za-z0-9_-]{43}#', $carried[0]->text, 'The link is carried, wherever it lands.');
        $this->assertSame([['email', 'failed'], ['email', 'sent']], $this->channelStates($person), 'The first message, whose link nobody will have, is not left waiting.');
    }

    public function test_an_undo_with_no_transport_on_is_tried_again_and_arrives_once_one_is_on(): void
    {
        [$person, $old, $change] = $this->movedOwnAddress();
        $transport = $this->transport();
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $this->ids->next()->value);

        $thrown = false;
        try {
            $this->asJob(function () use ($change): void {
                $this->app->make(SignInAddressRequests::class)->sendUndo($change->public_id, null);
            });
        } catch (MessageNotYetSent) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'With no transport on, the job is left to be tried again.');
        $this->assertSame([], array_filter($this->log->entries(), static fn (array $entry): bool => str_starts_with($entry['message'], 'Sign-in pages link')), 'Nothing says the link was passed on.');
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $transport->id->value);
        $this->asJob(function () use ($change): void {
            $this->app->make(SignInAddressRequests::class)->sendUndo($change->public_id, null);
        });
        $this->assertCount(1, $this->outbox->to($old), 'Once a transport is on, the next try brings a link.');
        $this->assertSame([['email', 'failed'], ['email', 'sent']], $this->channelStates($person));
    }

    public function test_an_undo_given_up_on_its_last_try_is_logged_as_an_error(): void
    {
        [, , $change] = $this->movedOwnAddress();
        $this->transport();
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $this->ids->next()->value);
        $tries = $this->app->make(QueuedJobTries::class);
        $tries->start(QueuePayloads::TRIES, QueuePayloads::TRIES);

        try {
            $this->asJob(function () use ($change): void {
                $this->app->make(SignInAddressRequests::class)->sendUndo($change->public_id, null);
            });
        } finally {
            $tries->ended();
        }

        $errors = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors, 'An owner who was never told raises an alert.');
        $this->assertStringContainsString('given up', $errors[0]['message']);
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
                    $this->app->make(LinkMessages::class)->sendMessageAddress($person, $address, 'one ask', null);
                });
            } catch (MessageNotYetSent) {
                $tried++;
            }
        }

        $this->assertSame(1, $tried);
        $this->assertCount(1, $this->outbox->to($address));
    }

    public function test_tries_of_one_ask_spend_one_of_the_persons_days_number(): void
    {
        $this->transport();
        $this->settings->set(SignInPagesSettings::MESSAGE_ADDRESS_LINKS_PER_PERSON_PER_DAY, 5);
        $person = $this->people->person();
        $messages = $this->app->make(LinkMessages::class);
        foreach (range(1, 3) as $ask) {
            $this->asJob(function () use ($messages, $person, $ask): void {
                $messages->sendMessageAddress($person, 'earlier-'.$ask.'-'.Str::lower(Str::random(8)).'@example.org', 'earlier ask '.$ask, null);
            });
        }
        $address = 'tried-'.Str::lower(Str::random(10)).'@example.org';
        $this->outbox->unavailable[$address] = 2;

        $refused = 0;
        foreach (range(1, 3) as $try) {
            try {
                $this->asJob(function () use ($messages, $person, $address): void {
                    $messages->sendMessageAddress($person, $address, 'the fourth ask', null);
                });
            } catch (MessageNotYetSent) {
                $refused++;
            }
        }

        $this->assertSame(2, $refused);
        $this->assertCount(1, $this->outbox->to($address), 'The third try of the fourth ask still carries its link.');
    }

    public function test_an_address_another_person_signs_in_with_spends_one_of_the_days_number_as_any_other(): void
    {
        $this->transport();
        $this->settings->set(SignInPagesSettings::MESSAGE_ADDRESS_LINKS_PER_PERSON_PER_DAY, 5);
        $person = $this->people->person();
        $taken = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($this->people->withSignIn())?->value;
        $messages = $this->app->make(LinkMessages::class);
        $this->asJob(function () use ($messages, $person, $taken): void {
            $messages->sendMessageAddress($person, $taken, 'the taken ask', null);
        });
        $sent = [];
        foreach (range(1, 5) as $ask) {
            $address = 'own-'.$ask.'-'.Str::lower(Str::random(8)).'@example.org';
            $this->asJob(function () use ($messages, $person, $address, $ask): void {
                $messages->sendMessageAddress($person, $address, 'ask '.$ask, null);
            });
            $sent[] = count($this->outbox->to($address));
        }

        $this->assertSame([], $this->outbox->to($taken), 'Nothing goes to the address another person signs in with.');
        $this->assertSame([1, 1, 1, 1, 0], $sent, 'After it only four more addresses get a link that day.');
    }

    public function test_a_sign_in_link_the_transport_cannot_take_now_is_given_up_at_once(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $this->outbox->unavailable[$address] = 1;

        $this->asJob(function () use ($person): void {
            $this->app->make(LinkMessages::class)->sendToSignInAddress($person, LinkType::SignIn);
        });

        $this->assertSame([['email', 'failed']], $this->channelStates($person), 'Worth nothing by the time a retry comes.');
    }

    /**
     * A person who moved their own sign-in address, with the change that replaced the old one.
     *
     * @return array{0: Person, 1: string, 2: SignInAddressChange} The person, the old address and the change.
     */
    private function movedOwnAddress(): array
    {
        $person = $this->people->withSignIn();
        $addresses = $this->app->make(SignInAddressRepository::class);
        $old = (string) $addresses->findForPerson($person)?->value;
        DB::transaction(fn (): mixed => $addresses->changeOwnAddress($person, 'moved-'.Str::lower(Str::random(10)).'@example.org'));
        $change = $addresses->findLatestChangeEndingSessions($person);
        $this->assertNotNull($change);

        return [$person, $old, $change];
    }
}
