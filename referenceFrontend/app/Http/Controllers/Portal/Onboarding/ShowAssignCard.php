<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/access-cards/new`: Assign card, step 4 of onboarding
 * (MEM-22, ACC-6, ACC-18, assignAccessCard), a form's own page that the person's page opens in the modal.
 * It takes the card's number, held to the desk reader or typed, in the one field every form that assigns
 * a card draws, and a name, which may be left empty. It reads nothing of the person, since it draws
 * nothing of them, and the server says whether the caller may assign a card to them when the form is
 * sent ({@see AssignCard}). The form carries an idempotency key, the one it last sent where that sending's
 * outcome is not known, so a second press assigns one card (API-4).
 */
final readonly class ShowAssignCard
{
    /** The page's title. */
    public const string TITLE = OnboardingWords::ASSIGN_CARD;

    /**
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private UrlGenerator $urls,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose address says where the person's page was opened from, with
     *                            what the form's last sending left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        return new Response($this->views->make('portal.onboarding.accessCard', [
            'title' => self::TITLE,
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'action' => $this->urls->route('portal.onboarding.accessCards.store', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'idempotencyKey' => $this->keys->forForm($request, AssignCard::FORM),
        ])->render());
    }
}
