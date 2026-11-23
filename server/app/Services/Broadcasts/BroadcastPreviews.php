<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Http\Resources\Broadcasts\BroadcastPreview;
use App\Http\Resources\Broadcasts\BroadcastPreviewMessage;
use App\Models\Broadcasts\Broadcast;
use App\Support\Broadcasts\BroadcastLongVersion;

/**
 * A broadcast as its recipients will get it (docs/design.md MSG-4, MSG-5, D201): for each channel it goes by,
 * the message made as the send makes it, from the saved versions or from versions not yet saved, and how
 * many it would go to now. Nothing is sent and nothing is kept, and no link is made: in an email's place of
 * the link each recipient is given of their own, a sentence says so.
 */
final readonly class BroadcastPreviews
{
    /**
     * @param  BroadcastWords  $words  What each message says.
     * @param  BroadcastAudience  $audience  How many each channel goes to now.
     */
    public function __construct(
        private BroadcastWords $words,
        private BroadcastAudience $audience,
    ) {}

    /**
     * The preview.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  ?BroadcastLongVersion  $longVersion  A long version not yet saved; null for the saved one.
     * @param  ?string  $shortBody  A short version not yet saved; null for the saved one.
     */
    public function of(Broadcast $broadcast, ?BroadcastLongVersion $longVersion, ?string $shortBody): BroadcastPreview
    {
        $channels = $broadcast->channels();
        $counts = $this->audience->counts($broadcast, $channels);
        $long = $longVersion ?? ($broadcast->subject !== null && $broadcast->body !== null ? new BroadcastLongVersion($broadcast->subject, $broadcast->body) : null);
        $short = $shortBody ?? $broadcast->short_body;
        $messages = [];
        foreach ($channels as $channel) {
            $body = $channel === BroadcastChannel::Email ? $long?->body : $short;
            $made = $body === null ? null : $this->words->message($channel, $long?->subject, $body, null);
            $messages[] = new BroadcastPreviewMessage($channel, $channel === BroadcastChannel::Email ? $made?->subject : null, $made?->text, $counts[$channel->value] ?? 0);
        }

        return new BroadcastPreview($messages);
    }
}
