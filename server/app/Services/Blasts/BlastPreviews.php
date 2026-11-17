<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Http\Resources\Blasts\BlastPreview;
use App\Http\Resources\Blasts\BlastPreviewMessage;
use App\Models\Blasts\Blast;
use App\Support\Blasts\BlastLongVersion;

/**
 * A blast as its recipients will get it (docs/design.md MSG-4, MSG-5, D201): for each channel it goes by,
 * the message made as the send makes it, from the saved versions or from versions not yet saved, and how
 * many it would go to now. Nothing is sent and nothing is kept, and no link is made: in an email's place of
 * the link each recipient is given of their own, a sentence says so.
 */
final readonly class BlastPreviews
{
    /**
     * @param  BlastWords  $words  What each message says.
     * @param  BlastAudience  $audience  How many each channel goes to now.
     */
    public function __construct(
        private BlastWords $words,
        private BlastAudience $audience,
    ) {}

    /**
     * The preview.
     *
     * @param  Blast  $blast  The blast.
     * @param  ?BlastLongVersion  $longVersion  A long version not yet saved; null for the saved one.
     * @param  ?string  $shortBody  A short version not yet saved; null for the saved one.
     */
    public function of(Blast $blast, ?BlastLongVersion $longVersion, ?string $shortBody): BlastPreview
    {
        $channels = $blast->channels();
        $counts = $this->audience->counts($blast, $channels);
        $long = $longVersion ?? ($blast->subject !== null && $blast->body !== null ? new BlastLongVersion($blast->subject, $blast->body) : null);
        $short = $shortBody ?? $blast->short_body;
        $messages = [];
        foreach ($channels as $channel) {
            $body = $channel === BlastChannel::Email ? $long?->body : $short;
            $made = $body === null ? null : $this->words->message($channel, $long?->subject, $body, null);
            $messages[] = new BlastPreviewMessage($channel, $channel === BlastChannel::Email ? $made?->subject : null, $made?->text, $counts[$channel->value] ?? 0);
        }

        return new BlastPreview($messages);
    }
}
