<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\ResetPracticeClassRequest;
use App\Contracts\RandomSource;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\FormOutcome;
use App\Services\Events\RosterActions;
use App\Services\Portal\TeachingWalkIns;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\PracticeId;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Start over and Take the tour on the practice class's card (docs/design.md POR-21, EVT-48): each asks the
 * server to start the class over (`resetPracticeClass`), and goes back to its card. Take the tour asks for it
 * set for the tour, then scans once, as a press of Scan a code does, so the card draws the scan's answer that
 * the person is not registered, with Add a walk-in, and adds a walk-in, as Add a walk-in does, so the card
 * draws its code; the card then starts the tour at once. Take the tour is a
 * link, since a real class's card leads to it by one (the offer and the "?" in its head); like Start over, it
 * changes only the practice class. The routes take the practice class's id alone ({@see PracticeId}), so any
 * other is a page that is not there, and a refusal is drawn on the card in the server's words.
 */
final readonly class PracticeResets
{
    /** What a scan made for the tour sends: words, which the practice class answers as any code. */
    private const string TOUR_SCAN = 'practice';

    /** The name the refusal of a press is kept under. */
    public const string FORM = 'practiceReset';

    /** How many random bytes the key of the walk-in made for the tour is made from. */
    private const int KEY_BYTES = 16;

    /**
     * @param  ApiClient  $api  The call.
     * @param  RosterActions  $actions  The scan made for the tour.
     * @param  TeachingWalkIns  $walkIns  The walk-in added for the tour.
     * @param  RandomSource  $random  The walk-in's idempotency key.
     * @param  FormOutcome  $outcome  The way back, and a refusal.
     * @param  UrlGenerator  $urls  The card's address.
     */
    public function __construct(
        private ApiClient $api,
        private RosterActions $actions,
        private TeachingWalkIns $walkIns,
        private RandomSource $random,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * `POST /portal/teaching/{eventId}/reset`: Start over, everything pressed forgotten.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The practice class.
     */
    public function startOver(Request $request, string $eventId): RedirectResponse
    {
        $card = $this->card($eventId);
        $answer = $this->api->resetPracticeClass($eventId, new ResetPracticeClassRequest);

        return $answer instanceof CalendarEvent
            ? $this->outcome->shown($request, $card, ShowTeachingCard::WHOLE)
            : $this->outcome->refused($request, $answer, 'resetPracticeClass', self::FORM, $card);
    }

    /**
     * `GET /portal/teaching/{eventId}/tour`: Take the tour, the class set for it and the tour started on its card.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The practice class.
     */
    public function tour(Request $request, string $eventId): RedirectResponse
    {
        $card = $this->card($eventId);
        $answer = $this->api->resetPracticeClass($eventId, new ResetPracticeClassRequest(forTour: true));
        if (! $answer instanceof CalendarEvent) {
            return $this->outcome->refused($request, $answer, 'resetPracticeClass', self::FORM, $card);
        }
        $meeting = $answer->meetings[0] ?? null;
        if ($meeting !== null) {
            $this->actions->scan($request->duplicate(request: [RosterActions::CREDENTIAL => self::TOUR_SCAN]), $eventId, $meeting->id, $card);
            $this->walkIns->make($request->duplicate(request: [IdempotencyKeys::FIELD => bin2hex($this->random->bytes(self::KEY_BYTES))]), $eventId, $meeting->id);
        }
        $this->outcome->keep(ShowTeachingCard::TOUR_NOW, ['now' => '1']);

        return $this->outcome->shown($request, $card, ShowTeachingCard::WHOLE);
    }

    /**
     * The practice class's card.
     *
     * @param  string  $eventId  The class.
     */
    private function card(string $eventId): string
    {
        return $this->urls->route('portal.teaching.class', ['eventId' => $eventId]);
    }
}
