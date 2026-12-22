<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The groups of the kit's components on the component pages (docs/design.md ADM-20), in the order the
 * overview and the menu of Frontend components show them (/components, App\Http\Controllers\Kit\ShowComponents,
 * App\Support\Kit\ReferenceMenu). Each group but one has a page of its own, /components/{group}
 * (App\Http\Controllers\Kit\ShowComponentGroup, resources/views/kit/groups/); Acting in place is the kit's page of the parts that act in place
 * (/components/in-place). Each entry is one component of resources/views/components, by its tag without the
 * `x-` (`table`, `pager`), with its name and its one line, which the overview and the group's page
 * both draw (<x-kit.part>). A component under a folder is drawn with the entry of its parent
 * (App\Support\Kit\KitComponents).
 */
enum KitGroup: string
{
    case Start = 'start';
    case Pages = 'pages';
    case Lists = 'lists';
    case Forms = 'forms';
    case InPlace = 'inPlace';
    case Cards = 'cards';
    case Telling = 'telling';
    case Navigation = 'navigation';
    case Flows = 'flows';
    case Calendar = 'calendar';

    /**
     * The values of the groups that have a page of their own, which the group's route takes.
     *
     * @return list<string>
     */
    public static function withPages(): array
    {
        return array_values(array_map(static fn (self $group): string => $group->value, array_filter(self::cases(), static fn (self $group): bool => $group !== self::InPlace)));
    }

    /**
     * The group that holds an entry, and the entry's name and line, by its tag.
     *
     * @param  string  $tag  The entry's tag without the `x-`, as `pager`.
     * @return array{group: self, name: string, line: string}
     *
     * @throws \InvalidArgumentException Where no group holds an entry of that tag, which is a fault of the view.
     */
    public static function entry(string $tag): array
    {
        foreach (self::cases() as $group) {
            $entries = $group->entries();
            if (array_key_exists($tag, $entries)) {
                return ['group' => $group, 'name' => $entries[$tag][0], 'line' => $entries[$tag][1]];
            }
        }

        throw new \InvalidArgumentException('No group of the kit holds the component '.$tag.'.');
    }

    /**
     * The id of an entry's heading on its group's page, which the overview and a theme element link to.
     *
     * @param  string  $tag  The entry's tag without the `x-`.
     */
    public static function anchor(string $tag): string
    {
        return 'x-'.str_replace('.', '-', $tag);
    }

    /**
     * The group's title.
     */
    public function title(): string
    {
        return match ($this) {
            self::Start => 'Start here',
            self::Pages => 'Pages and records',
            self::Lists => 'Lists',
            self::Forms => 'Forms',
            self::InPlace => 'Acting in place',
            self::Cards => 'Cards and tiles',
            self::Telling => 'Telling the person',
            self::Navigation => 'Navigation',
            self::Flows => 'Flows',
            self::Calendar => 'The calendar',
        };
    }

    /**
     * The group's name in the menu of Frontend components.
     */
    public function label(): string
    {
        return $this->title();
    }

    /**
     * What the group holds, in one sentence: the lead of its page.
     */
    public function line(): string
    {
        return match ($this) {
            self::Start => 'The layouts, the page head, the headline block and the icon.',
            self::Pages => 'A record\'s page, a detail page and tabs.',
            self::Lists => 'Tables, the list bar, its pages, filters and search.',
            self::Forms => 'Buttons, fields, the modal and what a form is refused.',
            self::InPlace => 'What a press that redraws parts of the page in place carries.',
            self::Cards => 'Cards, tiles, facts and pictures.',
            self::Telling => 'Alerts, notices, statuses and a control the person may not use.',
            self::Navigation => 'Menus, the dropdown and links.',
            self::Flows => 'A code a person scans with their phone, and a page\'s guided tour.',
            self::Calendar => 'The calendar of classes and events.',
        };
    }

    /**
     * The name of the route of the group's page: the group's route, or the kit's page of the parts that
     * act in place, which is Acting in place's page.
     */
    public function routeName(): string
    {
        return $this === self::InPlace ? 'kit.inPlace' : 'kit.group';
    }

    /**
     * The parameters of the route of the group's page ({@see routeName()}).
     *
     * Acting in place has one page, in the member's layout, and takes none.
     *
     * @return array<string, string>
     */
    public function routeParameters(): array
    {
        return $this === self::InPlace ? [] : ['group' => $this->value];
    }

    /**
     * The group's entries in the order its page shows them: each component by its tag without the `x-`,
     * with its name and its one line.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function entries(): array
    {
        return match ($this) {
            self::Start => [
                'page-header' => ['Page head', 'The head of every page: the way back, the title, a line and the page\'s actions.'],
                'hero' => ['Headline block', 'The block that leads a home page, with its one h1.'],
                'icon' => ['Icon', 'One icon of the kit\'s set, beside words.'],
                'layouts.public' => ['Public layout', 'The layout of a visitor\'s page.'],
                'layouts.portal' => ['Portal layout', 'The layout of a member\'s page.'],
                'layouts.admin' => ['Admin layout', 'The layout of an admin\'s page.'],
                'layouts.face' => ['Shared layout', 'The layout of a page every face shares, chosen by the page it serves.'],
                'layouts.badge' => ['Badge layout', 'The layout of the badge page.'],
                'layouts.reference' => ['Reference layout', 'The layout of Frontend components, with its menu down the side.'],
                'layouts.page' => ['Page shell', 'The shell every layout stands on: the header, the menu, the footer and the modal.'],
                'kit.part' => ['Component entry', 'One entry of these pages.'],
                'kit.element' => ['Theme element entry', 'One theme element on these pages.'],
                'kit.where' => ['Where it stands', 'The pages that use a component, under its entry.'],
                'kit.link' => ['Link to an entry', 'A link to a component\'s entry.'],
            ],
            self::Pages => [
                'record-head' => ['Record head', 'The head of a record\'s page in sections: the way back, the title with its status, the tabs, More and Save.'],
                'record-section' => ['Record section', 'One section of a record\'s page, the panel of one tab.'],
                'stepping' => ['Stepping', 'Back to the list, and Previous and Next through it.'],
                'split' => ['Two columns', 'A detail page: a column of cards and a summary beside it.'],
                'tabs' => ['Tabs', 'A strip of tabs between sibling pages.'],
                'tab-panel' => ['Tab panel', 'The region under a strip of tabs that its tabs switch.'],
            ],
            self::Lists => [
                'table' => ['Table', 'A list of records in columns, stacked on a phone.'],
                'list-bar' => ['List bar', 'The search, the filters and Sort over an admin list.'],
                'pager' => ['Pager', 'The pages of a list, with its total.'],
                'chips' => ['Chips', 'Filters that are links, for the few named views of a list.'],
                'empty' => ['Empty state', 'What a list or a card says when there is nothing.'],
                'search-box' => ['Search box', 'The search in the header, with its results as a person types.'],
                'search-bar' => ['Search bar', 'The magnifier that stands for the search box where the header has no room, and opens it in a bar under the header.'],
                'filter-box' => ['Filter box', 'A search over what a page shows, which keeps what matches as a person types.'],
                'person-link' => ['Person', 'A person by their picture and their name, linked to their page.'],
                'moment' => ['Moment', 'A moment or a day in the organization\'s time zone.'],
            ],
            self::Forms => [
                'button' => ['Button', 'Every act a person presses, as a button or a link.'],
                'field' => ['Field', 'A labelled field with its hint and its error: text, select, textarea, checkbox, switch, file or picture.'],
                'field-row' => ['Field row', 'Two or three fields read as one, side by side.'],
                'choices' => ['Choices', 'A question with a few answers, side by side or as rows.'],
                'pills-field' => ['Pills field', 'A set chosen from many, as a line of pills.'],
                'time-before' => ['Time before', 'An amount of hours or days before a start.'],
                'field-table' => ['Field table', 'Fields read as the rows of a table, each named by its row.'],
                'combobox' => ['Combobox', 'A search that offers rows to pick as a person types.'],
                'repeater' => ['Repeater', 'A list of like rows a person adds to and removes from.'],
                'fits' => ['Fits', 'A part of a form that stands only while a choice of it fits.'],
                'choose-file' => ['Choose file', 'An Add that sends a file as soon as it is chosen.'],
                'modal-page' => ['Modal form', 'A form\'s own page, shown in the modal.'],
                'modal-header' => ['Modal head', 'The head of a box in the modal.'],
                'refusal' => ['Refusal', 'What the server refused, in its words.'],
                'field-error' => ['Field error', 'What the server said is wrong with one field.'],
                'changed-since' => ['Changed since', 'The way to a record that changed since the form was read.'],
                'kept-fields' => ['Kept fields', 'What a form typed, carried as hidden fields to its review.'],
                'confirm-action' => ['Are you sure', 'A box that asks before an act that cannot be undone.'],
            ],
            self::InPlace => [
                'record-tag' => ['Record tag', 'The hidden field with the version a form was read at.'],
                'kept-line' => ['Kept line', 'What a press said beyond its notice, in the part it redraws.'],
            ],
            self::Cards => [
                'card' => ['Card', 'A title, what one operation answers, and a link to more.'],
                'grid' => ['Grid', 'Cards in columns that add themselves.'],
                'tiles' => ['Tiles', 'A row of figure tiles.'],
                'tile' => ['Tile', 'One figure, what it counts, and a link to it.'],
                'item-tile' => ['Item tile', 'One item of the Store, with its picture and price.'],
                'facts' => ['Facts', 'A few labelled values of one thing in a row.'],
                'gallery' => ['Gallery', 'Pictures at one height in a row that wraps.'],
                'picture' => ['Picture', 'A picture the API gives, or a plain tile.'],
            ],
            self::Telling => [
                'alert' => ['Alert', 'A message that stays on the page while it holds.'],
                'notices' => ['Notice', 'What a press just did, said once.'],
                'status' => ['Status', 'A word that says how a thing stands.'],
                'permitted-action' => ['No permission', 'A control drawn disabled where the person lacks the permission.'],
                'popover' => ['Popover', 'A small box of words over the page.'],
                'confirm-dialog' => ['Confirm it is you', 'The dialog that asks a person to confirm it is them.'],
            ],
            self::Navigation => [
                'menu' => ['Menu', 'An area\'s menu, down the side or along the top.'],
                'dropdown' => ['Dropdown', 'A button that opens a list under it.'],
                'external-link' => ['External link', 'A link to another site, opened in a new tab.'],
                'document-link' => ['Document link', 'A document as a list links it.'],
                'download-link' => ['Download link', 'A link that downloads a file.'],
                'open-link' => ['Open link', 'The address of a document that is a link, with Open link.'],
            ],
            self::Flows => [
                'action-bar' => ['Action bar', 'A page\'s quick acts, fixed to the foot on a phone.'],
                'code-panel' => ['Code panel', 'A code a person scans with their phone, in its state.'],
                'tour' => ['Guided tour', 'A tour of a page\'s controls.'],
            ],
            self::Calendar => [
                'calendar' => ['Calendar', 'Classes and events by day, as a list, a month or a week.'],
            ],
        };
    }
}
