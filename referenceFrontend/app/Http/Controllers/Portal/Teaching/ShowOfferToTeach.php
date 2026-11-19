<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/teaching/offers/new?courseId=` or `?eventId=`: Offer to teach, from a row of "Classes that
 * need a teacher" (docs/design.md EVT-18, POR-12), a page of its own that opens in the modal. The query
 * names one course or one class, and a page asked with both or neither is not found. Under the title, the
 * course's name (`readCourse`) or the class's title (`readEvent`). For a course, Dates you can teach: five
 * fields of a date and a time in the organization's time, the first required. For both, Note, and Submit
 * ({@see OfferToTeach}). A refusal comes back at the top and at each field it names, in the server's
 * words, what was typed kept. The form carries its key, so a second press offers once.
 */
final readonly class ShowOfferToTeach
{
    /** The page's title. */
    public const string TITLE = 'Offer to teach';

    /** How many dates a course's offer may give. */
    public const int DATES = 5;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the course or the class cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the query and what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $courseId = self::queried($request, 'courseId');
        $eventId = self::queried($request, 'eventId');
        if (($courseId === null) === ($eventId === null)) {
            throw new NotFoundHttpException;
        }
        if ($courseId !== null) {
            $course = $this->api->readCourse($courseId);
            if ($course instanceof Refusal) {
                return $this->answers->refusedPage($course, 'readCourse', self::TITLE);
            }
            $line = $course->name;
        } else {
            $event = $this->api->readEvent((string) $eventId);
            if ($event instanceof Refusal) {
                return $this->answers->refusedPage($event, 'readEvent', self::TITLE);
            }
            $line = $event->title;
        }

        return new Response($this->views->make('portal.teaching.offerToTeach', [
            'title' => self::TITLE,
            'line' => $line,
            'courseId' => $courseId,
            'eventId' => $eventId,
            'dates' => $courseId === null ? 0 : self::DATES,
            'faults' => FormFaults::fromSession($this->session),
            'form' => OfferToTeach::FORM,
            'action' => $this->urls->route('portal.teaching.offers.send'),
            'back' => $this->urls->route('portal.teaching'),
            'idempotencyKey' => $this->keys->forForm($request, OfferToTeach::FORM),
        ])->render());
    }

    /**
     * One id the query names; null where it names none.
     *
     * @param  Request  $request  The request.
     * @param  string  $name  The query's field.
     */
    private static function queried(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        return is_string($value) && preg_match('/^[A-Za-z0-9]{22}$/', $value) === 1 ? $value : null;
    }
}
