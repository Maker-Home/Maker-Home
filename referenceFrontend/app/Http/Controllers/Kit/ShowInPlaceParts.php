<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\AdminFeedback;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\BarChoice;
use App\Support\Admin\Lists\BarField;
use App\Support\Admin\Lists\BarLink;
use App\Support\Admin\Lists\BarPill;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\PresetDays;
use App\Support\Kit\ComponentSamples;
use App\Support\Kit\InPlaceSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /components/inPlace`: the kit's parts that act in place (public/assets/parts.js), in the member's
 * layout, each pattern a press of the page makes with sample words: a press in a long list, whose row
 * moves to its group and keeps its place on the screen, with the count beside the list redrawn with it;
 * a modal whose save redraws a card; a sheet whose Fewer and More are steps that keep it open, and whose
 * card is redrawn when it closes; a confirm box whose Delete removes a row; a list with the list's bar,
 * a range of days with its presets among its filters, its order and its pages, whose address follows; a part that reads itself again; a refusal drawn beside
 * the press; a press whose answer can be lost on its way back; a press answered with a fault, with how
 * many times its route was reached; a part whose answer holds a script, an inline handler, an address
 * of javascript: and a refresh, none of which may run; and three forms with a target that the script
 * must leave alone or send where their button says: one with a password, one marked for a passkey, and
 * one whose second button names a route of its own; a press that takes its own button away, whose set
 * of parts begins with one that draws nothing, so the focus goes to the part that held the button; and
 * a press that opens a panel to look at, which is scrolled to below the page's header; and a press
 * beside a part that reads itself again every second, whose notice the part's read never takes. Every form sends to the kit's own
 * address (SendInPlaceSample), which keeps what the samples hold in the session (InPlaceSamples) and
 * comes back here, so with script off each press draws this page whole. It calls no API. It is served
 * where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowInPlaceParts
{
    /** The parts a check-in in the long list redraws: the list and its count. */
    public const string ROSTER = 'inPlaceRoster inPlaceCount';

    /** The parts the list's bar and its pages redraw: the bar and the results. */
    public const string LIST = ListBar::TARGET;

    /**
     * The parts Start and its Undo redraw: first a part that draws nothing, as a card's place of a press
     * too early does, then the part that holds the button, which the press takes away.
     */
    public const string START = 'inPlaceStartEarly inPlaceStart';

    /** The form refused beside its press. */
    public const string REFUSED_FORM = 'inPlaceRefusal';

    /** How many rows a page of the sample list shows. */
    public const int PAGE_SIZE = 8;

    /** The query field of the list's search. */
    public const string SEARCH = 'search';

    /** The query field of the list's filter of who is here. */
    public const string STATUS = 'status';

    /** The query field of the list's order. */
    public const string ORDER = 'order';

    /** The query field of the preset of the list's range of days, Joined. */
    public const string JOINED = 'joined';

    /** The query field of the first day of Joined. */
    public const string JOINED_FROM = 'joinedFrom';

    /** The query field of the last day of Joined, which it includes. */
    public const string JOINED_UNTIL = 'joinedUntil';

    /** How many days apart the sample people joined, the first today. */
    public const int JOINED_EVERY = 3;

    /** The query field the refresh in the part with what would run a script sends the browser to, were it run. */
    public const string REFRESHED = 'refreshed';

    /** The query field of the list's page. */
    public const string PAGE = 'page';

    /** The order from the last name to the first; the first to the last is the list's own. */
    public const string BACKWARDS = 'nameDesc';

    /** The seconds between two reads of the part that reads itself again. */
    public const int READ_AGAIN_SECONDS = 5;

    /** How often the part beside Count reads itself again, in seconds. */
    public const int QUICK_READ_SECONDS = 1;

    /** The words of each value of the filter of who is here, the list's own first. */
    private const array STATUSES = ['' => 'Any', 'here' => 'Here', 'away' => 'Not here'];

    /** The words of each order, the list's own first. */
    private const array ORDERS = ['' => 'Name, first to last', self::BACKWARDS => 'Name, last to first'];

    /**
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The kit's addresses.
     * @param  InPlaceSamples  $samples  What the samples hold.
     * @param  ComponentSamples  $clock  Now, in the organization's time zone.
     * @param  IdempotencyKeys  $keys  The key each check-in form carries.
     * @param  Session  $session  What the last press left for this page.
     * @param  AdminFeedback  $feedback  Whether the last press asked for the part with what would run a script.
     */
    public function __construct(
        private Factory $views,
        private UrlGenerator $urls,
        private InPlaceSamples $samples,
        private ComponentSamples $clock,
        private IdempotencyKeys $keys,
        private Session $session,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's address, with the list's search, filter, order and page.
     */
    public function __invoke(Request $request): View
    {
        $here = $this->samples->here();
        $people = [];
        foreach (range(1, InPlaceSamples::PEOPLE) as $number) {
            $people[] = ['number' => $number, 'name' => InPlaceSamples::name($number), 'here' => in_array($number, $here, true), 'key' => $this->keys->forForm($request, 'inPlaceRow-'.$number)];
        }
        $path = $this->urls->route('kit.inPlace', [], false);

        return $this->views->make('kit.inPlace', [
            'faults' => FormFaults::fromSession($this->session),
            'people' => $people,
            'hereCount' => count($here),
            'note' => $this->samples->note(),
            'guests' => $this->samples->guests(),
            'files' => $this->samples->files(),
            'sent' => $this->samples->sent(),
            'reached' => $this->samples->reached(),
            'routed' => $this->samples->routed(),
            'started' => $this->samples->started(),
            'codeShown' => $this->samples->codeShown(),
            'counted' => $this->samples->counted(),
            'hostile' => $this->feedback->kept(SendInPlaceSample::HOSTILE) !== null,
            'refreshed' => FormInput::query($request, self::REFRESHED) !== null,
            'mark' => $this->urls->route('kit.inPlace.mark', [], false),
            'refreshTo' => $this->urls->route('kit.inPlace', [self::REFRESHED => '1'], false),
            'readAt' => $this->clock->today()->format('g:i:s a'),
            'send' => fn (string $press): string => $this->urls->route('kit.inPlace.send', ['press' => $press], false),
            'noteForm' => $this->urls->route('kit.inPlace.note', [], false),
            'guestsSheet' => $this->urls->route('kit.inPlace.guests', [], false),
            'components' => $this->urls->route('kit.components', ['face' => 'portal'], false),
            ...$this->list($request, $people, $path),
        ]);
    }

    /**
     * The sample list as its address asks: its bar, the rows of its page and the addresses of its pages.
     * Its bar offers one built-in view, Here, the people checked in, open while the address is exactly its
     * own, and no saved views.
     *
     * @param  Request  $request  The page's address.
     * @param  list<array{number: int, name: string, here: bool, key: string}>  $people  The sample people.
     * @param  string  $path  The page's path.
     * @return array{bar: ListBar, rows: list<array{number: int, name: string, here: bool, key: string}>, firstPage: ?string, previousPage: ?string, nextPage: ?string}
     */
    private function list(Request $request, array $people, string $path): array
    {
        $search = trim(FormInput::query($request, self::SEARCH) ?? '');
        $status = FormInput::query($request, self::STATUS) ?? '';
        $status = array_key_exists($status, self::STATUSES) ? $status : '';
        $order = FormInput::query($request, self::ORDER) ?? '';
        $order = array_key_exists($order, self::ORDERS) ? $order : '';
        $page = max(1, (int) (FormInput::query($request, self::PAGE) ?? '1'));
        $today = $this->clock->today()->setTime(0, 0);
        $joined = self::joined();
        $range = ListReader::read(new ListDeclaration('kit.inPlace', 'sample', filters: [$joined]), $request->query->all());
        $preset = $range->preset(self::JOINED);
        [$first, $last] = $preset === null ? [$range->get(self::JOINED_FROM), $range->get(self::JOINED_UNTIL)] : array_map(static fn (\DateTimeImmutable $day): string => $day->format('Y-m-d'), PresetDays::days($preset, $today));

        $rows = array_values(array_filter($people, static fn (array $person): bool => ($search === '' || stripos($person['name'], $search) !== false)
            && ($status === '' || $person['here'] === ($status === 'here'))
            && ($first === null || self::joinedOn($person['number'], $today) >= $first)
            && ($last === null || self::joinedOn($person['number'], $today) <= $last)));
        usort($rows, static fn (array $one, array $other): int => $order === self::BACKWARDS ? strnatcmp($other['name'], $one['name']) : strnatcmp($one['name'], $other['name']));
        $kept = array_filter([self::SEARCH => $search, self::STATUS => $status, ...$range->values, self::ORDER => $order], static fn (string $value): bool => $value !== '');
        $joinedPill = ListBars::rangePill($joined, $range, null, $today);
        $at = static fn (array $fields): string => $path.($fields === [] ? '' : '?'.http_build_query($fields));
        $set = ($search !== '' ? 1 : 0) + ($status !== '' ? 1 : 0) + ($joinedPill->set ? 1 : 0);
        $here = [self::STATUS => 'here'];
        $hereOpen = $kept === $here;

        $bar = new ListBar(
            action: $path,
            search: new BarField(self::SEARCH, 'Search the sample people', $search, 'search'),
            viewButton: $hereOpen ? 'View: Here' : 'Views',
            views: [new BarLink('Here', $at($here), $hereOpen)],
            saved: [],
            openView: null,
            saveView: null,
            saveAsNew: null,
            sort: self::pill(self::ORDER, 'Sort', self::ORDERS, $order),
            pills: [self::pill(self::STATUS, 'Status', self::STATUSES, $status), $joinedPill],
            more: [],
            clear: $set > 0 ? $at(array_intersect_key($kept, [self::ORDER => true])) : null,
            from: [],
            address: $at($kept),
        );

        return [
            'bar' => $bar,
            'rows' => array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
            'firstPage' => $page > 1 ? $at($kept) : null,
            'previousPage' => $page > 2 ? $at([...$kept, self::PAGE => (string) ($page - 1)]) : ($page > 1 ? $at($kept) : null),
            'nextPage' => count($rows) > $page * self::PAGE_SIZE ? $at([...$kept, self::PAGE => (string) ($page + 1)]) : null,
        ];
    }

    /**
     * The sample list's range of days, Joined: its days through the last, or a preset.
     */
    private static function joined(): ListFilter
    {
        return ListFilter::days(self::JOINED_FROM, self::JOINED_UNTIL, 'Joined')->throughLastDay()->withPreset(self::JOINED)->shownFromStart();
    }

    /**
     * The day a sample person joined: {@see JOINED_EVERY} days apart, counted back from today.
     *
     * @param  int  $number  The person's number.
     * @param  \DateTimeImmutable  $today  Today.
     * @return string The day, `Y-m-d`.
     */
    private static function joinedOn(int $number, \DateTimeImmutable $today): string
    {
        return $today->modify('-'.(($number - 1) * self::JOINED_EVERY).' days')->format('Y-m-d');
    }

    /**
     * A pill of the sample list's bar: a radio for each choice, the list's own first.
     *
     * @param  string  $field  The query field.
     * @param  string  $label  What the pill is called.
     * @param  array<string, string>  $choices  The words of each value.
     * @param  string  $value  The value the address holds.
     */
    private static function pill(string $field, string $label, array $choices, string $value): BarPill
    {
        $radios = [];
        foreach ($choices as $choice => $words) {
            $radios[] = new BarChoice((string) $choice, $words, (string) $choice === $value);
        }

        return new BarPill($field, $label, $value === '' ? $label : $label.': '.$choices[$value], $value !== '', false, $radios, [], null);
    }
}
