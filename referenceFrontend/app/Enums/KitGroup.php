<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The groups the kit's parts are organized in on the component pages (docs/design.md ADM-20), each by
 * the job of the page a part serves, in the order the overview shows them (/components,
 * App\Http\Controllers\Kit\ShowComponents). Each group but one has a page of its own,
 * /components/{group} and /components/{group}/{face} (App\Http\Controllers\Kit\ShowComponentGroup,
 * resources/views/kit/groups/); Acting in place is the kit's page of the parts that act in place
 * (/components/inPlace). Each part is named here by the id of its heading on its group's page, with
 * its name and its "use it when", which the overview cuts to its first sentence and the part's guide
 * (<x-kit.guide>) draws whole, so each is written once.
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
     * The group that holds a part, and the part's name and "use it when", by the id of its heading.
     *
     * @param  string  $part  The id of the part's heading on its group's page.
     * @return array{group: self, name: string, use: string}
     *
     * @throws \InvalidArgumentException Where no group holds a part of that id, which is a fault of the view.
     */
    public static function part(string $part): array
    {
        foreach (self::cases() as $group) {
            $parts = $group->parts();
            if (array_key_exists($part, $parts)) {
                return ['group' => $group, 'name' => $parts[$part][0], 'use' => $parts[$part][1]];
            }
        }

        throw new \InvalidArgumentException('No group of the kit holds the part '.$part.'.');
    }

    /**
     * The first sentence of a part's "use it when", the line the overview shows for it.
     *
     * @param  string  $use  The part's "use it when".
     */
    public static function firstSentence(string $use): string
    {
        $end = strpos($use, '. ');

        return $end === false ? $use : substr($use, 0, $end + 1);
    }

    /**
     * The group's title.
     */
    public function title(): string
    {
        return match ($this) {
            self::Start => 'Start here: the frame a page sits in',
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
     * The group's name in the row of groups: its title, or the title's first words where it is long.
     */
    public function label(): string
    {
        return $this === self::Start ? 'Start here' : $this->title();
    }

    /**
     * What the group holds, in one sentence: the lead of its page.
     */
    public function line(): string
    {
        return match ($this) {
            self::Start => 'The layouts, the shells and the approved sketches every page stands in, and the head every page has.',
            self::Pages => 'How a record\'s page and a detail page are laid out, and how a person moves from one to the next.',
            self::Lists => 'A list of records: its table, its bar, its filters, its pages and what it says when it is empty.',
            self::Forms => 'Buttons, fields, and the forms they stand in, on a page or in the modal.',
            self::InPlace => 'A press that draws again only the parts of the page it changes.',
            self::Cards => 'Cards, tiles, facts and pictures that stand side by side.',
            self::Telling => 'What a page says to the person: alerts, notices, statuses, and a control they may not use.',
            self::Navigation => 'The menus, the switch between the areas, the account menu and More.',
            self::Flows => 'The parts of a task done in steps: registering, the roster, onboarding, the tour, the permissions and the badge.',
            self::Calendar => 'The calendar of classes and events: full, empty, and filtered to nothing.',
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
     * @param  ?string  $face  `portal` or `admin`; null for the public face. Acting in place has one page, in the member's layout, whatever the face.
     * @return array<string, string>
     */
    public function routeParameters(?string $face = null): array
    {
        if ($this === self::InPlace) {
            return [];
        }

        return $face === null ? ['group' => $this->value] : ['group' => $this->value, 'face' => $face];
    }

    /**
     * The group's parts in the order its page shows them: each by the id of its heading, with its name
     * and its "use it when", one to three sentences.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function parts(): array
    {
        return match ($this) {
            self::Start => [
                'layoutsTitle' => ['The three layouts', 'Every page is drawn in the layout of the person who opens it: public for a visitor, portal for a member, admin for an admin. A page never has a look of its own.'],
                'shellsTitle' => ['The three shells', 'To see the header, the menu and the footer of each area alone, with sample words.'],
                'sketchPartsTitle' => ['The approved sketches and their parts', 'The look every public and member page is held to. Start a new public or member page from the nearest sketch.'],
                'pageHeadTitle' => ['The page head', 'Every page has one: the title, a line under it, the way back and the page\'s own actions. A page never draws its own title.'],
            ],
            self::Pages => [
                'recordLinkTitle' => ['A record\'s page in sections', 'When a page shows one record that has a page of its own: its status in the head, its sections as tabs, one main act and an aside.'],
                'recordSavesTitle' => ['A record that is its form', 'When the record\'s page is its one form: it opens filled in, and Save in the head sends what changed. Where a change can be saved several ways, each way is a Save of its own.'],
                'splitTitle' => ['A detail page\'s two columns', 'When a summary stands beside the cards of a page that is not a record\'s page in sections, as an event\'s page for a visitor.'],
                'tabsTitle' => ['Tabs', 'When an area has sibling pages a person moves between, each a page of its own. The strip switches them in place.'],
                'steppingTitle' => ['The way back from a record, and stepping through its list', 'On every record reached from a list: Back, Previous, Next and the place in the list.'],
                'homeBandsTitle' => ['The admin\'s home: shortcuts, what needs attention, numbers', 'Only the admin\'s home uses them.'],
            ],
            self::Lists => [
                'tableTitle' => ['Table', 'For a list of records with several columns. The first column opens the record.'],
                'stackingTitle' => ['A table that stacks on a phone', 'Every table stacks on a phone unless it cannot: each row becomes a block, its first cell the title. Mark a cell a phone can do without as minor.'],
                'scrollingTitle' => ['A table that scrolls in its own box', 'For a table whose columns cannot be stacked or dropped, as roles against areas. The box scrolls sideways; the page does not.'],
                'chipsTitle' => ['Filters that are links', 'For the few named views of a list or a calendar, each a link that changes the address.'],
                'areaTabsTitle' => ['Tabs between the lists of one area', 'When an area has several lists of equal standing, each a page of its own. A tab whose list needs attention says so.'],
                'listBarTitle' => ['The list bar and its pages', 'On every list that can grow past a screen: the search, the filters, Sort and the pages.'],
                'emptyTitle' => ['When there is nothing', 'On every list and card that can be empty: one sentence, and the one thing to do where there is one.'],
            ],
            self::Forms => [
                'buttonsTitle' => ['Buttons', 'For every act a person presses. One primary button to a form: the page\'s one main act.'],
                'fieldWidthsTitle' => ['Field widths and a row of fields', 'Every field is as wide as what goes in it. A row only for fields read as one, as a city with its state and postal code.'],
                'formTitle' => ['Form fields', 'For everything a person types or chooses in a form, each with its label, its hint and its error.'],
                'pictureTitle' => ['The picture field', 'Wherever a picture is chosen or taken. It offers the camera where the browser has one.'],
                'comboboxLinkTitle' => ['The combobox', 'To pick one row of a long list as the person types, as a person from the roll.'],
                'modalTitle' => ['Adding and editing in a modal', 'For every form of five fields or fewer of a thing with no page of its own. The form has a page of its own, which works with script off.'],
                'refusalTitle' => ['A refusal beside its form', 'For what the server refused, in its words, above the form it refused. A field\'s own error stands at the field.'],
                'confirmTitle' => ['Are you sure', 'Before an act that cannot be undone or that ends something: Delete, Remove, End, Disable, Cancel.'],
            ],
            self::InPlace => [
                'inPlaceListTitle' => ['A press in a long list', 'When a press on a row changes the row and the counts beside the list, as Check in on a roster.'],
                'inPlaceCardsTitle' => ['A modal that redraws a card, and a sheet with steps', 'When a card is changed through a small form in the modal, or a count is stepped up and down in a sheet that stays open.'],
                'inPlaceFilesTitle' => ['A confirm that removes a row', 'When a row is deleted or removed after the person confirms it.'],
                'inPlaceBrowseTitle' => ['A list with Apply, order and pages', 'On every list with a bar: Apply, Sort and the pages draw the list again in place, and the address follows.'],
                'inPlaceRefusalTitle' => ['A refusal beside the press', 'When a press is refused: its refusal stands beside the button, in the part the press draws again.'],
                'inPlaceLostTitle' => ['A press whose answer does not arrive', 'For any press: where the answer is lost, the page says it may have gone through, and never to try again.'],
                'inPlaceFailTitle' => ['A press answered with a fault', 'For any press: a fault is said once in a notice that stays, and the press is never sent again by itself.'],
                'inPlaceSafeTitle' => ['Nothing in a part runs', 'For every part drawn again: a script, an inline handler or a refresh in the answer never runs.'],
                'inPlacePagesTitle' => ['Forms the script leaves alone, and a button with a route of its own', 'When a form holds a sign-in secret or a passkey, it is sent as a page. When a second button sends to a route of its own, the press follows it.'],
                'inPlaceStartTitle' => ['A press that takes its own button away', 'When the press removes the button that made it, as Start that becomes Undo.'],
                'inPlaceCodeTitle' => ['A panel to look at', 'When a press opens something the person reads or scans, as a code to show.'],
            ],
            self::Cards => [
                'gridTitle' => ['Cards in columns', 'For a few things of different types side by side, as the cards of a home page.'],
                'tilesTitle' => ['Figure tiles', 'For a handful of numbers that matter at a glance, each a link to what it counts.'],
                'itemTilesTitle' => ['Item tiles', 'For things bought or chosen from the Store, with a picture and a price.'],
                'factsTitle' => ['Facts', 'For a few labelled values of one thing in a row, as an event\'s when, where and seats.'],
                'galleryTitle' => ['A gallery of pictures', 'When pictures are the content, each opening large in the modal or on a page of its own.'],
            ],
            self::Telling => [
                'alertsTitle' => ['Alerts', 'For a state of the page that stays while it lasts, as a payment that is due.'],
                'noticesTitle' => ['Notices', 'For what a press just did, said once in one short line and then gone: "Item saved".'],
                'badgesTitle' => ['Statuses', 'For a status word on a row or in a head: Current, Due, Lapsed.'],
                'noPermissionTitle' => ['No permission', 'For every control the person lacks the permission for: it is drawn disabled and says so, never left out.'],
            ],
            self::Navigation => [
                'menusTitle' => ['Menus', 'The area\'s menu, which every layout draws: down the side for an admin, along the top for a visitor and a member.'],
                'switchTitle' => ['The switch', 'For a person who is both a member and an admin, to move between the two areas.'],
                'accountMenuTitle' => ['The account menu', 'Who is signed in, with their own pages and Sign out, at the end of the header.'],
                'dropdownTitle' => ['The dropdown button', 'For More: the acts that do not earn a button of their own, and every menu that drops from a button.'],
            ],
            self::Flows => [
                'registerTitle' => ['Registering for a class', 'On an event\'s page: a nonmember registers on one side, a member signs in on the other.'],
                'rosterLinkTitle' => ['The roster', 'On a class that is running: the instructor checks people in, by name or by scanning their code.'],
                'onboardingLinkTitle' => ['Onboarding', 'For the steps a new member takes before they are let in, each in its state.'],
                'tourLinkTitle' => ['The guided tour', 'On a page whose controls a person meets for the first time, offered once and started again by "?".'],
                'permissionsLinkTitle' => ['The permissions', 'Wherever permissions are chosen or shown: a role\'s form, a key\'s page, a certification\'s form.'],
                'badgeTitle' => ['Your badge', 'On a phone, to show the member\'s QR code: the button in the header and the tile first on the member\'s home.'],
            ],
            self::Calendar => [
                'calendarsTitle' => ['The calendar', 'Wherever classes and events are shown by day, with a card beside it. It says so when nothing is on, or nothing matches.'],
            ],
        };
    }
}
