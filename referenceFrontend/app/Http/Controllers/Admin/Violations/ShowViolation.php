<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/violations/{violationId}`: one violation's page, which is its form (docs/design.md VIO-2, VIO-7,
 * VIO-8, VIO-10, D317, readViolation), laid out as a record's page is, under its head: the type and the day it
 * happened as the title, its status beside it, Save for the form, and More with Withdraw, which opens its form
 * in a modal ({@see ShowWithdrawViolation}). Opened from the Violations list, its head steps through that list
 * ({@see Stepping}, with readViolationNeighbors asked once the violation is given) and Back leads to the list
 * as it was paged; opened from another page of the admin screens, Back alone leads there ({@see OpenedFrom});
 * opened any other way, Back alone leads to the list.
 *
 * Three sections. What happened holds the form, which the head's Save sends ({@see ChangeViolation}): what
 * happened, the words for the person, what follows, where and the links to evidence. Evidence
 * holds the files, each with its type, size and day, to read, and Remove, behind its "are you sure"; Add in the
 * card's head opens the file chooser and sends the file as it is chosen. Review holds the board's words with
 * who and when, or, for a violation that counts, Review, which opens its form in a modal
 * ({@see ShowReviewViolation}), and its card Record says who recorded it and when, whether the person was told,
 * and for a withdrawn one who withdrew it, when and why. The head says the person, the points and until when
 * it counts. For a person who may not change
 * violations every field, Save, Add and Remove are drawn disabled with the kit's sentence; Withdraw and Review
 * each by their own permission. A withdrawn violation is read only: its fields are drawn read-only and it has
 * no Save, no Withdraw, no Add and no Remove. Drawn after a refusal of Save, the form holds what was typed and
 * the tag it was sent with.
 *
 * The page reads the violation, the organization, the areas and the tools together, then the person's name
 * and, where the address carries the list, the neighbors.
 */
final readonly class ShowViolation
{
    /** The page's title where the violation cannot be read. */
    public const string TITLE = 'Violation';

    /** The form's name, as its refusal names it. */
    public const string FORM = 'changeViolation';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'violationForm';

    /** The part that holds the form. */
    public const string FORM_PART = 'violationDetails';

    /** The form of a file added, as its refusal names it. */
    public const string FILE_FORM = 'violationFile';

    /** The form of a file removed, as its refusal names it. */
    public const string REMOVE_FORM = 'removeViolationFile';

    /** The parts Save and Discard redraw: the head and the part that holds the form. */
    public const string DETAILS = 'violationHead '.self::FORM_PART;

    /** The parts a file added or removed redraws: the head, whose version tag it moves, and the files. */
    public const string FILES = 'violationHead violationFiles';

    /** The parts Withdraw and Review redraw: the head, the form, the files, the review and the record. */
    public const string WHOLE = 'violationHead '.self::FORM_PART.' violationFiles violationReview violationRecord';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first, and what they may do.
     * @param  ApiPool  $pool  The page's reads sent together.
     * @param  OrganizationTime  $time  The organization, read with them for its time zone.
     * @param  ViolationPlaces  $places  The areas and tools of Where.
     * @param  IdempotencyKeys  $keys  The key Add sends.
     * @param  AdminResponses  $pages  The page when the API refuses the violation.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private ViolationPlaces $places,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address and what the last sending of a form left.
     * @param  string  $violationId  The violation's id, from the path.
     */
    public function __invoke(Request $request, string $violationId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $asked = $this->pool->readViolation($violationId);
        $this->time->ask();
        $this->places->ask();
        $violation = $asked->answer();
        if ($violation instanceof Refusal) {
            return $this->pages->refusedPage($violation, 'readViolation', self::TITLE);
        }
        // The person's name and the neighbors are read together, once the violation is given.
        $person = $this->pool->readPerson($violation->personId);
        $asked = $this->stepping->ask($request, ViolationList::ROUTE, ViolationList::OPERATION, $violationId, 'admin.violations.show', 'violationId');
        $this->pool->send();
        $steps = $this->stepping->drawn($asked);
        $named = $person->answer();

        return new Response($this->views->make('admin.violations.show', [
            'violation' => $violation,
            'title' => $violation->violationType->name.', '.$this->time->showDay($violation->occurredAt),
            'personName' => $named instanceof Refusal ? null : $named->displayName,
            'places' => $this->places->options($violation),
            'fromList' => OpenedFrom::kept($request),
            'steps' => $steps ?? OpenedFrom::backAlone($request, $this->urls->route(ViolationList::ROUTE), ListViolations::TITLE),
            'etag' => RecordTags::forForm($request, self::FORM, $violation->etag),
            'fileKey' => $this->keys->forForm($request, self::FILE_FORM),
            'saveWhyOff' => $this->access->mayCall('changeViolation') ? null : NoPermission::WORDS,
        ])->render());
    }
}
