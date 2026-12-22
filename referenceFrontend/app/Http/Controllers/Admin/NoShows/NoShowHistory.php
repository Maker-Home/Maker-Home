<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\PersonNoShowList;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationBlockList;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the No-shows history of a block's page and of a person's No-shows card draws (docs/design.md
 * EVT-21): a page of the person's no-shows, the newest class first (listPersonNoShows), and the person's
 * blocks (listRegistrationBlocks by the person). Each read is its refusal, as the page shows it, where it
 * was refused, so that the rest of the page is still drawn. A page that reads several things at once asks
 * for both with its other reads ({@see self::ask()}) and draws them from those calls ({@see self::drawn()});
 * a page that has the no-shows already, as the person's page has them with the person, asks for the blocks
 * alone ({@see self::askBlocks()}) and draws the two together ({@see self::drawnWith()}).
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
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     */
    public function __construct(
        private ApiPool $pool,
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
        return $this->drawn($this->ask($personId, $cursor));
    }

    /**
     * Ask, in the request's pool, for the page of the person's no-shows and for their blocks. It sends nothing.
     *
     * @param  string  $personId  The person.
     * @param  ?string  $cursor  The cursor of the page of no-shows asked for; null for the first.
     * @return array{noShows: PendingCall<PersonNoShowList>, blocks: PendingCall<RegistrationBlockList>}
     */
    public function ask(string $personId, ?string $cursor): array
    {
        return [
            'noShows' => $this->pool->listPersonNoShows($personId, $cursor, returnTotalSize: true),
            'blocks' => $this->pool->listRegistrationBlocks(personId: $personId),
        ];
    }

    /**
     * The person's no-shows and blocks, from what {@see self::ask()} asked.
     *
     * @param  array{noShows: PendingCall<PersonNoShowList>, blocks: PendingCall<RegistrationBlockList>}  $asked  What was asked.
     * @return array{noShows: PersonNoShowList|ShownRefusal, blocks: RegistrationBlockList|ShownRefusal}
     */
    public function drawn(array $asked): array
    {
        $noShows = $asked['noShows']->answer();
        $blocks = $asked['blocks']->answer();

        return [
            'noShows' => $noShows instanceof Refusal ? $this->refusals->forPerson($noShows, 'listPersonNoShows') : $noShows,
            'blocks' => $blocks instanceof Refusal ? $this->refusals->forPerson($blocks, 'listRegistrationBlocks') : $blocks,
        ];
    }

    /**
     * Ask, in the request's pool, for the person's blocks alone. It sends nothing.
     *
     * @param  string  $personId  The person.
     * @return PendingCall<RegistrationBlockList>
     */
    public function askBlocks(string $personId): PendingCall
    {
        return $this->pool->listRegistrationBlocks(personId: $personId);
    }

    /**
     * The person's no-shows as the page has them, and their blocks from what {@see self::askBlocks()} asked.
     *
     * @param  PersonNoShowList|ShownRefusal  $noShows  The page of no-shows, or its refusal fit to show.
     * @param  PendingCall<RegistrationBlockList>|RegistrationBlockList  $blocks  The read of the blocks, or the blocks as the person's read gave them.
     * @return array{noShows: PersonNoShowList|ShownRefusal, blocks: RegistrationBlockList|ShownRefusal}
     */
    public function drawnWith(PersonNoShowList|ShownRefusal $noShows, PendingCall|RegistrationBlockList $blocks): array
    {
        $result = $blocks instanceof PendingCall ? $blocks->answer() : $blocks;

        return ['noShows' => $noShows, 'blocks' => $result instanceof Refusal ? $this->refusals->forPerson($result, 'listRegistrationBlocks') : $result];
    }
}
