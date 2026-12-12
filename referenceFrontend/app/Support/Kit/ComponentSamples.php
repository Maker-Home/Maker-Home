<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\ApiClient\Item;
use App\ApiClient\ItemPicture;
use App\ApiClient\ItemPrice;
use App\ApiClient\ItemPriceTerm;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\Money;
use App\Enums\CalendarSeats;
use App\Enums\CalendarTone;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\BarChoice;
use App\Support\Admin\Lists\BarField;
use App\Support\Admin\Lists\BarPill;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use App\Support\Calendar\CalendarBusyTime;
use App\Support\Calendar\CalendarEvent;
use App\Support\Portal\CourseCard;
use Psr\Clock\ClockInterface;

/**
 * The sample words the kit's pages draw their parts with (App\Http\Controllers\Kit\ShowComponentGroup and
 * the kit's other pages), each page asking only for what its parts need: a refusal of the type the API
 * gives, a list's bar, two items of the Store, and a few lines of the calendar, each at a time counted
 * from today, so the page shows the calendar full on any day. None of it is a record, and no page but the
 * kit's draws a sample.
 */
final readonly class ComponentSamples
{
    /**
     * @param  ClockInterface  $clock  The clock.
     * @param  OrganizationTime  $organization  The organization's time zone, in which the calendar is drawn.
     */
    public function __construct(
        private ClockInterface $clock,
        private OrganizationTime $organization,
    ) {}

    /**
     * A refusal of the type the API gives, to show how one is drawn.
     */
    public function refusal(): ShownRefusal
    {
        return new ShownRefusal('invalidArgument', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']);
    }

    /**
     * The currency the samples' amounts are in: the organization's, as readOrganization answers it, or the
     * refusal of the page where it cannot be read, since no page names a currency to fall back on.
     */
    public function currency(): string|ShownRefusal
    {
        return $this->organization->currency();
    }

    /**
     * A sample amount as the public pages write a price.
     *
     * @param  int  $minorUnits  The amount in minor units.
     * @param  string  $currency  Its currency, the organization's ({@see currency()}).
     */
    public function amount(int $minorUnits, string $currency): string
    {
        return MoneyAmount::shown($minorUnits, $currency);
    }

    /**
     * Now, in the organization's time zone.
     */
    public function today(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone());
    }

    /**
     * A day some days from today, as an event's panel names its day: `Fri 12 June`.
     *
     * @param  int  $days  How many days from today.
     */
    public function dayAfter(int $days): string
    {
        return $this->today()->modify('+'.$days.' days')->format(CourseCard::DAY);
    }

    /**
     * A few lines of the calendar over the coming days, one of each type of mark.
     *
     * @param  string  $href  Where each line leads, as the component page has no event to open.
     * @return list<CalendarEvent>
     */
    public function events(string $href): array
    {
        $today = $this->today()->setTime(0, 0);
        $at = static fn (int $days, int $hour, int $minute): \DateTimeImmutable => $today->modify('+'.$days.' days')->setTime($hour, $minute);

        return [
            new CalendarEvent($href, 'Drop-in', CalendarTone::Open, 'Open night', $at(1, 19, 0), $at(1, 22, 0), 'The whole space', 'No sign-up needed', CalendarSeats::NoSignUp, 'Free', null, 'Details', false),
            new CalendarEvent($href, 'Course · 4 evenings', CalendarTone::Teaching, 'Introduction to welding', $at(2, 18, 30), $at(2, 21, 0), 'Room one', '5 seats left', CalendarSeats::Plenty, '$220.00', 'members $160.00', 'Register', true, asks: ['16 and over']),
            new CalendarEvent($href, 'Class', CalendarTone::Teaching, 'Safety class', $at(4, 10, 0), $at(4, 13, 0), 'Room two', '3 seats left', CalendarSeats::Few, '$40.00', 'members free', 'Register', true, mine: true, asks: ['Grants a sample certification']),
            new CalendarEvent($href, 'Class', CalendarTone::Teaching, 'Laser engraver basics', $at(4, 14, 0), $at(4, 16, 30), 'Room three', 'Full', CalendarSeats::Full, '$60.00', 'members $35.00', 'Join the waitlist', false),
            new CalendarEvent($href, 'Make and take', CalendarTone::Plain, 'Cutting boards', $at(11, 13, 0), $at(11, 16, 0), 'Room two', '8 seats left', CalendarSeats::Plenty, '$55.00', 'members $40.00', 'Register', true, lacks: ['Needs a sample certification']),
        ];
    }

    /**
     * One time an area is taken by a private event, on a day beside the sample lines, which the sample
     * calendar's month and week draw as a block that says "Private event".
     *
     * @return list<CalendarBusyTime>
     */
    public function busyTimes(): array
    {
        $day = $this->today()->setTime(0, 0)->modify('+4 days');

        return [new CalendarBusyTime('Room one', $day->setTime(9, 0), $day->setTime(12, 0), $day->format('Y-m-d'))];
    }

    /**
     * Two sample items of the Store for the item tile: one with a picture and numbered units, offered at
     * two prices, and a donation with none, whose giver chooses the amount.
     *
     * @param  string  $currency  The currency of their prices, the organization's ({@see currency()}).
     * @return list<Item>
     */
    public function items(string $currency): array
    {
        $at = $this->today();
        $price = static fn (string $id, ItemPriceTerm $term, ?int $amount): ItemPrice => new ItemPrice($id, self::sampleTag($id), $term, $amount === null ? null : new Money($amount, $currency), true, null, null);

        return [
            new Item('sampleItemWithPicture1', self::sampleTag('sampleItemWithPicture1'), 'Sample storage shelf', null, false, true, ItemTakenBy::MembersInGoodStanding, 0, 30, null, true, true,
                [$price('sampleItemPriceMonthly', ItemPriceTerm::Monthly, 500), $price('sampleItemPriceYearly1', ItemPriceTerm::Yearly, 5000)],
                [new ItemPicture('sampleItemPicture00001', self::sampleTag('sampleItemPicture00001'), 'https://server.invalid/api/v1/items/sampleItemWithPicture1/pictures/sampleItemPicture00001', 400, 300)], 40, 39, 0, $at, $at, null, null, null, null, null),
            new Item('sampleItemNoPicture001', self::sampleTag('sampleItemNoPicture001'), 'Sample fund', null, true, false, ItemTakenBy::Anyone, 0, 30, null, true, true,
                [$price('sampleItemPriceAnyOnce', ItemPriceTerm::Once, null)], [], null, null, null, $at, $at, null, null, null, null, null),
        ];
    }

    /**
     * The picture the kit draws for a sample item: a flat colour, written into the page, since a sample
     * item has no picture at the API.
     */
    public function itemPicture(): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="300" fill="#5b7fa6"/></svg>');
    }

    /**
     * The lines of the visitor's home as the approved sketch shows it, with placeholder words: one of
     * each type of card it draws, a drop-in, a class of several meetings, a class with a few seats left,
     * a full one, a free one and one that asks what the person lacks. Each leads to the panel as a
     * visitor sees it, but the class of several meetings, which leads to the panel as a member sees it.
     *
     * @param  string  $visitorPanel  The address of the panel as a visitor sees it.
     * @param  string  $memberPanel  The address of the panel as a member sees it.
     * @param  string  $currency  The currency of their prices, the organization's ({@see currency()}).
     * @return list<CalendarEvent>
     */
    public function sketchEvents(string $visitorPanel, string $memberPanel, string $currency): array
    {
        $today = $this->today()->setTime(0, 0);
        $at = static fn (int $days, int $hour, int $minute): \DateTimeImmutable => $today->modify('+'.$days.' days')->setTime($hour, $minute);

        return [
            new CalendarEvent($visitorPanel, 'Drop-in', CalendarTone::Open, 'Sample open evening', $at(3, 19, 0), $at(3, 22, 0), 'Room one', 'No sign-up needed', CalendarSeats::NoSignUp, 'Free', null, 'Details', false),
            new CalendarEvent($memberPanel, 'Class · 4 Wednesdays', CalendarTone::Teaching, 'Another sample class', $at(4, 18, 30), $at(4, 21, 0), 'Room two', '5 seats left', CalendarSeats::Plenty, $this->amount(22000, $currency), 'members '.$this->amount(16000, $currency), 'Register', true, asks: ['16 and over']),
            new CalendarEvent($visitorPanel, 'Sample category', CalendarTone::Teaching, 'Sample class', $at(7, 10, 0), $at(7, 13, 0), 'Room one', '3 seats left', CalendarSeats::Few, $this->amount(4000, $currency), 'members free', 'Register', true, asks: ['Grants a sample certification']),
            new CalendarEvent($visitorPanel, 'Class', CalendarTone::Teaching, 'A full sample class', $at(7, 14, 0), $at(7, 16, 30), 'Room three', 'Full', CalendarSeats::Full, $this->amount(6000, $currency), 'members '.$this->amount(3500, $currency), 'Join the waitlist', false),
            new CalendarEvent($visitorPanel, 'Sample category', CalendarTone::Plain, 'A sample evening', $at(8, 14, 0), $at(8, 16, 0), 'Room two', '12 seats left', CalendarSeats::Plenty, 'Free', null, 'Register', true),
            new CalendarEvent($visitorPanel, 'Sample category', CalendarTone::Teaching, 'One more sample class', $at(14, 13, 0), $at(14, 16, 0), 'Room one', '8 seats left', CalendarSeats::Plenty, $this->amount(5500, $currency), 'members '.$this->amount(4000, $currency), 'Register', true, lacks: ['Needs a sample certification']),
        ];
    }

    /**
     * A sample list's bar, as an admin list draws it from what the list declares: the search, a filter
     * shown from the start and Sort, nothing set, and no views. Each sends to the page that draws it.
     *
     * @param  string  $path  The path of the page that draws it, which the bar's form sends to.
     */
    public function listBar(string $path): ListBar
    {
        return new ListBar(
            action: $path,
            search: new BarField('search', 'Search the sample people', '', 'search'),
            viewButton: 'Views',
            views: [],
            saved: [],
            openView: null,
            saveView: null,
            saveAsNew: null,
            sort: self::pill('order', 'Sort', ['' => 'Name, first to last', 'nameDesc' => 'Name, last to first']),
            pills: [self::pill('status', 'Status', ['' => 'Any', 'current' => 'Current', 'lapsed' => 'Lapsed'])],
            more: [],
            clear: null,
            from: [],
            address: $path,
        );
    }

    /**
     * A pill of the sample list's bar with nothing set: a radio for each choice, the list's own first.
     *
     * @param  string  $field  The query field.
     * @param  string  $label  What the pill is called.
     * @param  array<string, string>  $choices  The words of each value, the list's own (empty) first.
     */
    private static function pill(string $field, string $label, array $choices): BarPill
    {
        $radios = [];
        foreach ($choices as $value => $words) {
            $radios[] = new BarChoice((string) $value, $words, (string) $value === '');
        }

        return new BarPill($field, $label, $label, false, false, $radios, [], null);
    }

    /**
     * The version tag of a sample record, made from its id, as every record the API answers carries one: an
     * HTTP entity-tag, its quotes included.
     *
     * @param  string  $id  The record's id.
     */
    private static function sampleTag(string $id): string
    {
        return '"r'.substr(hash('sha256', $id), 0, 32).'"';
    }
}
