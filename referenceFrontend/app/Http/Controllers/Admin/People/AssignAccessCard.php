<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\AssignAccessCardRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\SecretFields;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/accessCards` and `POST /admin/people/{personId}/accessCards/{accessCardId}/replacement`:
 * assign a card to a person (docs/design.md ACC-18), or assign one in place of one of their current cards,
 * which stops working in the same step (ACC-6), by `assignAccessCard`, from {@see ShowAssignAccessCard}. The
 * number is sent exactly as it was scanned or typed, and the server says whether it is a card assigned
 * already. The number is a member's secret ({@see SecretFields::CARD_NAMES}): it is never flashed back
 * into the form, and the dev bar masks it in the call. A name left empty is not sent, and the server
 * calls the card Card. The operation asks a recent reauthentication, so the first answer may draw the
 * dialog that confirms it is you, whose one answer sends the form again. A repeat for the same person
 * answers the card as it stands, so the operation takes no idempotency key. A refusal goes back to the
 * form in the server's words; assigned, the browser goes to the Access section of the person's page, whose Access cards card
 * a modal's save redraws in place.
 */
final readonly class AssignAccessCard
{
    /** The form's field that carries the card's number. */
    public const string NUMBER = 'cardNumber';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The Access section of the person's page.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `cardNumber` and `name`.
     * @param  string  $personId  The person's id, from the path.
     * @param  ?string  $accessCardId  The id of the card it replaces, from the path; null for none.
     */
    public function __invoke(Request $request, string $personId, ?string $accessCardId = null): RedirectResponse
    {
        $name = FormInput::filled($request, 'name');
        $assigned = $this->api->assignAccessCard($personId, new AssignAccessCardRequest(
            FormInput::text($request, self::NUMBER),
            $name ?? Omitted::Field,
            $accessCardId ?? Omitted::Field,
        ));
        if ($assigned instanceof Refusal) {
            $form = $accessCardId === null
                ? $this->urls->route('admin.people.accessCards.new', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)])
                : $this->urls->route('admin.people.accessCards.replacement', ['personId' => $personId, 'accessCardId' => $accessCardId, ...OpenedFrom::keptOrSent($request)]);

            return $this->outcome->refused($request, $assigned, 'assignAccessCard', ShowAssignAccessCard::FORM, $form, ['personId' => $personId]);
        }

        return $this->outcome->done($request, $this->pages->access($personId, OpenedFrom::keptOrSent($request)), $accessCardId === null ? $assigned->name.' was assigned.' : $assigned->name.' was assigned, and the card it replaces stopped working.');
    }
}
