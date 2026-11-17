<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Resources\Items\Item;
use App\Models\Items\Item as ItemRecord;
use App\Services\Items\ItemAnswers;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read an extra item (docs/design.md SVC-1, SVC-2, SVC-3): the terms it is offered on and their
 * prices, who may take it, its grace, and for an item that hands out numbered units how many it has and
 * how many are free. Anyone may read an item that is offered now; one that is not is answered as an id
 * that names nothing. A caller who may manage items reads any item, with every term it is or was
 * offered on and the tax class its lines are set apart in.
 */
final readonly class ReadItem
{
    /**
     * @param  ItemAnswers  $answers  The answer, and whether the caller is answered whole.
     */
    public function __construct(private ItemAnswers $answers) {}

    /**
     * The item.
     *
     * @param  Request  $request  The call, for who is calling.
     * @param  ItemRecord  $itemId  The item the path names.
     * @return Item|Refusal A refusal with code `notFound` for an item not offered, to a caller who may
     *                      not manage items.
     */
    public function __invoke(Request $request, ItemRecord $itemId): Item|Refusal
    {
        $whole = $this->answers->wholeFor(Caller::of($request));
        if (! $whole && ! $itemId->offered) {
            return StandardRefusals::notFound();
        }

        return $this->answers->item($itemId, $whole);
    }
}
