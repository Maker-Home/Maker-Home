<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/noShows/{registrationBlockId}`: one block from registering for missed classes
 * (docs/design.md EVT-21, readRegistrationBlock), with the person's history beside it ({@see NoShowHistory}):
 * a page of their no-shows, its cursor in the query, and their blocks. A block that waits offers Approve
 * and Decline, each sending its own idempotency key; one that holds offers End block; a no-show offers
 * Excuse or Clear excuse. Each is drawn disabled for a person who may not decide blocks. A refusal of the
 * block is the refused page; one of the history's reads is shown in place of its table.
 */
final readonly class ShowBlock
{
    /** The page's title where the block cannot be read. */
    public const string TITLE = 'Block';

    /**
     * The parts Approve, Decline and End block redraw in place (public/assets/parts.js): the head with its
     * acts and their refusal, the block's facts, and the history, whose Blocks table shows the block.
     */
    public const string WHOLE = 'blockHead blockFacts '.NoShowHistory::PART;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  NoShowHistory  $history  The person's no-shows and blocks.
     * @param  IdempotencyKeys  $keys  The keys Approve and Decline send.
     * @param  OrganizationTime  $time  The organization's time zone, which a day is shown in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private NoShowHistory $history,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of a form left and the no-shows' cursor.
     * @param  string  $registrationBlockId  The block's id, from the path.
     */
    public function __invoke(Request $request, string $registrationBlockId): Response
    {
        $block = $this->api->readRegistrationBlock($registrationBlockId);
        if ($block instanceof Refusal) {
            return $this->pages->refusedPage($block, 'readRegistrationBlock', self::TITLE);
        }

        return new Response($this->views->make('admin.noShows.show', [
            'block' => $block,
            ...$this->history->of($block->person->id, FormInput::query($request, NoShowHistory::CURSOR)),
            'mayDecide' => $this->access->holds(PermissionKey::EventsRegistrationBlockDecide),
            'approveKey' => $this->keys->forForm($request, NoShowForms::APPROVE),
            'declineKey' => $this->keys->forForm($request, NoShowForms::DECLINE),
            'zone' => $this->time->zone(),
        ])->render());
    }
}
