<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeItemRequest;
use App\ApiClient\ChangeItemRequestIncludedUnits;
use App\ApiClient\ChangeItemRequestPrices;
use App\ApiClient\IncludedUnitType;
use App\ApiClient\Item;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SetItemTaxClassRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/store/{itemId}`: the head's Save on an item's page, which is its form (SVC-1, SVC-3, SVC-11,
 * SVC-13, PAY-67).
 *
 * Each call goes only where what was typed differs from what the form was drawn with, kept in hidden fields,
 * so a form sent unchanged calls nothing. The tax class goes first, since it asks a recent reauthentication
 * and nothing is saved before its dialog, and never for a donation; then the item's own fields, every one as
 * the form holds it, the prices and the rows of included units whole, since a price or a row left out is
 * taken off, each call carrying the version tag the one before answered ({@see SeveralCallSave}). A group
 * posted by a person known not to be allowed it is answered as its disabled controls would be, before anything
 * is sent, and a refusal after the tax class saved comes back with the line that the other changes were saved.
 */
final readonly class ChangeItem
{
    /** The form's name on the item's page, the same as a new one's. */
    public const string FORM = SaveItem::FORM;

    /** The hidden field of the item's own fields as the form was drawn, as {@see drawn()} writes them. */
    public const string DRAWN_ITEM = 'drawnItem';

    /** The hidden field of the item's tax class as the form was drawn, empty for the default. */
    public const string DRAWN_TAX_CLASS = 'drawnTaxClassKey';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form ({@see ItemInput}), the tag and the values it was drawn with.
     */
    public function __invoke(Request $request, string $itemId): RedirectResponse
    {
        // The form carries where the page was opened from among its fields too: sent again after the dialog, it comes to the bare address.
        $backTo = $this->urls->route('admin.store.show', ['itemId' => $itemId, ...OpenedFrom::keptOrSent($request)]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        if ((self::taxClassToSet($request) !== null && $this->access->knownNotPermitted('setItemTaxClass')) || $this->changePostedWithoutPermission($request)) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $tax = $this->access->mayCall('setItemTaxClass') ? self::taxClassToSet($request) : null;
        $change = null;
        if ($this->access->mayCall('changeItem')) {
            $currency = $this->organization->organization()?->currency;
            if ($currency === null) {
                return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::Unavailable->value,
                    'Nothing was saved: the organization\'s currency could not be read. Try again in a minute.', 'readOrganization was refused or did not answer.', [], null, null, null, null, null, null, null, null, null, null, null, null)),
                    'changeItem', self::FORM, $backTo);
            }
            $change = (new ItemInput($request, $currency))->toChange();
            if ($change instanceof Refusal) {
                return $this->outcome->refused($request, $change, 'changeItem', self::FORM, $backTo);
            }
            if (self::written($change) === FormInput::text($request, self::DRAWN_ITEM)) {
                $change = null;
            }
        }
        if ($tax === null && $change === null) {
            return $this->outcome->done($request, $backTo, 'Nothing changed');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeItem', self::FORM, $backTo);
        }
        $save = new SeveralCallSave($etag, ($tax === null ? 0 : 1) + ($change === null ? 0 : 1));
        $name = $change !== null && is_string($change->name) ? $change->name : null;
        if ($tax !== null) {
            $refused = $save->call(function (string $tag) use ($itemId, $tax, &$name): Refusal|string {
                $result = $this->api->setItemTaxClass($itemId, $tax, $tag);
                $name ??= $result instanceof Item ? $result->name : null;

                return $result instanceof Refusal ? $result : $result->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setItemTaxClass', $backTo, ['itemId' => $itemId]);
            }
        }
        if ($change !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changeItem($itemId, $change, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'changeItem', $backTo, null);
            }
        }

        return $this->outcome->done($request, $backTo, 'Item saved');
    }

    /**
     * Whether the item's own fields were sent changed by a person known not to be allowed to change them
     * ({@see CurrentPerson::knownNotPermitted()}), which a browser never does, since the page draws them
     * disabled. False where the currency they are read in could not be read, when nothing is known.
     */
    private function changePostedWithoutPermission(Request $request): bool
    {
        if (! $request->request->has('name') || ! $this->access->knownNotPermitted('changeItem')) {
            return false;
        }
        $currency = $this->organization->organization()?->currency;
        $change = $currency === null ? null : (new ItemInput($request, $currency))->toChange();

        return $change instanceof Refusal || ($change !== null && self::written($change) !== FormInput::text($request, self::DRAWN_ITEM));
    }

    /**
     * The item's own fields as the form draws them, written the one way that what was typed is compared in:
     * what {@see ItemInput::toChange()} reads from the form sent as it was drawn. The grace is whole days,
     * as the form shows it; the prices are those offered, in their order; the rows of what includes its units
     * are those the form draws, for an item with numbered units alone.
     */
    public static function drawn(Item $item): string
    {
        $prices = [];
        foreach ($item->prices as $price) {
            if ($price->offered && $price->term instanceof ItemPriceTerm) {
                $prices[] = new ChangeItemRequestPrices($price->term, $price->price?->amount);
            }
        }
        $included = Omitted::Field;
        if ($item->numbered) {
            $included = [];
            foreach (ItemInput::includedRows($item, null, false) as $row) {
                $included[] = new ChangeItemRequestIncludedUnits(IncludedUnitType::from($row['type']), (int) $row['units'], ...[ItemInput::idField($row['type']) => $row['id']]);
            }
        }
        $description = trim($item->description ?? '');
        $takenBy = $item->takenBy instanceof ItemTakenBy ? $item->takenBy : Omitted::Field;

        return self::written(new ChangeItemRequest(name: $item->name, description: $description === '' ? null : $description, prices: $prices, takenBy: $takenBy,
            gracePeriodSeconds: intdiv($item->gracePeriodSeconds, ItemInput::DAY) * ItemInput::DAY, clearDays: $item->clearDays, offered: $item->offered, shownInStore: $item->shownInStore, includedUnits: $included));
    }

    /** A change of the item's own fields, written as {@see drawn()} writes them. */
    private static function written(ChangeItemRequest $change): string
    {
        return json_encode($change->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The tax class to set where the form drew it and the class chosen is not the one drawn; null where nothing
     * is to be set. A donation's field is drawn disabled, so it never arrives.
     */
    private static function taxClassToSet(Request $request): ?SetItemTaxClassRequest
    {
        if (! $request->has(SaveItem::TAX_CLASS) || ! $request->has(self::DRAWN_TAX_CLASS)) {
            return null;
        }
        $chosen = FormInput::filled($request, SaveItem::TAX_CLASS);
        if ($chosen === FormInput::filled($request, self::DRAWN_TAX_CLASS)) {
            return null;
        }

        return new SetItemTaxClassRequest($chosen, FormInput::filled($request, SaveItem::ADVISED_BY) ?? Omitted::Field);
    }

    /**
     * Where a call is refused: back to the page, with the line that the other changes were saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise as any refusal, with
     * what was typed, or the dialog that confirms it is you where the call asks one.
     *
     * @param  ?array<string, string>  $reauthenticationFor  The item, for an operation that asks a reauthentication; null for one that never does.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $backTo, ?array $reauthenticationFor): RedirectResponse
    {
        return $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), self::FORM, $backTo)
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $backTo, $reauthenticationFor);
    }

    /** The version tag an answer carries, or its refusal. */
    private static function tagOf(Item|Refusal $result): Refusal|string
    {
        return $result instanceof Refusal ? $result : $result->etag;
    }
}
