<?php

declare(strict_types=1);

namespace App\Support\Portal;

use Illuminate\Http\Request;

/**
 * The catalog of classes as the visitor's Classes page and the member's draw it (docs/design.md POR-8):
 * the programs of type Class grouped by category, and the three words of the address that choose what is
 * shown. Both pages read their own cards; this groups them, keeps what the address chooses, and gives the
 * chips and the views their addresses, so the two pages group and choose alike.
 *
 * - **The groups:** one for each category a card names, A to Z by its name, each with every card that
 *   names it, so a card stands under every category it names; then the cards that name none, as "Other
 *   classes", last.
 * - **The address:** the view ({@see self::VIEW}), All classes or Coming up, which keeps the cards with a
 *   class coming; the words searched for in the name ({@see self::SEARCH}), which the server searches, from
 *   {@see self::FEWEST_LETTERS} letters, on the visitor's page alone, since the member's header has the
 *   search box; and the group chosen by its chip ({@see self::GROUP}), a category's id or {@see self::OTHER}.
 *   The chips are those of every group of the cards the server answered for the search, so a chip stays
 *   while its group has nothing coming.
 */
final readonly class ClassCatalog
{
    /** The word of the address that names the view. */
    public const string VIEW = 'view';

    /** The view of the programs with a class coming. */
    public const string COMING = 'coming';

    /** The word of the address that holds the words searched for. */
    public const string SEARCH = 'search';

    /** The word of the address that names the group chosen: a category's id, or {@see self::OTHER}. */
    public const string GROUP = 'group';

    /** The group of the programs that name no category. */
    public const string OTHER = 'other';

    /** The heading of the programs that name no category. */
    public const string OTHER_NAME = 'Other classes';

    /** The fewest letters the server searches for. */
    public const int FEWEST_LETTERS = 2;

    /**
     * @param  bool  $coming  Whether the view is Coming up.
     * @param  string  $search  The words searched for, as typed and trimmed; empty for none.
     * @param  ?string  $group  The group chosen; null for all.
     */
    private function __construct(
        public bool $coming,
        public string $search,
        public ?string $group,
    ) {}

    /**
     * What the address of a request chooses.
     *
     * @param  Request  $request  The request.
     * @param  bool  $searched  Whether the page searches by name; where it does not, words in the address are ignored.
     */
    public static function chosen(Request $request, bool $searched = true): self
    {
        $typed = $searched ? $request->query(self::SEARCH) : null;
        $chosen = $request->query(self::GROUP);

        return new self(
            $request->query(self::VIEW) === self::COMING,
            is_string($typed) ? trim($typed) : '',
            is_string($chosen) && $chosen !== '' ? $chosen : null,
        );
    }

    /**
     * The words the server is asked to search for: null while too few are typed to search.
     */
    public function sent(): ?string
    {
        return mb_strlen($this->search) >= self::FEWEST_LETTERS ? $this->search : null;
    }

    /**
     * Whether anything narrows what is shown: the words searched for, the view Coming up or a group.
     */
    public function narrowed(): bool
    {
        return $this->search !== '' || $this->group !== null || $this->coming;
    }

    /**
     * The groups of the cards: one for each category a card names, A to Z by its name, each with every
     * card that names it, then the cards that name none, as "Other classes".
     *
     * @template TCard of object
     *
     * @param  list<TCard>  $cards  The cards, in the server's order.
     * @param  \Closure(TCard): list<array{id: string, name: string}>  $categories  The categories a card names.
     * @return list<array{id: string, name: string, cards: list<TCard>}>
     */
    public static function groups(array $cards, \Closure $categories): array
    {
        $groups = [];
        $other = [];
        foreach ($cards as $card) {
            $named = $categories($card);
            if ($named === []) {
                $other[] = $card;
            }
            foreach ($named as $category) {
                $groups[$category['id']] ??= ['id' => $category['id'], 'name' => $category['name'], 'cards' => []];
                $groups[$category['id']]['cards'][] = $card;
            }
        }
        $groups = array_values($groups);
        usort($groups, static fn (array $one, array $two): int => [mb_strtolower($one['name']), $one['id']] <=> [mb_strtolower($two['name']), $two['id']]);

        return $other === [] ? $groups : [...$groups, ['id' => self::OTHER, 'name' => self::OTHER_NAME, 'cards' => $other]];
    }

    /**
     * The groups as the address chooses them: the group chosen alone where one is, and in the view Coming
     * up each group's cards with a class coming.
     *
     * @template TCard of object
     *
     * @param  list<array{id: string, name: string, cards: list<TCard>}>  $groups  Every group.
     * @param  \Closure(TCard): bool  $scheduled  Whether a card has a class coming.
     * @return list<array{id: string, name: string, cards: list<TCard>}>
     */
    public function shown(array $groups, \Closure $scheduled): array
    {
        $kept = $this->group === null ? $groups : array_values(array_filter($groups, fn (array $one): bool => $one['id'] === $this->group));

        return array_map(fn (array $one): array => [...$one, 'cards' => $this->coming ? array_values(array_filter($one['cards'], $scheduled)) : $one['cards']], $kept);
    }

    /**
     * The chips: All, then one for each group, each keeping the view and the words searched for.
     *
     * @param  string  $page  The page's address.
     * @param  list<array{id: string, name: string, cards: list<object>}>  $groups  Every group.
     * @return list<array{label: string, href: string, current: bool}>
     */
    public function chips(string $page, array $groups): array
    {
        $kept = [self::VIEW => $this->coming ? self::COMING : null, self::SEARCH => $this->search];

        return [
            ['label' => 'All', 'href' => self::url($page, $kept), 'current' => $this->group === null],
            ...array_map(fn (array $one): array => ['label' => $one['name'], 'href' => self::url($page, [...$kept, self::GROUP => $one['id']]), 'current' => $one['id'] === $this->group], $groups),
        ];
    }

    /**
     * The two views, All classes and Coming up, each keeping the words searched for and the group.
     *
     * @param  string  $page  The page's address.
     * @return list<array{label: string, href: string, current: bool}>
     */
    public function views(string $page): array
    {
        return [
            ['label' => 'All classes', 'href' => self::url($page, [self::SEARCH => $this->search, self::GROUP => $this->group]), 'current' => ! $this->coming],
            ['label' => 'Coming up', 'href' => self::url($page, [self::VIEW => self::COMING, self::SEARCH => $this->search, self::GROUP => $this->group]), 'current' => $this->coming],
        ];
    }

    /**
     * The page's address with the words of its query that are set.
     *
     * @param  string  $page  The page's address.
     * @param  array<string, ?string>  $words  Each word of the query, null or empty where it is not set.
     */
    private static function url(string $page, array $words): string
    {
        $query = http_build_query(array_filter($words, static fn (?string $value): bool => $value !== null && $value !== ''));

        return $query === '' ? $page : $page.'?'.$query;
    }
}
