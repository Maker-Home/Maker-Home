<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Donations;

use App\ApiClient\ApiClient;
use App\ApiClient\Item;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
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
 * charged. A visitor types their name and email address once for the page; a person signed in is not
 * asked, and gives as themselves. The page is one form, so every button sends the name and the address
 * typed with it ({@see GiveDonation}). With no such item the page says so in one line and offers nothing.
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

    /** How many items are read: one page, more than are offered. */
    public const int LIST_LIMIT = 50;

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  SignedInSession  $signedIn  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private SignedInSession $signedIn,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a press refused.
     */
    public function __invoke(Request $request): Response
    {
        $items = $this->api->listItems(donation: true, limit: self::LIST_LIMIT);
        $donations = $items instanceof Refusal ? [] : array_values(array_filter($items->items, self::given(...)));
        $signedIn = $this->signedIn->isSignedIn();
        // A person signed in gives as themselves and is never asked the check; a visitor's gift may be.
        $challenge = $donations !== [] && ! $signedIn && ChallengePages::asked($this->organization->organization()) ? ChallengePages::shown($request, $this->api->readCheckoutState()) : null;

        return new Response($this->views->make('public.donate.show', [
            'organizationName' => $this->organization->name(),
            'donations' => $donations,
            'itemsRefused' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'signedIn' => $signedIn,
            'challenge' => $challenge,
            'faults' => FormFaults::fromSession($this->session),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * Whether the page offers an item: a donation, offered, that anyone may give, with a price offered.
     *
     * @param  Item  $item  The item.
     */
    public static function given(Item $item): bool
    {
        return $item->donation && $item->offered && $item->takenBy === ItemTakenBy::Anyone
            && array_filter($item->prices, static fn (ItemPrice $price): bool => $price->offered) !== [];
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
