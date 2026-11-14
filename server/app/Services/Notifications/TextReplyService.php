<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\TextReplies;
use App\Contracts\SettingsReader;
use App\Support\Notifications\TextSettings;
use Psr\Log\LoggerInterface;

/**
 * What a reply to a text means (docs/design.md MSG-9): the core's taker of the replies a text transport
 * hears of. A STOP withdraws every consent standing at the number it came from, in one transaction, so
 * the next message to that person goes by no text; a HELP changes nothing. Each is answered with the
 * words the settings give, for the transport to send back.
 */
final readonly class TextReplyService implements TextReplies
{
    /**
     * @param  TextConsentBook  $consents  The consents.
     * @param  SettingsReader  $settings  The words a reply is answered with.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private TextConsentBook $consents,
        private SettingsReader $settings,
        private LoggerInterface $log,
    ) {}

    /**
     * Withdraw the consents at the number, and answer with the words that confirm it.
     *
     * @param  string  $from  The number it came from.
     */
    #[\Override]
    public function stop(string $from): string
    {
        $ended = $this->consents->stopAt($from);
        $this->log->info('A reply of stop was taken', ['consentsWithdrawn' => $ended]);

        return $this->settings->text(TextSettings::STOP_REPLY);
    }

    /**
     * Answer with the words of help.
     *
     * @param  string  $from  The number it came from.
     */
    #[\Override]
    public function help(string $from): string
    {
        $this->log->info('A reply of help was answered');

        return $this->settings->text(TextSettings::HELP_REPLY);
    }
}
