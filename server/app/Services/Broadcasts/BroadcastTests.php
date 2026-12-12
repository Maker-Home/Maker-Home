<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\Notifications\SuppressionList;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\WordingVersion;
use App\Models\Broadcasts\Broadcast;
use App\Models\People\Person;
use App\Services\Notifications\Destinations;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\MessageTransports;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\Recipient;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;

/**
 * A broadcast's test, which an admin sends to themselves and to nobody else (docs/design.md MSG-4, D201, R81):
 * one version, by the first channel that carries it and reaches the admin, made exactly as its recipients
 * will get it. The long version goes by email; the short version by text where the admin may be texted,
 * and otherwise as a chat message to them. It is recorded as a test of the broadcast on the admin's own page,
 * counts toward no cap and toward no result, and is tried once.
 */
final readonly class BroadcastTests
{
    /**
     * @param  Destinations  $destinations  Where the admin is reached on each channel.
     * @param  SuppressionList  $doNotSend  The addresses nothing goes to.
     * @param  MessageTransports  $transports  Whether a transport carries the channel.
     * @param  MessageRecords  $records  Records the test.
     * @param  BroadcastHandOver  $handOver  Hands it over.
     * @param  PublicIdGenerator  $ids  What makes each test a message of its own.
     */
    public function __construct(
        private Destinations $destinations,
        private SuppressionList $doNotSend,
        private MessageTransports $transports,
        private MessageRecords $records,
        private BroadcastHandOver $handOver,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Send the test.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  Person  $admin  The admin it goes to.
     * @param  WordingVersion  $version  The version tested.
     * @return true|Refusal A refusal with code `invalidArgument` for a version not written yet; `channelUnsupported`
     *                      when the admin has no working address on a channel that carries the version, or
     *                      no transport carries it; `unavailable` when the transport could not take it now.
     */
    public function send(Broadcast $broadcast, Person $admin, WordingVersion $version): true|Refusal
    {
        $written = $version->hasSubject() ? $broadcast->subject !== null && $broadcast->body !== null : $broadcast->short_body !== null;
        if (! $written) {
            return StandardRefusals::invalidArgument(['version' => "The {$version->value} version of the broadcast is not written yet."]);
        }
        $recipient = Recipient::person($admin);
        $candidates = $version->hasSubject() ? [Channel::Email] : [Channel::Text, Channel::ChatDirectMessage];
        foreach ($candidates as $channel) {
            $destination = $this->destinations->for($channel, $recipient);
            if ($destination === null || ($channel === Channel::Email && $this->doNotSend->listSuppressed([(string) $destination->address]) !== [])) {
                continue;
            }
            if ($this->transports->for($channel, $destination) === null) {
                continue;
            }
            $message = $this->records->record(null, $recipient, $channel, $destination, [], hash('sha256', implode("\n", ['broadcastTest', $broadcast->public_id, $this->ids->next()->value])), true, $broadcast->id);

            return $this->handOver->handOverTest($message, $broadcast);
        }

        return new Refusal(RefusalCode::ChannelUnsupported, 'You have no working address on a channel that carries this version.', 'The caller has no address that is not on the do-not-send list on a channel to a person that carries the version, or no transport carries it.');
    }
}
