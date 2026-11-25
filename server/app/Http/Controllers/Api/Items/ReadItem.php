<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Items\Item;
use App\Models\Items\Item as ItemRecord;
use App\Services\Items\ItemAnswers;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Items\ItemBuyer;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read an extra item (docs/design.md SVC-1, SVC-2, SVC-3): the terms it is offered on and their
 * prices, who may take it, its grace, and for an item that hands out numbered units how many it has and
 * how many are free. Anyone may read an item that is offered now; any other caller is refused one that is
 * not, naming `members.item.edit`; an id that names no item is not found. A caller who may manage items reads
 * any item, with every term it is or was
 * offered on and the tax class its lines are set apart in. Each price offered says what the checkout of a
 * purchase at it will ask, for the person signed in, or for a visitor where nobody is.
 */
final readonly class ReadItem
{
    /**
     * @param  ItemAnswers  $answers  The answer, and whether the caller is answered whole.
     * @param  PersonRecords  $people  The person signed in, whom each price's checkout is answered for.
     */
    public function __construct(
        private ItemAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * The item.
     *
     * @param  Request  $request  The call, for who is calling.
     * @param  ItemRecord  $itemId  The item the path names.
     * @return Item|Refusal A refusal with code `permissionMissing` naming `members.item.edit` for an item not
     *                      offered, to a caller who may not manage items.
     */
    public function __invoke(Request $request, ItemRecord $itemId): Item|Refusal
    {
        $caller = Caller::of($request);
        $whole = $this->answers->wholeFor($caller);
        if (! $whole && ! $itemId->offered) {
            return RecordPermissions::notPermitted($request, Permission::MembersItemEdit);
        }
        $signedIn = $caller->signedInPersonId();

        return $this->answers->item($itemId, $whole, new ItemBuyer($signedIn === null ? null : $this->people->find($signedIn->value)));
    }
}
