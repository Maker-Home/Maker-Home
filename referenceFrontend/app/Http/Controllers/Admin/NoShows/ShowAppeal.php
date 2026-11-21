<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\NoShowAppealStatus;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationBlock;
use App\ApiClient\RegistrationBlockStatus;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/noShows/appeals/{noShowAppealId}`: one appeal of a no-show (docs/design.md EVT-22,
 * readNoShowAppeal), which the queue's item Appeal leads to: the person, linked, the class and the day it
 * ended, the person's reason and the appeal's status, and the person's history beside it
 * ({@see NoShowHistory}), drawn by the Block page's own tables. An appeal that waits offers Excuse, the
 * no-show's own; End block, while the block it called for holds; and Decline, a box that asks the reason,
 * sending its own idempotency key. Each is drawn disabled for a person who may not decide blocks, in the
 * page's own words. A refusal of the appeal is the refused page. Where the person may act on an appeal that
 * waits, the registration of its no-show is read (readEventRegistration), and the facts say the no-show it
 * decides on: whether it counts, with its step, and any excuse; Excuse carries that read's version tag. The
 * block that holds is read too (readRegistrationBlock), so End block carries its tag ({@see RecordTags}). A
 * refused read draws its box with none and its facts not at all.
 */
final readonly class ShowAppeal
{
    /** The page's title where the appeal cannot be read. */
    public const string TITLE = 'Appeal';

    /** What a control says it lacks, for a person who may not decide blocks. */
    public const string NO_PERMISSION = 'You need permission to decide blocks.';

    /**
     * The parts Excuse, End block and Decline redraw in place (public/assets/parts.js): the head with its
     * acts and their refusal, the appeal's facts with its status, and the history, which shows the no-show
     * and the block.
     */
    public const string WHOLE = 'appealHead appealFacts '.NoShowHistory::PART;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  NoShowHistory  $history  The person's no-shows and blocks.
     * @param  IdempotencyKeys  $keys  The key Decline sends.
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
     * @param  string  $noShowAppealId  The appeal's id, from the path.
     */
    public function __invoke(Request $request, string $noShowAppealId): Response
    {
        $appeal = $this->api->readNoShowAppeal($noShowAppealId);
        if ($appeal instanceof Refusal) {
            return $this->pages->refusedPage($appeal, 'readNoShowAppeal', self::TITLE);
        }
        $acts = $this->access->holds(PermissionKey::EventsRegistrationBlockDecide) && $appeal->status === NoShowAppealStatus::Pending;
        $registration = $acts ? $this->api->readEventRegistration($appeal->registration->id) : null;
        $block = $acts && $appeal->block !== null && $appeal->block->status === RegistrationBlockStatus::Active ? $this->api->readRegistrationBlock($appeal->block->id) : null;

        return new Response($this->views->make('admin.noShows.appeal', [
            'appeal' => $appeal,
            ...$this->history->of($appeal->person->id, FormInput::query($request, NoShowHistory::CURSOR)),
            'mayDecide' => $this->access->holds(PermissionKey::EventsRegistrationBlockDecide),
            'noShowRead' => $registration instanceof Registration ? $registration : null,
            'blockTag' => $block instanceof RegistrationBlock ? $block->etag : null,
            'declineKey' => $this->keys->forForm($request, NoShowForms::DECLINE_APPEAL),
            'zone' => $this->time->zone(),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
