<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\ReplacementForInput;
use App\ApiClient\StartSessionPurchaseRequest;
use App\ApiClient\StartSessionPurchaseRequestChildren;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutStarts;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sessions/{sessionId}/purchases`: a visitor presses the button on the nonmember's side of a session's
 * panel (docs/design.md EVT-4, EVT-6, D214, D287, `startSessionPurchase`), which holds their seats. It sends
 * exactly what the form asked, as typed: the name and the email address, once it was typed the same way
 * twice, which is checked here and never sent; the date of birth where it was
 * typed; how many people the buyer brings; and, where children were added, each child's name and date of
 * birth and whether the buyer attends too. The server checks every rule and prices the seats; nothing of a
 * person is made until the purchase is completed.
 *
 * Where this browser still keeps a purchase for the session, it is sent as the one this replaces, with its
 * secret, so the server lets it go and its seats are not counted against the new one. The purchase and its
 * secret are kept in this browser's session for the session ({@see HeldPurchases}). The browser then goes
 * straight on: to the checkout page, as a member's "Another card" does, where there is something to pay,
 * or back to the session's page with the purchase completed where nothing is owed. Where the purchase asks an
 * agreement that is not signed, it goes back to the session's page, whose held step offers it, since the
 * agreement is still offered before paying. A refusal of the start goes back to the page in the server's
 * words, with what was typed put back; a refusal of the checkout or of completing it is drawn on the held
 * step.
 *
 * Where this browser keeps a session walk-in code for the session ({@see WalkInCodes}), the call carries it,
 * a purchase opened with it marks it as one time no longer drops ({@see WalkInCodes::pressed()}),
 * and the buyer brings the children they add and no guest (docs/design.md EVT-40). The server's refusal of
 * the code forgets it, and the page is then drawn as it is for anybody.
 *
 * The plugin chosen to pay through is checked against those offered now before the seats are held
 * ({@see CheckoutStarts::checkChoice()}): a choice no longer offered, or none where several are, holds
 * nothing, and the first step is drawn again with the ways offered now and what was typed put back.
 *
 * "Add a child" sends the same form with the first row for a child, which ticks that the buyer attends
 * too; "+ Add child" and a child's Remove, sent with script off, send it with one row more or one row
 * less ({@see FormOutcome::rowsChanged()}): nothing is sent to the server, and the form is drawn again
 * with what was typed. The children's rows left empty are left out before anything is sent, so a field
 * the server refuses names the row it is drawn on.
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class StartSessionPurchase
{
    /** The field of the tick that says the buyer attends along with their children. */
    public const string ATTENDS_FIELD = 'attends';

    /** The field of the form that says how many rows for children it drew. */
    public const string ROWS_FIELD = 'childRows';

    /** The button that asks one more row for a child. */
    public const string MORE_FIELD = 'addChild';

    /** The field of the email address typed a second time. */
    public const string CONFIRM_EMAIL_FIELD = 'emailConfirmation';

    /** What the side says where the two email addresses typed differ. */
    public const string EMAILS_DIFFER = 'The two email addresses do not match.';

    /** What the side says where the buyer does not attend and no child is named. */
    public const string NO_CHILD = 'Give the name and date of birth of each child attending.';

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  Where the purchase is kept.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     * @param  PayForSessionPurchase  $pay  The checkout of the seats held.
     * @param  WalkInCodes  $walkIns  The session walk-in code kept for the session, which the call carries.
     * @param  CheckoutStarts  $starts  The check of the plugin chosen.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private PayForSessionPurchase $pay,
        private WalkInCodes $walkIns,
        private CheckoutStarts $starts,
    ) {}

    /**
     * Hold the seats, and go on to pay.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId]);
        $rows = max(0, min(NonmemberSide::MOST_CHILDREN, (int) FormInput::text($request, self::ROWS_FIELD)));
        $sentBack = $this->outcome->rowsChanged($request, NonmemberSide::START_FORM, $backTo);
        if ($sentBack !== null) {
            return $sentBack;
        }
        if (FormInput::sent($request, self::MORE_FIELD) !== null) {
            return $this->firstChild($request, $rows, $backTo);
        }
        $walkIn = $this->walkIns->find($sessionId);
        $request->merge(['children' => self::filledRows($request)]);
        $children = $rows > 0 ? self::children($request) : [];
        $attends = $rows === 0 || FormInput::ticked($request, self::ATTENDS_FIELD);
        if ($children === [] && ! $attends) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NO_CHILD, 'No child was named.', ['children.0.name' => self::NO_CHILD], null, null, null, null, null, null, null, null, null, null, null, null)), 'startSessionPurchase', NonmemberSide::START_FORM, $backTo);
        }
        $email = trim(FormInput::text($request, 'email'));
        if (self::comparable($email) !== self::comparable(FormInput::text($request, self::CONFIRM_EMAIL_FIELD))) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::EMAILS_DIFFER, 'The email address and its confirmation differ.', [self::CONFIRM_EMAIL_FIELD => self::EMAILS_DIFFER], null, null, null, null, null, null, null, null, null, null, null, null)), 'startSessionPurchase', NonmemberSide::START_FORM, $backTo);
        }
        $offered = $this->starts->offered($this->api);
        $choice = $this->starts->checkChoice($offered, $request);
        if ($choice !== null) {
            return $this->outcome->refused($request, $choice, 'listPaymentPlugins', NonmemberSide::START_FORM, $backTo);
        }
        $earlier = $this->held->find($sessionId);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $started = $this->api->startSessionPurchase($sessionId, new StartSessionPurchaseRequest(
            name: FormInput::text($request, 'name'),
            email: $email,
            dateOfBirth: FormInput::filled($request, 'dateOfBirth') ?? Omitted::Field,
            attends: $attends ? Omitted::Field : false,
            children: $children === [] ? Omitted::Field : $children,
            guestCount: $attends && $walkIn === null ? Guests::chosen($request) : Omitted::Field,
            replacementFor: $earlier === null ? Omitted::Field : new ReplacementForInput($earlier['purchaseId'], $earlier['secret']),
            walkInCode: $walkIn ?? Omitted::Field,
            pricingLevelIds: self::levels($request, $attends, $rows > 0),
        ), $key);
        if ($started instanceof Refusal) {
            $this->walkIns->forgetWhereRefused($sessionId, $started);

            return $this->outcome->refused($request, $started, 'startSessionPurchase', NonmemberSide::START_FORM, $backTo);
        }
        $this->held->keep($sessionId, $started->purchase->id, $started->secret, count($children), $email);
        $this->walkIns->pressed($sessionId);

        // Straight on from the seats held: back to the held step where an agreement is not signed, else to the
        // checkout page where there is something to pay, else the purchase completed, from the purchase as the
        // start answered it, with its version tag. Each call carries a key of its own made from the form's, so a
        // press sent again starts one checkout or completes once.
        foreach ($started->purchase->agreements as $agreement) {
            if (! $agreement->signed) {
                return new RedirectResponse($backTo, 303);
            }
        }
        // What is due once the buyer's credit comes off: above nothing it is paid, and otherwise completed (PAY-32).
        if ($started->purchase->amountDue->amount > 0) {
            $checkout = $this->pay->pay($request, $started->purchase->id, $started->secret, AmountShown::answered($started->purchase->amountDue), $this->urls->route('sessions.show', ['sessionId' => $sessionId], false), self::keyFor($key, 'checkout'), $offered);

            return is_string($checkout)
                ? new RedirectResponse($checkout, 303)
                : $this->outcome->refused($request, $checkout, 'startPurchaseCheckout', NonmemberSide::HELD_FORM, $backTo);
        }
        $completed = $this->api->completePurchase($started->purchase->id, new CompletePurchaseRequest($started->secret), $started->purchase->etag, self::keyFor($key, 'completion'));
        if ($completed instanceof Refusal) {
            return $this->outcome->refused($request, $completed, 'completePurchase', NonmemberSide::HELD_FORM, $backTo);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The form drawn again with the first row for a child, which ticks that the buyer attends too, and
     * nothing sent.
     *
     * @param  Request  $request  The press of "Add a child".
     * @param  int  $rows  How many rows the form drew.
     * @param  string  $backTo  The session's page.
     */
    private function firstChild(Request $request, int $rows, string $backTo): RedirectResponse
    {
        $request->merge([self::ROWS_FIELD => (string) max(1, $rows), ...($rows === 0 ? [self::ATTENDS_FIELD => '1', 'children' => [0 => ['name' => '']]] : [])]);

        return $this->outcome->shownAgain($request, NonmemberSide::START_FORM, $backTo, $request->except(['_token', IdempotencyKeys::FIELD, self::MORE_FIELD]));
    }

    /**
     * The children's rows the form sent with something typed, in their order, so that the server's field
     * `children.1` and the row drawn again are the same row.
     *
     * @param  Request  $request  The form.
     * @return list<array<array-key, mixed>>
     */
    private static function filledRows(Request $request): array
    {
        return array_values(array_filter(FormInput::group($request, 'children'), static fn (mixed $row): bool => is_array($row)
            && ((is_string($row['name'] ?? null) && trim($row['name']) !== '') || (is_string($row['dateOfBirth'] ?? null) && $row['dateOfBirth'] !== ''))));
    }

    /**
     * The pricing level of each person seated, in the order they are seated, as the form chose them
     * (docs/design.md EVT-43): the buyer's where they attend, then each child's, from the child's own row;
     * left out where nothing was chosen, as for a session with one level, so the server gives its one level
     * or says a choice is needed.
     *
     * @param  Request  $request  The form, its children's rows already the filled ones.
     * @param  bool  $attends  Whether the buyer attends.
     * @param  bool  $withChildren  Whether the form drew rows for children.
     * @return list<string>|Omitted
     */
    private static function levels(Request $request, bool $attends, bool $withChildren): array|Omitted
    {
        $own = FormInput::group($request, PricingLevelChoices::OF_FIELD)[PricingLevelChoices::SELF] ?? null;
        $chosen = $attends && is_string($own) && $own !== '' ? [$own] : [];
        foreach ($withChildren ? FormInput::group($request, 'children') : [] as $row) {
            $id = is_array($row) ? ($row['pricingLevelId'] ?? null) : null;
            if (is_string($id) && $id !== '') {
                $chosen[] = $id;
            }
        }

        return $chosen === [] ? Omitted::Field : $chosen;
    }

    /**
     * Each child as typed, in the order of the rows; a row left empty is left out.
     *
     * @param  Request  $request  The form.
     * @return list<StartSessionPurchaseRequestChildren>
     */
    private static function children(Request $request): array
    {
        $children = [];
        foreach (FormInput::group($request, 'children') as $row) {
            $name = is_array($row) && is_string($row['name'] ?? null) ? $row['name'] : '';
            $day = is_array($row) && is_string($row['dateOfBirth'] ?? null) ? $row['dateOfBirth'] : '';
            if (trim($name) !== '' || $day !== '') {
                $children[] = new StartSessionPurchaseRequestChildren($name, $day);
            }
        }

        return $children;
    }

    /**
     * An email address as two typings of it are compared: trimmed, with the part after the last @ in
     * lower case, since a domain is the same in any case and the part before it may not be.
     *
     * @param  string  $typed  The address as typed.
     */
    public static function comparable(string $typed): string
    {
        $typed = trim($typed);
        $at = strrpos($typed, '@');

        return $at === false ? $typed : substr($typed, 0, $at).strtolower(substr($typed, $at));
    }

    /**
     * A key for a call that follows the form's press, made from the form's own key.
     *
     * @param  string  $key  The form's idempotency key.
     * @param  string  $call  Which call follows.
     */
    private static function keyFor(string $key, string $call): string
    {
        return substr(hash('sha256', $key.$call), 0, 32);
    }
}
