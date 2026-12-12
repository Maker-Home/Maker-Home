<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\PersonSections;
use App\Support\Admin\ViolationWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/violations/review`: Review on the Tally of a person's Violations tab
 * (docs/design.md VIO-5, reviewViolation): the form of a review of their newest counting violation, the one the
 * board's task reads, found as the first that counts on the person's list, the newest that happened first. It
 * is opened in a modal and leads back to the person's page ({@see ViolationModals}). Where nothing of theirs
 * counts, the form says so and has no field.
 */
final readonly class ShowReviewNewestViolation
{
    /** The most violations read to find it: one page of the list. */
    private const int VIOLATIONS = 100;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The page's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, which the line's day is in.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  UrlGenerator  $urls  The person's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private AdminResponses $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list the person's page was opened from.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $asked = $this->pool->listPersonViolations($personId, limit: self::VIOLATIONS);
        $this->time->ask();
        $violations = $asked->answer();
        if ($violations instanceof Refusal) {
            return $this->pages->refusedPage($violations, 'listPersonViolations', ReviewViolation::TITLE);
        }
        $newest = null;
        foreach ($violations->items as $violation) {
            if (ViolationWords::counts($violation)) {
                $newest = $violation;

                break;
            }
        }
        $request->query->set(ViolationModals::ON, ViolationModals::PERSON);
        $carried = ViolationModals::carried($request);
        $back = $this->urls->route(ShowPerson::ROUTE, ['personId' => $personId, ...array_diff_key($carried, [ViolationModals::ON => true])]).'#'.PersonSections::VIOLATIONS;

        return new Response($this->views->make('admin.violations.review', [
            'violation' => $newest,
            'day' => $newest === null ? '' : $this->time->showDay($newest->occurredAt),
            'carried' => $carried,
            'back' => $back,
            'none' => $newest === null ? new ShownRefusal(RefusalCode::NotFound->value, 'Nothing of theirs counts now, so there is nothing to review.') : null,
        ])->render());
    }
}
