<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;
use Tests\Support\Integrations\Conformance\MessageTransportInterfaceConformance;
use Tests\Support\Integrations\DevelopmentPlugins\DevelopmentMail\DevelopmentMailTransport;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\StoppedClock;

/**
 * The development machine's message transport (docs/design.md INT-5, OPS-6) passes its contract's
 * conformance suite, keeps each message as a file a developer can read, once for each key, and keeps its
 * notice board's persistent part in a file of the folder (MSG-12).
 */
final class DevelopmentMailTransportTest extends MessageTransportInterfaceConformance
{
    private string $folder = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/developmentMail-'.bin2hex(random_bytes(8));
        mkdir($this->folder, 0o700);
    }

    public function test_a_message_is_written_once_as_a_file_that_holds_what_was_carried(): void
    {
        $message = new OutgoingMessage('dev-'.bin2hex(random_bytes(4)), MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'Your sign-in link', "Open this link to sign in:\nhttps://server.example.org/signIn/link/abc");

        $first = $this->transport()->send($message);
        $second = $this->transport()->send(new OutgoingMessage($message->idempotencyKey, MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'Changed', 'Changed.'));

        $files = glob($this->folder.'/*.txt') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame("Channel: email\nTo: someone@example.org\nSubject: Your sign-in link\n\nOpen this link to sign in:\nhttps://server.example.org/signIn/link/abc\n", file_get_contents($files[0]));
        $this->assertInstanceOf(SentMessage::class, $first);
        $this->assertInstanceOf(SentMessage::class, $second);
        $this->assertSame($first->outsideMessageId, $second->outsideMessageId);
    }

    public function test_with_no_folder_it_fails_its_test_and_refuses_to_carry(): void
    {
        $transport = new DevelopmentMailTransport(
            new PluginContext('DevelopmentMail', new PluginSettings([]), new MemoryPluginStore),
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );

        $sent = $transport->send(new OutgoingMessage('dev-none', MessageChannel::Chat, MessageRecipient::place('general'), null, 'Hello.'));

        $this->assertFalse($transport->selfTest()->passed);
        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame(RefusalCode::Unavailable, $sent->code);
    }

    public function test_the_notice_board_is_a_file_of_the_folder_and_without_a_folder_it_cannot_be_asked(): void
    {
        $board = DevelopmentMailTransport::BOARD;
        $transport = $this->transport();
        $this->assertInstanceOf(DevelopmentMailTransport::class, $transport);
        $unset = new DevelopmentMailTransport(
            new PluginContext('DevelopmentMail', new PluginSettings([]), new MemoryPluginStore),
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );

        $before = $transport->readPersistentPlace($board);
        $written = $transport->writePersistentPlace($board, 'Shop closed Saturday');
        $unsetRead = $unset->readPersistentPlace($board);

        $this->assertSame('', $before);
        $this->assertSame('Shop closed Saturday', $written);
        $this->assertSame('Shop closed Saturday', file_get_contents($this->folder.'/'.DevelopmentMailTransport::BOARD_FILE));
        $this->assertInstanceOf(Refusal::class, $unsetRead);
        $this->assertSame(RefusalCode::Unavailable, $unsetRead->code);
    }

    /**
     * The plugin, writing to the test's own folder.
     */
    #[\Override]
    protected function transport(): MessageTransportInterface
    {
        return new DevelopmentMailTransport(
            new PluginContext('DevelopmentMail', new PluginSettings([DevelopmentMailTransport::FOLDER_SETTING => $this->folder]), new MemoryPluginStore),
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );
    }

    /**
     * What its manifest declares.
     *
     * @return list<MessageTransportAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return [MessageTransportAbility::CarriesEmail, MessageTransportAbility::CarriesText, MessageTransportAbility::CarriesChat, MessageTransportAbility::ToSharedPlace, MessageTransportAbility::KeepsPersistentPlaces];
    }

    /**
     * An address on a channel.
     *
     * @param  MessageChannel  $channel  The channel.
     */
    #[\Override]
    protected function addressOn(MessageChannel $channel): string
    {
        return match ($channel) {
            MessageChannel::Email => 'someone@example.org',
            MessageChannel::Text => '+15555550100',
            MessageChannel::Chat => 'U0123456789',
        };
    }

    /**
     * A channel.
     */
    #[\Override]
    protected function sharedPlace(): string
    {
        return 'C0123456789';
    }

    public function test_an_email_with_a_one_click_address_writes_the_two_lines_mail_applications_read(): void
    {
        $message = new OutgoingMessage('dev-'.bin2hex(random_bytes(4)), MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'News', 'Words.', null, 'https://server.example.org/api/v1/addressSubscriptions/unsubscribe?secret=abc');

        $this->transport()->send($message);

        $files = glob($this->folder.'/*.txt') ?: [];
        $written = array_values(array_filter(array_map(static fn (string $file): string => (string) file_get_contents($file), $files), static fn (string $text): bool => str_contains($text, 'Subject: News')));
        $this->assertSame(["Channel: email\nTo: someone@example.org\nSubject: News\nList-Unsubscribe: <https://server.example.org/api/v1/addressSubscriptions/unsubscribe?secret=abc>\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\n\nWords.\n"], $written);
    }
}
