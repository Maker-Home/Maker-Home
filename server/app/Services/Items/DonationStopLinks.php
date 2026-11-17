<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Items\RecurringItemState;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;
use App\Support\System\SystemSettings;
use Illuminate\Http\Request;

/**
 * The single-purpose link that stops a monthly donation (docs/design.md PAY-18, SEC-32): sent in each of its
 * receipts, it reaches the one recurring item of a donation it was issued for, reads it and ends it, and
 * nothing else, with no sign-in. It goes to the donor, and works while the donation runs: once it is
 * stopped, or has expired, the link no longer works. It opens a page of the frontend with the secret in its
 * query, never its path (LOG-3), and opening it changes nothing. A link is made only in the worker that
 * sends the message it is in.
 */
final readonly class DonationStopLinks
{
    /** The path of the frontend's page the link opens. */
    public const string PATH = '/donate/stop';

    /**
     * @param  SinglePurposeLinks  $links  Issues the link.
     * @param  RecurringItemReader  $reader  The recurring items as they stand.
     * @param  SettingsReader  $settings  The frontend's address.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private SinglePurposeLinks $links,
        private RecurringItemReader $reader,
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

    /**
     * The address of the link that stops a donation, made now; null where no frontend's address is set, or
     * the recurring item is no donation's that runs.
     *
     * @param  RecurringItem  $holding  The recurring item.
     */
    public function link(RecurringItem $holding): ?string
    {
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        if ($frontend === '') {
            return null;
        }
        $secret = $this->links->issue(SinglePurposeLinkType::StopDonation, $holding->public_id);

        return $secret instanceof Refusal ? null : $frontend.self::PATH.'?secret='.rawurlencode($secret);
    }

    /**
     * A recurring item a link is issued for, with whom it goes to, its holder; null for one that is no
     * donation's.
     *
     * @param  string  $holdingId  The recurring item's public id.
     */
    public function subject(string $holdingId): ?LinkSubject
    {
        $holding = $this->donationOf($holdingId);
        $holder = $holding === null ? null : Person::query()->whereKey($holding->holder_person_id)->first();

        return $holding === null || $holder === null ? null : new LinkSubject($holding, $holder);
    }

    /**
     * Whether the link of a recurring item still works: it is a donation's, its take was not undone, and it
     * has neither ended nor expired.
     *
     * @param  string  $holdingId  The recurring item's public id.
     */
    public function stands(string $holdingId): bool
    {
        $holding = $this->donationOf($holdingId);
        if ($holding === null || $holding->isUndone()) {
            return false;
        }

        return ! in_array($this->reader->view($holding)->stateOn($this->days->today()), [RecurringItemState::Ended, RecurringItemState::Expired], true);
    }

    /**
     * Whether the link of a recurring item still works for one request, as the links part asks it at an
     * exchange and at every use of its token: as {@see stands()} answers, but that the answer it first gave
     * in a request the API routed holds for the rest of that request. So the one press that stops the
     * donation is given its answer, which names the donor, and the link works for no request after it
     * (SEC-32: once). Outside a routed request, in the console or a queue worker, nothing is kept.
     *
     * @param  string  $holdingId  The recurring item's public id.
     * @param  Request  $request  The request being answered.
     */
    public function standsFor(string $holdingId, Request $request): bool
    {
        if ($request->route() === null) {
            return $this->stands($holdingId);
        }
        $key = self::class.'.'.$holdingId;
        if ($request->attributes->get($key) === true) {
            return true;
        }
        $stands = $this->stands($holdingId);
        if ($stands) {
            $request->attributes->set($key, true);
        }

        return $stands;
    }

    /**
     * A recurring item by its public id, where it is a donation's; null otherwise.
     *
     * @param  string  $holdingId  Its public id.
     */
    private function donationOf(string $holdingId): ?RecurringItem
    {
        $holding = $this->reader->find($holdingId);

        return $holding !== null && Item::query()->whereKey($holding->item_id)->where('donation', true)->exists() ? $holding : null;
    }
}
