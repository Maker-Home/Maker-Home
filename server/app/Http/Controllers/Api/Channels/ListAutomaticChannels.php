<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Channels;

use App\Http\Requests\Channels\ListAutomaticChannelsRequest;
use App\Http\Resources\Channels\AutomaticChannel;
use App\Services\Channels\AutomaticChannels;
use App\Services\Channels\ChannelAnswers;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the automatic channels (docs/design.md SLK-4): the Channels page reads it, and a course's page
 * reads those of its set. By name, each with the set it follows and how its last run went.
 */
final readonly class ListAutomaticChannels
{
    /**
     * @param  AutomaticChannels  $channels  The channels.
     * @param  ChannelAnswers  $answers  Each row.
     */
    public function __construct(
        private AutomaticChannels $channels,
        private ChannelAnswers $answers,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListAutomaticChannelsRequest  $request  The filters and the page.
     * @return Page<AutomaticChannel>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListAutomaticChannelsRequest $request): Page|Refusal
    {
        $page = $this->channels->page($request->page(), $request->set(), $request->recordId());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->many($page->items), $page->nextCursor);
    }
}
