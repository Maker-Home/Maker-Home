<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Practice;

use App\ApiClient\ApiClient;
use App\ApiClient\ResetPracticeSessionRequest;
use App\ApiClient\Session;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Services\Admin\FormOutcome;
use App\Support\Sessions\PracticeId;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Start over and Take the tour on the practice class's card (docs/design.md POR-21, EVT-48): each asks the
 * server to start the class over (`resetPracticeSession`), and goes back to its card. Take the tour asks for it
 * set for the tour, and the card then starts the tour at once. Take the tour is a
 * link, since a real class's card leads to it by one (the offer and the "?" in its head); like Start over, it
 * changes only the practice class. The routes take the practice class's id alone ({@see PracticeId}), so any
 * other is a page that is not there, and a refusal is drawn on the card in the server's words.
 */
final readonly class PracticeResets
{
    /** The name the refusal of a press is kept under. */
    public const string FORM = 'practiceReset';

    /**
     * @param  ApiClient  $api  The call.
     * @param  FormOutcome  $outcome  The way back, and a refusal.
     * @param  UrlGenerator  $urls  The card's address.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * `POST /portal/teaching/{sessionId}/reset`: Start over, everything pressed forgotten.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The practice class.
     */
    public function startOver(Request $request, string $sessionId): RedirectResponse
    {
        $card = $this->card($sessionId);
        $answer = $this->api->resetPracticeSession($sessionId, new ResetPracticeSessionRequest);

        return $answer instanceof Session
            ? $this->outcome->shown($request, $card, ShowTeachingCard::WHOLE)
            : $this->outcome->refused($request, $answer, 'resetPracticeSession', self::FORM, $card);
    }

    /**
     * `GET /portal/teaching/{sessionId}/tour`: Take the tour, the class set for it and the tour started on its card.
     *
     * @param  Request  $request  The request.
     * @param  string  $sessionId  The practice class.
     */
    public function tour(Request $request, string $sessionId): RedirectResponse
    {
        $card = $this->card($sessionId);
        $answer = $this->api->resetPracticeSession($sessionId, new ResetPracticeSessionRequest(forTour: true));
        if (! $answer instanceof Session) {
            return $this->outcome->refused($request, $answer, 'resetPracticeSession', self::FORM, $card);
        }
        $this->outcome->keep(ShowTeachingCard::TOUR_NOW, ['now' => '1']);

        return $this->outcome->shown($request, $card, ShowTeachingCard::WHOLE);
    }

    /**
     * The practice class's card.
     *
     * @param  string  $sessionId  The class.
     */
    private function card(string $sessionId): string
    {
        return $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
    }
}
