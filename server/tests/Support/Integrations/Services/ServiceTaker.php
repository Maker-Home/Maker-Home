<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Services;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\MailerFactory;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Backups\ApplicationFolders;
use App\Support\Refusal;
use Illuminate\Http\Client\Factory;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * A plugin for the test of what a plugin is given (docs/design.md SEC-25): it takes every service a
 * plugin may take, and keeps each where the test reads it, by the name the list gives it. It needs
 * nothing of its context, so it takes none.
 */
final readonly class ServiceTaker implements MessageTransportInterface
{
    /**
     * @param  ClockInterface  $clock  The clock.
     * @param  LoggerInterface  $log  The log.
     * @param  OutboundHttp  $outbound  The checked call out.
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  ApplicationFolders  $folders  The application's folders.
     * @param  DeliveryReports  $reports  The taker of delivery reports.
     * @param  MailerFactory  $mailers  Creates a mailer.
     * @param  TextReplies  $replies  The taker of replies to texts.
     * @param  MessageReplies  $messageReplies  The handler of replies to messages.
     * @param  ServicesGiven  $given  Where the test reads them; a class of the test's own, given by the container.
     */
    public function __construct(
        ClockInterface $clock,
        LoggerInterface $log,
        OutboundHttp $outbound,
        Factory $http,
        ApplicationFolders $folders,
        DeliveryReports $reports,
        MailerFactory $mailers,
        TextReplies $replies,
        MessageReplies $messageReplies,
        ServicesGiven $given,
    ) {
        $given->services = [
            ClockInterface::class => $clock,
            LoggerInterface::class => $log,
            OutboundHttp::class => $outbound,
            Factory::class => $http,
            ApplicationFolders::class => $folders,
            DeliveryReports::class => $reports,
            MailerFactory::class => $mailers,
            TextReplies::class => $replies,
            MessageReplies::class => $messageReplies,
        ];
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'It took what it was given.');
    }

    /**
     * It carries nothing.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): Refusal
    {
        return new Refusal(RefusalCode::ChannelUnsupported, 'It carries nothing.', 'The plugin is a test of what it is given.');
    }

    /**
     * It finds no account.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): string|Refusal|null
    {
        return null;
    }
}
