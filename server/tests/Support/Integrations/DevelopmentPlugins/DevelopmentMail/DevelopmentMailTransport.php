<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\DevelopmentPlugins\DevelopmentMail;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\SharedPlacePoster;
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
 * shared place it is handed, and has no settings of places, so it lists none a post may go to.
 */
final readonly class DevelopmentMailTransport implements MessageTransportInterface, SharedPlacePoster
{
    /** The setting that names the folder. */
    public const string FOLDER_SETTING = 'folder';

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
    public function selfTest(): SelfTestOutcome
    {
        $folder = $this->folder();

        return $folder === null
            ? new SelfTestOutcome(false, 'The folder is not set, does not exist or cannot be written.')
            : new SelfTestOutcome(true, 'Messages are written to the folder.');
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
     * @param  string  $emailAddress  The address.
     */
    #[\Override]
    public function accountFor(string $emailAddress): string|Refusal|null
    {
        return null;
    }

    /**
     * It lists no place a post may go to: it has no settings of places.
     *
     * @return list<MessagePlace>
     */
    #[\Override]
    public function listPostPlaces(): array
    {
        return [];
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
            .($message->to->isPlace() ? 'To the shared place: '.$message->to->place : 'To: '.$message->to->address)."\n"
            .'Subject: '.($message->subject ?? '')."\n"
            .($message->unsubscribeAddress === null ? '' : 'List-Unsubscribe: <'.$message->unsubscribeAddress.">\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\n")
            ."\n".$message->text."\n";
    }
}
