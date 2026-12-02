<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\MessagePlacePage;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PersistentPlaceKeeper;
use App\Contracts\Capabilities\PlaceMemberKeeper;
use App\Contracts\Capabilities\PlaceMemberPage;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\SharedPlacePoster;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `messageTransportInterface` contract (docs/design.md INT-5): a transport's own test
 * extends it, and the transport is accepted when it passes. It carries a message on each channel it
 * declares, to a person and, where it declares it, to a shared place; it keeps no answer of its own,
 * since the core records each one and hands a message over once (R101); where it declares that it finds
 * accounts it finds one by its email address and answers null for an address no account has, and for an
 * address more than one account has, so nothing is tied and an admin ties by hand; where it declares
 * that it keeps a place's members it has those calls and answers a page of places and of members; where
 * it declares that it keeps persistent places it lists one with the most characters it holds, and reads
 * and writes plain text there, a text written answered as a read straight after answers it, and a text
 * read and written back leaving the place as it was, each case putting back what the place held; and
 * its own test answers without throwing; and where it declares that it receives replies it carries a message
 * that carries a reply token, and its receiver's test uses {@see MessageReplyCases}.
 */
abstract class MessageTransportInterfaceConformance extends TestCase
{
    use FactCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->transport();
    }

    /**
     * A transport to try, ready to carry messages.
     */
    abstract protected function transport(): MessageTransportInterface;

    /**
     * The abilities its manifest declares.
     *
     * @return list<MessageTransportAbility>
     */
    abstract protected function abilities(): array;

    /**
     * A person's address on a channel that the transport carries to.
     *
     * @param  MessageChannel  $channel  The channel.
     */
    abstract protected function addressOn(MessageChannel $channel): string;

    /**
     * A shared place the transport carries to, where it declares it does.
     */
    abstract protected function sharedPlace(): string;

    /**
     * The email address of an account the transport finds, where it declares that it finds accounts; null
     * for one that does not.
     */
    protected function accountEmail(): ?string
    {
        return null;
    }

    /**
     * An email address more than one account has at the outside system, where the transport finds
     * accounts and its outside system can have such an address; null where it cannot.
     */
    protected function sharedAccountEmail(): ?string
    {
        return null;
    }

    /**
     * The place whose persistent part the cases read and write, where the transport keeps persistent
     * places: by default the first it lists with a `persistentMost`; null where it lists none.
     */
    protected function persistentPlace(): ?string
    {
        $places = $this->transport();
        if (! $places instanceof SharedPlacePoster) {
            return null;
        }
        $listed = $places->listPostPlaces();
        foreach (is_array($listed) ? $listed : [] as $place) {
            if ($place->persistentMost !== null) {
                return $place->place;
            }
        }

        return null;
    }

    public function test_an_address_more_than_one_account_has_is_answered_as_none(): void
    {
        $email = $this->sharedAccountEmail();
        if (! in_array(MessageTransportAbility::FindsAccountByEmail, $this->abilities(), true) || $email === null) {
            $this->assertNull($email, 'Only a transport that finds accounts names such an address.');

            return;
        }

        $this->assertNull($this->transport()->accountFor($email), 'An address more than one account has finds none, so nothing is tied.');
    }

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->transport()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_it_declares_at_least_one_channel_and_carries_a_message_on_each_it_declares(): void
    {
        $transport = $this->transport();
        $carried = 0;
        foreach (MessageChannel::cases() as $channel) {
            if (! in_array($channel->ability(), $this->abilities(), true)) {
                continue;
            }
            $sent = $transport->send($this->message($channel, MessageRecipient::person($this->addressOn($channel)), 'conformance-'.$channel->value));

            $this->assertInstanceOf(SentMessage::class, $sent, "It carries {$channel->value}.");
            $this->assertNotSame('', $sent->outsideMessageId);
            $carried++;
        }
        $this->assertGreaterThan(0, $carried, 'A transport carries at least one channel.');
    }

    public function test_a_transport_that_receives_replies_carries_a_message_that_carries_a_reply_token_on_each_channel_it_declares(): void
    {
        $transport = $this->transport();
        $carried = 0;
        foreach (MessageChannel::cases() as $channel) {
            if (! in_array(MessageTransportAbility::ReceivesReplies, $this->abilities(), true) || ! in_array($channel->ability(), $this->abilities(), true)) {
                continue;
            }
            $sent = $transport->send(new OutgoingMessage('conformance-reply-'.$channel->value, $channel, MessageRecipient::person($this->addressOn($channel)), 'A conformance message', 'This message may be answered.', replyToken: 'Qm9yZWFsUmVwbHlUb2tlbg'));

            $this->assertInstanceOf(SentMessage::class, $sent, "It carries {$channel->value} with a reply token.");
            $carried++;
        }
        $this->assertSame(in_array(MessageTransportAbility::ReceivesReplies, $this->abilities(), true), $carried > 0, 'A transport that receives replies carries a message that may be answered.');
    }

    public function test_a_transport_that_finds_accounts_finds_one_by_its_email_address_and_none_for_another(): void
    {
        $email = $this->accountEmail();
        if (! in_array(MessageTransportAbility::FindsAccountByEmail, $this->abilities(), true)) {
            $this->assertNull($email, 'Only a transport that declares it finds accounts names one.');

            return;
        }
        $this->assertNotNull($email, 'A transport that declares it finds accounts names the address of one.');
        $transport = $this->transport();

        $found = $transport->accountFor($email);
        $none = $transport->accountFor('nobody-'.bin2hex(random_bytes(4)).'@example.org');

        $this->assertIsString($found);
        $this->assertNotSame('', trim($found));
        $this->assertNull($none);
    }

    public function test_a_shared_place_is_carried_to_when_it_declares_it(): void
    {
        if (! in_array(MessageTransportAbility::ToSharedPlace, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $channel = $this->firstChannel();

        $sent = $this->transport()->send($this->message($channel, MessageRecipient::place($this->sharedPlace()), 'conformance-place'));

        $this->assertInstanceOf(SentMessage::class, $sent);
    }

    public function test_a_transport_that_posts_to_shared_places_lists_the_places_a_post_may_go_to(): void
    {
        $transport = $this->transport();
        if (! in_array(MessageTransportAbility::ToSharedPlace, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->assertInstanceOf(SharedPlacePoster::class, $transport, 'A transport that declares it posts to shared places lists them.');

        $places = $transport->listPostPlaces();

        $this->assertIsArray($places, 'It lists the places, or says why it cannot.');
        $this->assertLessThanOrEqual(SharedPlacePoster::MOST, count($places));
        $ids = array_map(static fn (MessagePlace $place): string => $place->place, $places);
        $this->assertSame(array_values(array_unique($ids)), $ids, 'Each place is listed once.');
    }

    public function test_a_transport_that_keeps_place_members_lists_the_places_it_keeps_and_reads_their_members(): void
    {
        $transport = $this->transport();
        if (! in_array(MessageTransportAbility::KeepsPlaceMembers, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->assertInstanceOf(PlaceMemberKeeper::class, $transport, 'A transport that declares it keeps a place\'s members has the calls for it.');

        $places = $transport->listPlaces(null);
        $members = $transport->listPlaceMembers($this->sharedPlace(), null);

        $this->assertInstanceOf(MessagePlacePage::class, $places);
        $this->assertInstanceOf(PlaceMemberPage::class, $members);
    }

    public function test_a_transport_lists_a_place_with_a_most_only_where_it_keeps_persistent_places(): void
    {
        $transport = $this->transport();
        if (in_array(MessageTransportAbility::KeepsPersistentPlaces, $this->abilities(), true)) {
            $this->assertInstanceOf(PersistentPlaceKeeper::class, $transport, 'A transport that declares it keeps persistent places has the calls for it.');
            $this->assertNotNull($this->persistentPlace(), 'It lists at least one place with the most characters its persistent part holds.');

            return;
        }
        if (! in_array(MessageTransportAbility::ToSharedPlace, $this->abilities(), true) || ! $transport instanceof SharedPlacePoster) {
            $this->addToAssertionCount(1);

            return;
        }

        $places = $transport->listPostPlaces();

        $this->assertIsArray($places);
        $this->assertSame([], array_values(array_filter($places, static fn (MessagePlace $place): bool => $place->persistentMost !== null)), 'A transport that does not keep persistent places lists no place with a most.');
    }

    public function test_a_write_answers_the_text_a_read_straight_after_answers(): void
    {
        $this->withPersistentPlace(function (PersistentPlaceKeeper $keeper, string $place): void {
            $written = $keeper->writePersistentPlace($place, 'A conformance announcement, shown until it ends.');

            $this->assertIsString($written);
            $this->assertSame($keeper->readPersistentPlace($place), $written);
        });
    }

    public function test_a_text_read_and_written_back_leaves_the_place_as_it_was(): void
    {
        $this->withPersistentPlace(function (PersistentPlaceKeeper $keeper, string $place): void {
            $this->assertIsString($keeper->writePersistentPlace($place, 'A conformance announcement to read back.'));
            $read = $keeper->readPersistentPlace($place);
            $this->assertIsString($read);

            $written = $keeper->writePersistentPlace($place, $read);

            $this->assertSame($read, $written);
            $this->assertSame($read, $keeper->readPersistentPlace($place));
        });
    }

    public function test_a_persistent_place_takes_and_answers_plain_text_both_ways(): void
    {
        $this->withPersistentPlace(function (PersistentPlaceKeeper $keeper, string $place): void {
            $written = $keeper->writePersistentPlace($place, 'Tom & Jerry <b> > c');

            $this->assertSame('Tom & Jerry <b> > c', $written);
            $this->assertSame('Tom & Jerry <b> > c', $keeper->readPersistentPlace($place));
        });
    }

    public function test_a_persistent_place_takes_its_most_characters_of_two_byte_letters(): void
    {
        $this->withPersistentPlace(function (PersistentPlaceKeeper $keeper, string $place, int $most): void {
            $text = str_repeat('é', $most);

            $this->assertSame($text, $keeper->writePersistentPlace($place, $text));
            $this->assertSame($text, $keeper->readPersistentPlace($place));
        });
    }

    public function test_a_place_it_does_not_list_is_refused_by_both_calls(): void
    {
        $this->withPersistentPlace(function (PersistentPlaceKeeper $keeper): void {
            $unlisted = 'C'.strtoupper(bin2hex(random_bytes(5)));

            $read = $keeper->readPersistentPlace($unlisted);
            $written = $keeper->writePersistentPlace($unlisted, 'Not to be written.');

            $this->assertInstanceOf(Refusal::class, $read);
            $this->assertSame(RefusalCode::NoWorkingChannel, $read->code);
            $this->assertInstanceOf(Refusal::class, $written);
            $this->assertSame(RefusalCode::NoWorkingChannel, $written->code);
        });
    }

    /**
     * Run a case on the persistent place, where the transport keeps persistent places: the place is read
     * first, and what it held is written back at the end, whatever happened.
     *
     * @param  \Closure(PersistentPlaceKeeper, string, int): void  $case  The case, given the transport, the place and its most.
     */
    private function withPersistentPlace(\Closure $case): void
    {
        if (! in_array(MessageTransportAbility::KeepsPersistentPlaces, $this->abilities(), true)) {
            $this->addToAssertionCount(1);

            return;
        }
        $keeper = $this->transport();
        $this->assertInstanceOf(PersistentPlaceKeeper::class, $keeper);
        $this->assertInstanceOf(SharedPlacePoster::class, $keeper);
        $place = $this->persistentPlace();
        $this->assertNotNull($place, 'A transport that keeps persistent places lists one.');
        $most = null;
        $listed = $keeper->listPostPlaces();
        foreach (is_array($listed) ? $listed : [] as $each) {
            if ($each->place === $place) {
                $most = $each->persistentMost;
            }
        }
        $this->assertNotNull($most, 'The place is listed with the most characters it holds.');
        $before = $keeper->readPersistentPlace($place);
        $this->assertIsString($before, 'It reads the place.');
        try {
            $case($keeper, $place, $most);
        } finally {
            $keeper->writePersistentPlace($place, $before);
        }
    }

    /**
     * The first channel it declares.
     */
    private function firstChannel(): MessageChannel
    {
        foreach (MessageChannel::cases() as $channel) {
            if (in_array($channel->ability(), $this->abilities(), true)) {
                return $channel;
            }
        }
        $this->fail('A transport carries at least one channel.');
    }

    /**
     * A message for the suite.
     *
     * @param  MessageChannel  $channel  Its channel.
     * @param  MessageRecipient  $to  Who it goes to.
     * @param  string  $key  Its idempotency key.
     */
    private function message(MessageChannel $channel, MessageRecipient $to, string $key): OutgoingMessage
    {
        return new OutgoingMessage($key, $channel, $to, 'A conformance message', 'This message checks that the transport carries messages.');
    }
}
