<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\DevelopmentPlugins\DevelopmentMail;

use App\Contracts\Capabilities\ChatChannelDescription;
use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Contracts\Capabilities\MessageDestinations;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The message transport of a developer's machine (docs/design.md INT-5, OPS-6): it carries every message
 * by writing it as one text file in the folder its setting names, where the developer reads it, so a
 * notice or an emailed sign-in link can be seen on a machine that reaches no outside system.
 *
 * The file is named by the message's idempotency key, made safe as a file name, so a repeat writes
 * nothing again and answers as the first. A file holds the channel, the recipient, the subject, the two
 * lines of a one-click unsubscribe where the message names its address, as an email transport writes
 * them as headers, and the text as the core handed them; an HTML form is not kept. A message carries secrets (a sign-in link), so
 * the folder is the developer's own and nothing here writes to the log. It writes a post to whatever
 * destination it is handed.
 *
 * It lists one destination, a notice board, whose pin holds an announcement from its start to its
 * end (MSG-12): the text of the file {@see self::BOARD_FILE} in the folder, the empty string where there is
 * none, which a developer reads and may change by hand, as a person changes a channel's description.
 */
final readonly class DevelopmentMailTransport implements ChatChannelDescription, MessageDestinations, MessageTransportInterface
{
    /** The setting that names the folder. */
    public const string FOLDER_SETTING = 'folder';

    /** The id of its one destination. */
    public const string BOARD = 'development-notice-board';

    /** The name of its one destination. */
    public const string BOARD_NAME = 'notice-board';

    /** The most characters the destination's pin holds. */
    public const int BOARD_MOST = 250;

    /** The file in the folder that holds the destination's pin. */
    public const string BOARD_FILE = 'persistent-development-notice-board.txt';

    /** What every id it gives begins with. */
    private const string ID_PREFIX = 'development-';

    /**
     * @param  PluginContext  $context  Its settings.
     * @param  ClockInterface  $clock  When a message is taken.
     */
    public function __construct(
        private PluginContext $context,
        private ClockInterface $clock,
    ) {}

    /**
     * Pass when the folder is set, exists and can be written.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        $folder = $this->folder();

        return $folder === null
            ? new SelfTestResult(false, 'The folder is not set, does not exist or cannot be written.')
            : new SelfTestResult(true, 'Messages are written to the folder.');
    }

    /**
     * Write a message as a file, once for each idempotency key.
     *
     * @param  OutgoingMessage  $message  The message.
     * @return SentMessage|Refusal A refusal with code `unavailable` when the folder cannot be written.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage|Refusal
    {
        $folder = $this->folder();
        if ($folder === null) {
            return new Refusal(RefusalCode::Unavailable, 'The development transport has no folder to write to.', 'Set the folder setting of the DevelopmentMail plugin to a folder the server can write.');
        }
        $name = hash('sha256', $message->idempotencyKey);
        $file = $folder.'/'.$name.'.txt';
        $handle = @fopen($file, 'x');
        if ($handle !== false) {
            fwrite($handle, self::contents($message));
            fclose($handle);
        } elseif (! is_file($file)) {
            return new Refusal(RefusalCode::Unavailable, 'The development transport could not write the message.', 'The folder of the DevelopmentMail plugin could not be written.');
        }

        return new SentMessage(self::ID_PREFIX.substr($name, 0, 32), CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());
    }

    /**
     * It finds no account: it does not declare that it finds one.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): string|Refusal|null
    {
        return null;
    }

    /**
     * Its one destination, the notice board, which keeps an announcement in its pin.
     */
    #[\Override]
    public function listDestinations(): MessageDestinationList
    {
        return new MessageDestinationList([new MessageDestination(self::BOARD, self::BOARD_NAME, false, self::BOARD_MOST)]);
    }

    /**
     * The text the notice board's file holds; the empty string where there is none.
     *
     * @param  string  $channelId  The chat channel's id.
     * @return string|Refusal A refusal with code `channelUnsupported` for any other destination, and `unavailable` when the folder is not set.
     */
    #[\Override]
    public function getDescription(string $channelId): string|Refusal
    {
        $file = $this->boardFile($channelId);
        if ($file instanceof Refusal) {
            return $file;
        }

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /**
     * Write a text in the notice board's file, and answer what it then holds.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $text  The whole text.
     * @return string|Refusal A refusal with code `channelUnsupported` for any other destination or a text over the
     *                        most, and `unavailable` when the folder is not set or cannot be written.
     */
    #[\Override]
    public function setDescription(string $channelId, string $text): string|Refusal
    {
        $file = $this->boardFile($channelId);
        if ($file instanceof Refusal) {
            return $file;
        }
        if (mb_strlen($text) > self::BOARD_MOST) {
            return new Refusal(RefusalCode::ChannelUnsupported, 'The notice board holds at most '.self::BOARD_MOST.' characters.', 'The text is longer than the destination holds.');
        }
        if (file_put_contents($file, $text) === false) {
            return new Refusal(RefusalCode::Unavailable, 'The development transport could not write the notice board.', 'The folder of the DevelopmentMail plugin could not be written.');
        }

        return (string) file_get_contents($file);
    }

    /**
     * The notice board's file, for the notice board alone.
     *
     * @param  string  $destination  The destination's id.
     */
    private function boardFile(string $destination): string|Refusal
    {
        if ($destination !== self::BOARD) {
            return new Refusal(RefusalCode::ChannelUnsupported, 'The development transport keeps no such destination.', 'It keeps the notice board alone.');
        }
        $folder = $this->folder();
        if ($folder === null) {
            return new Refusal(RefusalCode::Unavailable, 'The development transport has no folder to write to.', 'Set the folder setting of the DevelopmentMail plugin to a folder the server can write.');
        }

        return $folder.'/'.self::BOARD_FILE;
    }

    /**
     * The folder messages are written to, when it is set, exists and can be written.
     */
    private function folder(): ?string
    {
        $folder = $this->context->settings->text(self::FOLDER_SETTING);
        if ($folder === null || trim($folder) === '' || ! is_dir($folder) || ! is_writable($folder)) {
            return null;
        }

        return rtrim($folder, '/');
    }

    /**
     * A message as its file holds it.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    private static function contents(OutgoingMessage $message): string
    {
        return 'Channel: '.$message->channel->value."\n"
            .($message->to->isDestination() ? 'To the destination: '.$message->to->destination : 'To: '.$message->to->address)."\n"
            .'Subject: '.($message->subject ?? '')."\n"
            .($message->unsubscribeUrl === null ? '' : 'List-Unsubscribe: <'.$message->unsubscribeUrl.">\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\n")
            ."\n".$message->text."\n";
    }
}
