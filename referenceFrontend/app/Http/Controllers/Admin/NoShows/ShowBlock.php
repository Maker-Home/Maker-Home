<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/no-shows/{registrationBlockId}`: one block from registering for missed classes
 * (docs/design.md EVT-21, ADM-1, readRegistrationBlock), with the person's history beside it
 * ({@see NoShowHistory}): a page of their no-shows, its cursor in the query, and their blocks. A block that
 * waits offers Approve and Decline, each sending its own idempotency key; one that holds offers End block; a
 * no-show offers Excuse or Clear excuse. Each is drawn disabled for a person who may not make its call. A
 * refusal of the block is the refused page; one of the history's reads is shown in place of its table, and
 * costs that table alone.
 *
 * The block has no field of its own, so its page stands under the record head with no Save: its one main act,
 * Approve for a block that waits and End block for one that holds, stands where Save would, and Decline in
 * More. Opened from the list of blocks, whose address its link carries ({@see BlockList}), it steps through
 * the list (readRegistrationBlockNeighbors). Opened from another page of the admin screens, as a person's or
 * an appeal's, Back alone leads there, its address kept ({@see OpenedFrom}); opened any other way, Back alone
 * leads to the list of blocks.
 */
final readonly class ShowBlock
{
    /** The page's title where the block cannot be read. */
    public const string TITLE = 'Block';

    /**
     * The parts Approve, Decline and End block redraw in place (public/assets/parts.js): the head with its
     * acts, the refusal of one under it, the block's facts, and the history, whose Blocks table shows the
     * block.
     */
    public const string WHOLE = 'blockHead blockActs blockFacts '.NoShowHistory::PART;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  NoShowHistory  $history  The person's no-shows and blocks.
     * @param  IdempotencyKeys  $keys  The keys Approve and Decline send.
     * @param  OrganizationTime  $time  The organization's time zone, which a day is shown in.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list of blocks, for Back alone.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiClient $api,
        private AdminResponses $pages,
        private NoShowHistory $history,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Factory $views,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of a form left, the no-shows' cursor and
     *                            the address it was opened from in `from`.
     * @param  string  $registrationBlockId  The block's id, from the path.
     */
    public function __invoke(Request $request, string $registrationBlockId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $block = $this->api->readRegistrationBlock($registrationBlockId);
        if ($block instanceof Refusal) {
            return $this->pages->refusedPage($block, 'readRegistrationBlock', self::TITLE);
        }

        return new Response($this->views->make('admin.noShows.show', [
            'block' => $block,
            ...$this->history->of($block->person->id, FormInput::query($request, NoShowHistory::CURSOR)),
            // The neighbors are read once the block is given, and only where the list of blocks opened it.
            'steps' => $this->stepping->steps($request, BlockList::ROUTE, BlockList::OPERATION, $registrationBlockId, 'admin.noShows.show', 'registrationBlockId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(BlockList::ROUTE), ListBlocks::TITLE),
            'kept' => OpenedFrom::kept($request),
            'approveKey' => $this->keys->forForm($request, NoShowForms::APPROVE),
            'declineKey' => $this->keys->forForm($request, NoShowForms::DECLINE),
            'zone' => $this->time->zone(),
        ])->render());
    }
}
