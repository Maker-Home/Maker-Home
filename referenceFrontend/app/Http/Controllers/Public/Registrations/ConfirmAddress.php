<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RegistrationAccountOutcome;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /registrations/{eventRegistrationId}/addressConfirmation`: the press on the page the button in a
 * registration's confirmation opens (docs/design.md EVT-4, SEC-32, `confirmRegistrationAddress`). With the
 * link's token, the server marks the address proven on every registration of the same purchase, and says
 * what it did with the account: gave the address as a sign-in address, moved the registrations to the
 * account already on file, or neither. It signs nobody in. It goes back to the page with that answer
 * kept for the next draw, and the page says it; a refusal goes back there in the server's words. Where the
 * server answers that it proved nothing, as for an address no longer the one the purchase was made with, the
 * press is refused beside its button in those words, and never said to be done. Where
 * the browser holds no token for the registration, the page says to open the button in the email again. It
 * sends no version tag: a second press changes nothing and is answered as the first.
 */
final readonly class ConfirmAddress
{
    /** What the page says once the address is confirmed. */
    public const string DONE = 'Your email address is confirmed.';

    /** The name the press's answer is kept under for the page's next draw. */
    public const string OUTCOME = 'registrationAddress';

    /** What the page says where the server proved nothing: the address is no longer the registration's. */
    public const string NOT_MATCHED = 'Your email address was not confirmed: it is no longer the address this registration was made with.';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private FormOutcome $outcome,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Confirm the address.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventRegistrationId  The registration the link is for.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $page = $this->urls->route('registrationLinks.address', ['eventRegistrationId' => $eventRegistrationId], false);
        $token = $this->tokens->tokenFor($eventRegistrationId, SinglePurposeLinkType::ConfirmRegistrationAddress->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::LinkRefused->value, ShowConfirmAddress::OPEN_AGAIN), ShowConfirmAddress::FORM, $page, []);
        }
        $confirmed = $this->links->client($token)->confirmRegistrationAddress($eventRegistrationId);
        if ($confirmed instanceof Refusal) {
            return $this->outcome->refused($request, $confirmed, 'confirmRegistrationAddress', ShowConfirmAddress::FORM, $page);
        }

        if ($confirmed->confirmedAt === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::LinkRefused->value, self::NOT_MATCHED), ShowConfirmAddress::FORM, $page, []);
        }
        $this->outcome->keep(self::OUTCOME, ['account' => $confirmed->account instanceof RegistrationAccountOutcome ? $confirmed->account->value : $confirmed->account]);

        return $this->outcome->done($request, $page, self::DONE);
    }
}
