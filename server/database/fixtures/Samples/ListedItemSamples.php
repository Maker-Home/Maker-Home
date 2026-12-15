<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Services\Items\Items;
use App\Services\Items\ListedItems;
use App\Services\Programs\Programs;
use App\Support\Items\ItemPriceInput;
use App\Support\Items\NewItem;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The sample items a program lists (docs/design.md EVT-45, SVC-13), made at the end of a load: the woodshop's
 * safety program lists a push stick and ear plugs, which the Store does not show and are sold only with the
 * class, and safety glasses, which the Store shows as well. Anyone may buy each, so a person registered who
 * is not a member buys them too. Each item is made where none has its name, and the program is given its list
 * where it lists none, so a second load makes nothing.
 */
final readonly class ListedItemSamples
{
    /** The sample program that lists the items, by its key in the set's words: the woodshop's safety class. */
    private const string PROGRAM = 'woodshopSafety';

    /** The items it lists, in order: name, description, price paid once, and whether the Store shows it. */
    private const array ITEMS = [
        ['Push stick', 'A push stick cut to fit the table saw, to take home.', 800, false],
        ['Ear plugs, ten pairs', 'Foam ear plugs for the loud machines.', 400, false],
        ['Safety glasses', 'Clear safety glasses that fit over most prescription glasses.', 1200, true],
    ];

    /**
     * @param  Items  $items  Makes the items, and finds those made already.
     * @param  ListedItems  $listed  What the program lists already, and its list.
     * @param  Programs  $programs  The program.
     * @param  ConnectionResolverInterface  $connections  The transaction the list is written in. Its default connection is asked at each call.
     */
    public function __construct(
        private Items $items,
        private ListedItems $listed,
        private Programs $programs,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Make the items where they are not, and list them on the program where it lists none.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records were made: the items, and a row for each item listed.
     */
    public function made(SampleContext $context): int
    {
        $details = $context->programs[self::PROGRAM] ?? null;
        $program = $details === null ? null : $this->programs->record($details->id);
        if ($program === null || ($this->listed->ofPrograms([$program->id])[$program->id] ?? []) !== []) {
            return 0;
        }
        $named = $this->items->named(array_column(self::ITEMS, 0));
        $made = 0;
        $listed = [];
        foreach (self::ITEMS as [$name, $description, $price, $shown]) {
            $item = $named[$name] ?? null;
            if ($item === null) {
                $item = $this->items->create(new NewItem($name, [new ItemPriceInput(ItemPriceTerm::Once, $price)], false, ItemTakenBy::Anyone, 0, true, 30, $description, shownInStore: $shown));
                if ($item instanceof Refusal) {
                    throw new \LogicException('A sample item was refused: '.$item->message);
                }
                $made++;
            }
            $listed[] = $item;
        }
        $this->connections->connection()->transaction(function () use ($program, $listed): void {
            $this->listed->setOnProgram($program, $listed);
        });

        return $made + count($listed);
    }
}
