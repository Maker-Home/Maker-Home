<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\PersonNoShowList;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationBlockList;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the No-shows history of a block's page and of a person's No-shows card draws (docs/design.md
 * EVT-21): a page of the person's no-shows, the newest class first (listPersonNoShows), and the person's
 * blocks (listRegistrationBlocks by the person). Each read is its refusal, as the page shows it, where it
 * was refused, so that the rest of the page is still drawn.
 */
final readonly class NoShowHistory
{
    /** The query's name of the no-shows' cursor. */
    public const string CURSOR = 'noShowsCursor';

    /**
     * The part that holds the history, both tables with the refusal of a row's form, which a row's
     * Excuse, Clear excuse and End block redraw in place (public/assets/parts.js), and the no-shows'
     * pager with it. A page draws one history, so the id is the same on both.
     */
    public const string PART = 'noShowHistory';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The person's no-shows and blocks.
     *
     * @param  string  $personId  The person.
     * @param  ?string  $cursor  The cursor of the page of no-shows asked for; null for the first.
     * @return array{noShows: PersonNoShowList|ShownRefusal, blocks: RegistrationBlockList|ShownRefusal}
     */
    public function of(string $personId, ?string $cursor): array
    {
        $noShows = $this->api->listPersonNoShows($personId, $cursor, returnTotalSize: true);
        $blocks = $this->api->listRegistrationBlocks(personId: $personId);

        return [
            'noShows' => $noShows instanceof Refusal ? $this->refusals->forPerson($noShows, 'listPersonNoShows') : $noShows,
            'blocks' => $blocks instanceof Refusal ? $this->refusals->forPerson($blocks, 'listRegistrationBlocks') : $blocks,
        ];
    }
}
