<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiPool;
use App\ApiClient\NoShowAppealStatus;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationBlock;
use App\ApiClient\RegistrationBlockStatus;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/noShows/appeals/{noShowAppealId}`: one appeal of a no-show (docs/design.md EVT-22,
 * readNoShowAppeal), which the queue's item Appeal leads to: the person, linked, the class and the day it
 * ended, the person's reason and the appeal's status, and the person's history beside it
 * ({@see NoShowHistory}), drawn by the Block page's own tables. An appeal that waits offers Excuse, the
 * no-show's own; End block, while the block it called for holds; and Decline, a box that asks the reason,
 * sending its own idempotency key. Each is drawn disabled for a person who may not make its call, in the
 * kit's words. A refusal of the appeal is the refused page. Where the person may act on an appeal that
 * waits, the registration of its no-show is read (readEventRegistration), and the facts say the no-show it
 * decides on: whether it counts, with its step, and any excuse; Excuse carries that read's version tag. The
 * block that holds is read too (readRegistrationBlock), so End block carries its tag ({@see RecordTags}). A
 * refused read draws its box with none and its facts not at all.
 *
 * The appeal has no field of its own, so its page stands under the record head with no Save: Excuse, which
 * grants it, stands where Save would, and End block and Decline in More. No list holds appeals, so the head
 * draws Back alone: to the page of the admin screens it was opened from, as its block's, its person's or the
 * queue's, its address kept ({@see OpenedFrom}); opened any other way, to the block its no-show called for, or
 * to the person where it called for none.
 */
final readonly class ShowAppeal
{
    /** The page's title where the appeal cannot be read. */
    public const string TITLE = 'Appeal';

    /**
     * The parts Excuse, End block and Decline redraw in place (public/assets/parts.js): the head with its
     * acts, the refusal of one under it, the appeal's facts with its status, and the history, which shows the
     * no-show and the block.
     */
    public const string WHOLE = 'appealHead appealActs appealFacts '.NoShowHistory::PART;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  NoShowHistory  $history  The person's no-shows and blocks.
     * @param  IdempotencyKeys  $keys  The key Decline sends.
     * @param  OrganizationTime  $time  The organization's time zone, which a day is shown in.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The block's or the person's page, for Back alone.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private NoShowHistory $history,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of a form left, the no-shows' cursor and
     *                            the address it was opened from in `from`.
     * @param  string  $noShowAppealId  The appeal's id, from the path.
     */
    public function __invoke(Request $request, string $noShowAppealId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $appeal = $this->pool->readNoShowAppeal($noShowAppealId)->answer();
        if ($appeal instanceof Refusal) {
            return $this->pages->refusedPage($appeal, 'readNoShowAppeal', self::TITLE);
        }
        $waits = $appeal->status === NoShowAppealStatus::Pending;
        $registration = $waits && $this->access->mayCall('excuseNoShow') && $this->access->mayCall('readEventRegistration') ? $this->pool->readEventRegistration($appeal->registration->id)->answer() : null;
        $block = $waits && $this->access->mayCall('endRegistrationBlock') && $this->access->mayCall('readRegistrationBlock') && $appeal->block !== null && $appeal->block->status === RegistrationBlockStatus::Active ? $this->pool->readRegistrationBlock($appeal->block->id)->answer() : null;

        return new Response($this->views->make('admin.noShows.appeal', [
            'appeal' => $appeal,
            ...$this->history->of($appeal->person->id, FormInput::query($request, NoShowHistory::CURSOR)),
            'noShowRead' => $registration instanceof Registration ? $registration : null,
            'blockTag' => $block instanceof RegistrationBlock ? $block->etag : null,
            'steps' => $appeal->block !== null
                ? OpenedFrom::backAlone($request, $this->urls->route('admin.noShows.show', ['registrationBlockId' => $appeal->block->id]), 'the block')
                : OpenedFrom::backAlone($request, $this->urls->route('admin.people.show', ['personId' => $appeal->person->id]), $appeal->person->name),
            'kept' => OpenedFrom::kept($request),
            'declineKey' => $this->keys->forForm($request, NoShowForms::DECLINE_APPEAL),
            'zone' => $this->time->zone(),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
