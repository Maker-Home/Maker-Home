<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Channels;

use App\Http\Resources\Channels\AutomaticChannel;
use App\Models\Channels\AutomaticChannel as AutomaticChannelRecord;
use App\Services\Channels\ChannelAnswers;

/**
 * Read an automatic channel (docs/design.md SLK-4): the channel at its chat plugin, the set of people it
 * follows, whether leaving the set removes a person, and how its last run went. A page that shows one
 * channel reads it when it opens.
 */
final readonly class ReadAutomaticChannel
{
    /**
     * @param  ChannelAnswers  $answers  The answer.
     */
    public function __construct(private ChannelAnswers $answers) {}

    /**
     * The channel.
     *
     * @param  AutomaticChannelRecord  $automaticChannelId  The channel the path named.
     */
    public function __invoke(AutomaticChannelRecord $automaticChannelId): AutomaticChannel
    {
        return $this->answers->one($automaticChannelId);
    }
}
