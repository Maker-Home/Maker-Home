<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Donations;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Item;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\OfferedPlugins;
use App\Services\Checkout\PaymentChoice;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /donate`: the public Donate page (docs/design.md PAY-18, POR-20). It lists the donation items that
 * are offered and that anyone may give, from one `listItems` with the filter `donation`, drawn as the
 * member's Store draws its card Donations: each item's name and description and a button for each price
 * with an amount set ("Give $5.00", "Give $5.00 monthly"); where the giver chooses the amount, the
 * amount, how often among the terms the item offers so, and Give. A monthly choice says when it is
 * charged, and that it is stopped by signing in, with a separate email to set up a sign-in for a giver who
 * has none. A visitor types their name and email address once for the page; a person signed in is not
 * asked, and gives as themselves. The page is one form, so every button sends the name and the address
 * typed with it ({@see GiveDonation}). With no such item the page says so in one line and offers nothing.
 *
 * Where the payment settings offer more than one payment plugin for what a gift's checkout pays, the form
 * draws the ways to pay once, at its top (docs/design.md PAY-4, {@see self::choice()}), from what the
 * offered prices the page shows say their checkout asks: one set for the gifts paid once and one, of the
 * plugins that save the card, for those that save it, each only where such a price is shown. The form
 * sends back which set pays each price ({@see self::setOf()}), so the press checks that set's choice
 * before it opens anything.
 */
final readonly class ShowDonate
{
    /** The page's title. */
    public const string TITLE = 'Donate';

    /** The name of the page's form, as its refusal names it. */
    public const string FORM = 'donate';

    /** What the page says where no donation is offered. */
    public const string NONE = 'No donations are offered right now.';

    /** What a monthly choice says of when it is charged. */
    public const string MONTHLY_LINE = 'Charged on this day each month until you stop it.';

    /** What a recurring choice says of how it is stopped (PAY-18). */
    public const string STOP_LINE = 'Stop it at any time by signing in. With no sign-in yet, a separate email lets you set one up.';

    /** How many items are read: one page, more than are offered. */
    public const int LIST_LIMIT = 50;

    /** The legend of the ways to pay a one-time gift, where those of a recurring gift are drawn too. */
    public const string ONE_TIME_LEGEND = 'Pay for a one-time gift with';

    /** The legend of the ways to pay a recurring gift, where those of a one-time gift are drawn too. */
    public const string RECURRING_LEGEND = 'Pay for a recurring gift with';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  SignedInSession  $signedIn  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     * @param  CheckoutStarts  $starts  The ways to pay the form offers.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private SignedInSession $signedIn,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a press refused.
     */
    public function __invoke(Request $request): Response
    {
        $items = $this->pool->listItems(donation: true, limit: self::LIST_LIMIT)->answer();
        $donations = $items instanceof Refusal ? [] : array_values(array_filter($items->items, self::given(...)));
        $signedIn = $this->signedIn->isSignedIn();
        // A person signed in gives as themselves and is never asked the check; a visitor's gift may be.
        $challenge = $donations !== [] && ! $signedIn && ChallengePages::asked($this->organization->organization()) ? ChallengePages::shown($request, $this->pool->readCheckoutState()->answer()) : null;

        return new Response($this->views->make('public.donate.show', [
            'organizationName' => $this->organization->name(),
            'donations' => $donations,
            'itemsRefused' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'signedIn' => $signedIn,
            'challenge' => $challenge,
            'faults' => FormFaults::fromSession($this->session),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'payChoice' => $donations === [] ? PaymentChoice::none() : self::choice($this->starts->offered($this->api), $donations),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * Whether the page offers an item: a donation, offered and shown in the Store, that anyone may give, with a price offered.
     *
     * @param  Item  $item  The item.
     */
    public static function given(Item $item): bool
    {
        return $item->donation && $item->offered && $item->shownInStore && $item->takenBy === ItemTakenBy::Anyone
            && array_filter($item->prices, static fn (ItemPrice $price): bool => $price->offered) !== [];
    }

    /**
     * The ways to pay the form draws: a set of the plugins offered for the use of the prices shown whose
     * purchase saves no card, and a set of those that save it, offered for the use of the prices whose
     * purchase saves the card entered, each only where such a price is shown. A price whose answer says
     * nothing of its checkout adds nothing. Where both sets are drawn, each says which gifts it is for.
     * Each use is read once for the page.
     *
     * @param  OfferedPlugins  $offered  The plugins offered, read once for each use.
     * @param  list<Item>  $donations  The items the page shows.
     */
    public static function choice(OfferedPlugins $offered, array $donations): PaymentChoice
    {
        $uses = [];
        foreach ($donations as $item) {
            foreach ($item->prices as $price) {
                $key = self::setOf($price);
                if ($key !== null && $price->checkoutUse !== null) {
                    $uses[$key] ??= $price->checkoutUse;
                }
            }
        }
        $sets = [];
        foreach ([PaymentChoice::PAYS, PaymentChoice::SAVES] as $key) {
            if (isset($uses[$key])) {
                $sets[] = $offered->choice($uses[$key], $key === PaymentChoice::SAVES)->sets[0];
            }
        }
        if (count((new PaymentChoice($sets))->shown()) < 2) {
            return new PaymentChoice($sets);
        }
        $legends = [PaymentChoice::PAYS => self::ONE_TIME_LEGEND, PaymentChoice::SAVES => self::RECURRING_LEGEND];

        return new PaymentChoice(array_map(static fn (array $set): array => [...$set, 'legend' => $legends[$set['key']]], $sets));
    }

    /**
     * Which set of the ways to pay pays a price's gift ({@see PaymentChoice::PAYS} or
     * {@see PaymentChoice::SAVES}), as its answer says its checkout asks; null for a price not offered or
     * whose answer says nothing of its checkout. The form sends it back for each price
     * ({@see GiveDonation::PLUGIN_SET}), so the press checks the choice of that set before it opens the gift.
     *
     * @param  ItemPrice  $price  The price.
     */
    public static function setOf(ItemPrice $price): ?string
    {
        if (! $price->offered || $price->checkoutUse === null || $price->savesMethod === null) {
            return null;
        }

        return $price->savesMethod ? PaymentChoice::SAVES : PaymentChoice::PAYS;
    }

    /**
     * Whether an item offers a monthly price, set or chosen, so the page says when it is charged.
     *
     * @param  Item  $item  The item.
     */
    public static function offersMonthly(Item $item): bool
    {
        return array_filter($item->prices, static fn (ItemPrice $price): bool => $price->offered && $price->term === ItemPriceTerm::Monthly) !== [];
    }

    /**
     * Where the giver chooses the amount: what each offered price with no amount set says, by the price's
     * id, in the order the API lists them, so Give sends the price of the term chosen.
     *
     * @param  Item  $item  The item.
     * @return array<string, string> A price's id => "One time", "Monthly".
     */
    public static function chosenPrices(Item $item): array
    {
        $prices = [];
        foreach ($item->prices as $price) {
            if ($price->offered && $price->price === null) {
                $prices[$price->id] = StoreWords::termOfPrice($price->term);
            }
        }

        return $prices;
    }
}
