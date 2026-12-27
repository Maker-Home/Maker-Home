<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\RecoveryCaseDetail;
use App\ApiClient\RecoveryCaseInclude;
use App\ApiClient\RecoveryCaseLine;
use App\ApiClient\RecoveryCaseLineList;
use App\ApiClient\RecoveryCaseState;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\WholeList;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /pay/{recoveryCaseId}`: the page a pay link opens (PAY-24, SEC-32).
 *
 * It shows only what SEC-32 lets it: what is owed on that one case, and for what, read with the link's token
 * (`readRecoveryCase`), never with the token of whoever is signed in through this browser. Paying is one press,
 * which starts the checkout of what is owed; the card entered becomes the saved one. Before the press it asks how
 * public checkout stands (`readCheckoutState`): while it asks a check, the page draws the check's widget in the
 * form ({@see ChallengePages}); while it is paused, or asks a check this page cannot draw, the page says so and
 * draws no button. Where this browser holds no token for the case, or the API does not take it, the page says to
 * open the link from the message again.
 */
final readonly class ShowPayLink
{
    /** The page's title. */
    public const string TITLE = 'Pay what is owed';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'payLink';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  CheckoutStarts  $starts  The ways to pay the form offers.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $recoveryCaseId  The case the link is for.
     */
    public function __invoke(Request $request, string $recoveryCaseId): Response
    {
        $token = $this->tokens->tokenFor($recoveryCaseId, SinglePurposeLinkType::PayOverdue->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->page(['case' => null, 'readRefusal' => null]);
        }
        $api = $this->links->client($token);
        $case = $api->readRecoveryCase($recoveryCaseId, RecoveryCaseInclude::Lines->value);
        if ($case instanceof Refusal) {
            return $this->page(['case' => null, 'readRefusal' => $this->refusals->forPerson($case, 'readRecoveryCase')]);
        }
        $lines = self::lines($api, $case);
        if ($lines instanceof Refusal) {
            return $this->page(['case' => null, 'readRefusal' => $this->refusals->forPerson($lines, 'listRecoveryCaseLines')]);
        }
        $guard = self::owes($case) ? $api->readCheckoutState() : null;
        $challenge = ChallengePages::shown($request, $guard);
        $words = ChallengePages::words($guard, $challenge);
        // The form that pays is drawn where something is owed and payments can be taken: only then are its
        // ways to pay read, those offered for recurring charges that save a card, since its checkout saves the card entered.
        $drawn = self::owes($case) && ! $guard instanceof Refusal && $words === null;

        return $this->page([
            'case' => $case,
            'lines' => $lines,
            'readRefusal' => null,
            'owes' => self::owes($case),
            'guardWords' => $words,
            'challenge' => $challenge,
            'guardRefusal' => $guard instanceof Refusal ? $this->refusals->forPerson($guard, 'readCheckoutState') : null,
            'faults' => FormFaults::fromSession($this->session),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'payChoice' => $drawn ? $this->starts->offered($api)->choice(PaymentPluginUse::RecurringCharges, true) : PaymentChoice::none(),
        ]);
    }

    /**
     * Every line the case is open for: the first page its read includes and each page after it, since paying the case
     * pays every invoice it names.
     *
     * @param  ApiClient  $api  The client of the link's token.
     * @param  RecoveryCaseDetail  $case  The case, read with its lines.
     * @return list<RecoveryCaseLine>|Refusal
     */
    public static function lines(ApiClient $api, RecoveryCaseDetail $case): array|Refusal
    {
        $first = $case->included?->lines;
        if ($first === null) {
            return [];
        }

        return WholeList::after($first, static fn (string $cursor): RecoveryCaseLineList|Refusal => $api->listRecoveryCaseLines($case->id, $cursor), static fn (RecoveryCaseLineList $page): array => [$page->items, $page->nextCursor]);
    }

    /**
     * Whether something is still owed on the case, to be paid here.
     */
    public static function owes(RecoveryCaseDetail $case): bool
    {
        return $case->owed->amount > 0 && ! in_array($case->state, [RecoveryCaseState::Recovered, RecoveryCaseState::Ended], true);
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.links.pay', [
            'owes' => false,
            'guardWords' => null,
            'challenge' => null,
            'guardRefusal' => null,
            'faults' => FormFaults::fromSession($this->session),
            'idempotencyKey' => '',
            'payChoice' => PaymentChoice::none(),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
