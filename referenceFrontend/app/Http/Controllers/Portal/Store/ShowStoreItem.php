<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\ItemWaitlistEntry;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ItemWords;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/store/{itemId}`: one item of the member's Store, on a page of its own (docs/design.md POR-20,
 * PAY-18, SVC-1, SVC-4), from one `readItem`: its pictures, the one chosen large and the others small
 * under it, each a link that chooses it (`?picture=2`, counted from one, with no script); its name, its
 * description and, for a numbered item, how many units are free. Then a button for each price with an
 * amount set, in the API's order, each leading to the page that buys it ({@see ShowBuyItem}); and for a
 * donation whose giver chooses, the amount, how often, and Give ({@see ShowGiveAmount}). An item the Store
 * does not offer, or one the API refuses, is answered as the Store answers it: not found, or the refusal in
 * the API's words.
 *
 * A numbered item with no unit free (docs/design.md SVC-10) draws its waitlist in place of the buttons,
 * from one more read, the signed-in person's entries (`listPersonItemWaitlistEntries`, one page), of which
 * it takes the one for this item that stands: none, or a read refused, offers Join the waitlist
 * ({@see JoinItemWaitlist}); waiting says their place and offers Leave the waitlist; offered says until
 * when the unit is held, draws the buttons of its prices, and offers No thanks ({@see LeaveItemWaitlist}).
 * Whether a unit is free, the place and the offer are the server's answers alone. The buttons and the
 * waitlist are one part ({@see self::WAITLIST}), which the waitlist's presses redraw, so a unit that freed
 * meanwhile draws its buttons, with the refusal of the last press at the part's top.
 */
final readonly class ShowStoreItem
{
    /** The query field that chooses the picture shown large, counted from one. */
    public const string PICTURE = 'picture';

    /** The part the waitlist's presses redraw: the item's buttons, or its waitlist. */
    public const string WAITLIST = 'storeItemWaitlist';

    /** How many of the person's entries are read: one page, the most the API gives. */
    public const int ENTRIES_LIMIT = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  PortalPerson  $person  Whose entries the waitlist reads.
     * @param  IdempotencyKeys  $keys  The key of each form of the waitlist.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private PortalPerson $person,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the picture chosen.
     * @param  string  $itemId  The item.
     *
     * @throws NotFoundHttpException Where the Store does not offer the item.
     */
    public function __invoke(Request $request, string $itemId): Response
    {
        $this->access->token();
        $item = $this->pool->readItem($itemId)->answer();
        if ($item instanceof Refusal) {
            return $this->responses->refusedPage($item, 'readItem', ShowStore::TITLE);
        }
        if (! StoreWords::offered($item)) {
            throw new NotFoundHttpException;
        }
        $asked = FormInput::query($request, self::PICTURE);
        $chosen = $asked !== null && preg_match('/^[1-9]\d{0,2}$/', $asked) === 1 && (int) $asked <= count($item->pictures) ? (int) $asked - 1 : 0;
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('portal.store.item', [
            'item' => $item,
            'chosen' => $chosen,
            'faults' => $faults,
            'waitlist' => ItemWords::noneFree($item) ? [
                'entry' => $this->standing($item->id),
                'joinKey' => $this->keys->forForm($request, JoinItemWaitlist::FORM),
                'leaveKey' => $this->keys->forForm($request, LeaveItemWaitlist::FORM),
            ] : null,
            'waitlistRefusals' => array_values(array_filter([$faults->refusalFor(JoinItemWaitlist::FORM), $faults->refusalFor(LeaveItemWaitlist::FORM)])),
        ])->render());
    }

    /**
     * The signed-in person's entry on the item's waitlist that stands, waiting or offered, as the API
     * answers their entries; null where they have none, or the read is refused.
     *
     * @param  string  $itemId  The item.
     */
    private function standing(string $itemId): ?ItemWaitlistEntry
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return null;
        }
        $entries = $this->pool->listPersonItemWaitlistEntries($token->person->id, limit: self::ENTRIES_LIMIT)->answer();
        if ($entries instanceof Refusal) {
            return null;
        }
        foreach ($entries->items as $entry) {
            if ($entry->item->id === $itemId && StoreWords::stands($entry)) {
                return $entry;
            }
        }

        return null;
    }
}
