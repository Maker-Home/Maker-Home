<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\PluginCell;
use App\Contracts\Capabilities\PluginColumn;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFacts;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginStore;
use App\Contracts\Capabilities\PluginTable;
use App\Enums\Integrations\PluginCellType;
use App\Support\Imports\ImportFields;
use App\Support\Memberships\Money;

/**
 * The account's contact fields, member groups and membership levels as the plugin's action last read them,
 * kept under one key of its store to show on its page (INT-6, MIG-3): each list at most
 * {@see PluginTable::MOST_ROWS} long, the first of what was read, with how many the account gave, and every
 * description cut to {@see PluginCell::TEXT_MAX_LENGTH} characters. No run reads them; a value of another
 * shape under the key reads as none kept.
 */
final readonly class AccountLists
{
    /** The key of the store the lists are kept under. */
    public const string KEY = 'accountLists';

    /** The words of the line that says when the lists were read, while none are kept. */
    public const string NOT_YET = 'Not yet. Press Read the account\'s lists to list them here.';

    /** The words of the action's button, which the line names. */
    public const string READ_LABEL = 'Read the account\'s lists';

    /**
     * @param  \DateTimeImmutable  $readAt  When they were read, in universal time.
     * @param  int  $account  The account the key's token named.
     * @param  string  $currency  The account's currency.
     * @param  array<string, string>  $contactFields  The name of each field kept, by its name and by its system code, as {@see AccountApi::contactFields()} gives it.
     * @param  list<array{0: int, 1: string, 2: string}>  $memberGroups  Each group kept: its id, name and description.
     * @param  list<array{id: int, name: string, planPrice: ?int, planTerm: string, planTermAssumed: bool, planRenewsFromJoin: bool, peopleCovered: ?int, needsApproval: bool, description: ?string}>  $membershipLevels  Each level kept, as the import's plan.
     * @param  array{contactFields: int, memberGroups: int, membershipLevels: int}  $counts  How many of each the account gave, those not kept included.
     */
    public function __construct(
        public \DateTimeImmutable $readAt,
        public int $account,
        public string $currency,
        public array $contactFields,
        public array $memberGroups,
        public array $membershipLevels,
        public array $counts,
    ) {}

    /**
     * The lists as read from the account, each kept to its first {@see PluginTable::MOST_ROWS}: the contact
     * fields by whole fields, so no more than that many names and system codes are kept, and each level as
     * {@see WildApricotImportSource::planOf()} reads it, one it passes over left out.
     *
     * @param  \DateTimeImmutable  $readAt  When they were read.
     * @param  int  $account  The account the key's token named.
     * @param  string  $currency  The account's currency.
     * @param  array<string, string>  $fields  The account's contact fields, as {@see AccountApi::contactFields()} gives them.
     * @param  list<array{id: int, name: string, description: string}>  $groups  The account's member groups.
     * @param  list<array<array-key, mixed>>  $levels  The account's membership levels, as it gives them.
     */
    public static function make(\DateTimeImmutable $readAt, int $account, string $currency, array $fields, array $groups, array $levels): self
    {
        $kept = [];
        $names = self::namesOf($fields);
        foreach ($names as $name => $code) {
            if (count($kept) + ($code === null ? 1 : 2) > PluginTable::MOST_ROWS) {
                break;
            }
            $name = (string) $name;
            $kept[$name] = $name;
            if ($code !== null) {
                $kept[$code] = $name;
            }
        }
        $plans = [];
        foreach ($levels as $level) {
            $plan = WildApricotImportSource::planOf($level, $currency);
            if ($plan !== null) {
                $plans[] = self::levelOf($plan);
            }
        }

        return new self(
            $readAt->setTimezone(new \DateTimeZone('UTC')),
            $account,
            $currency,
            $kept,
            array_map(static fn (array $group): array => [$group['id'], $group['name'], self::cut($group['description'])], array_slice($groups, 0, PluginTable::MOST_ROWS)),
            array_slice($plans, 0, PluginTable::MOST_ROWS),
            ['contactFields' => count($names), 'memberGroups' => count($groups), 'membershipLevels' => count($plans)],
        );
    }

    /**
     * The lists kept in a store; null where none are, or the value kept is of another shape.
     *
     * @param  PluginStore  $store  The plugin's store.
     */
    public static function read(PluginStore $store): ?self
    {
        $value = $store->get(self::KEY);
        if (! is_array($value) || ! is_string($value['readAt'] ?? null) || ! is_int($value['account'] ?? null) || ! is_string($value['currency'] ?? null) || preg_match('/^[A-Z]{3}$/', $value['currency']) !== 1) {
            return null;
        }
        $readAt = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value['readAt']);
        $fields = self::fieldsIn($value['contactFields'] ?? null);
        $groups = self::groupsIn($value['memberGroups'] ?? null);
        $levels = self::levelsIn($value['membershipLevels'] ?? null);
        $counts = $value['counts'] ?? null;
        if ($readAt === false || $fields === null || $groups === null || $levels === null || ! is_array($counts)) {
            return null;
        }
        $given = [];
        foreach (['contactFields', 'memberGroups', 'membershipLevels'] as $list) {
            if (! is_int($counts[$list] ?? null) || $counts[$list] < 0) {
                return null;
            }
            $given[$list] = $counts[$list];
        }

        return new self($readAt, $value['account'], $value['currency'], $fields, $groups, $levels, ['contactFields' => $given['contactFields'], 'memberGroups' => $given['memberGroups'], 'membershipLevels' => $given['membershipLevels']]);
    }

    /**
     * Keep the lists in a store, in one write.
     *
     * @param  PluginStore  $store  The plugin's store.
     */
    public function write(PluginStore $store): void
    {
        $store->put(self::KEY, [
            'readAt' => $this->readAt->format(\DateTimeInterface::ATOM),
            'account' => $this->account,
            'currency' => $this->currency,
            'contactFields' => $this->contactFields,
            'memberGroups' => $this->memberGroups,
            'membershipLevels' => $this->membershipLevels,
            'counts' => $this->counts,
        ]);
    }

    /**
     * The names and system codes of the contact fields kept, as the check of the field map's names takes them.
     *
     * @return list<string>
     */
    public function listFieldNames(): array
    {
        return array_map(strval(...), array_keys($this->contactFields));
    }

    /**
     * The section that says when the lists were read and how many of each the account gave.
     *
     * @param  ?self  $lists  The lists kept; null for none.
     */
    public static function describeRead(?self $lists): PluginFacts
    {
        $fact = $lists === null
            ? new PluginFact('Read', self::NOT_YET)
            : new PluginFact('Read', self::describeCount($lists->counts['contactFields'], 'contact field', 'contact fields').', '.self::describeCount($lists->counts['memberGroups'], 'member group', 'member groups').' and '.self::describeCount($lists->counts['membershipLevels'], 'membership level', 'membership levels'), $lists->readAt);

        return new PluginFacts('accountLists', [$fact], 'The account\'s lists');
    }

    /**
     * The table of the contact fields kept, one row a field, by name, with its system code where it has one.
     *
     * @param  ?self  $lists  The lists kept; null for none.
     */
    public static function describeContactFields(?self $lists): PluginTable
    {
        $rows = [];
        $names = $lists === null ? [] : self::namesOf($lists->contactFields);
        uksort($names, strnatcasecmp(...));
        foreach ($names as $name => $code) {
            $rows[] = self::rowOf(['name' => self::textOf((string) $name), 'systemCode' => $code === null ? null : self::textOf($code)]);
        }

        return new PluginTable('contactFields', [
            new PluginColumn('name', 'Name', PluginCellType::Text),
            new PluginColumn('systemCode', 'System code', PluginCellType::Text),
        ], $rows, $lists !== null && count($names) < $lists->counts['contactFields'], 'Contact fields at the account');
    }

    /**
     * The table of the member groups kept, in the account's order: each group's id, name and description.
     *
     * @param  ?self  $lists  The lists kept; null for none.
     */
    public static function describeMemberGroups(?self $lists): PluginTable
    {
        $rows = [];
        foreach ($lists === null ? [] : $lists->memberGroups as [$id, $name, $description]) {
            $rows[] = self::rowOf(['id' => PluginCell::text((string) $id), 'name' => self::textOf($name), 'description' => self::textOf($description)]);
        }

        return new PluginTable('memberGroups', [
            new PluginColumn('id', 'Id', PluginCellType::Text),
            new PluginColumn('name', 'Name', PluginCellType::Text),
            new PluginColumn('description', 'Description', PluginCellType::Text),
        ], $rows, $lists !== null && count($rows) < $lists->counts['memberGroups'], 'Member groups at the account');
    }

    /**
     * The table of the membership levels kept, in the account's order, each as the import reads it as a plan.
     *
     * @param  ?self  $lists  The lists kept; null for none.
     */
    public static function describeMembershipLevels(?self $lists): PluginTable
    {
        $rows = [];
        $currency = $lists === null ? '' : $lists->currency;
        foreach ($lists === null ? [] : $lists->membershipLevels as $level) {
            $term = $level['planTerm'] === '' ? null : ($level['planTermAssumed'] ? $level['planTerm'].', assumed' : $level['planTerm']);
            $rows[] = self::rowOf([
                'id' => PluginCell::text((string) $level['id']),
                'name' => self::textOf($level['name']),
                'fee' => $level['planPrice'] === null ? null : PluginCell::money(new Money($level['planPrice'], $currency)),
                'term' => $term === null ? null : self::textOf($term),
                'renewsFromJoin' => PluginCell::boolean($level['planRenewsFromJoin']),
                'peopleCovered' => $level['peopleCovered'] === null ? null : PluginCell::number($level['peopleCovered']),
                'needsApproval' => PluginCell::boolean($level['needsApproval']),
                'description' => $level['description'] === null ? null : self::textOf($level['description']),
            ]);
        }

        return new PluginTable('membershipLevels', [
            new PluginColumn('id', 'Id', PluginCellType::Text),
            new PluginColumn('name', 'Name', PluginCellType::Text),
            new PluginColumn('fee', 'Fee', PluginCellType::Money),
            new PluginColumn('term', 'Term', PluginCellType::Text),
            new PluginColumn('renewsFromJoin', 'Renews from the day joined', PluginCellType::Boolean),
            new PluginColumn('peopleCovered', 'People', PluginCellType::Number),
            new PluginColumn('needsApproval', 'Admin approves', PluginCellType::Boolean),
            new PluginColumn('description', 'Description', PluginCellType::Text),
        ], $rows, $lists !== null && count($rows) < $lists->counts['membershipLevels'], 'Membership levels at the account');
    }

    /**
     * Words cut to the most a cell holds, with "…" where they were longer.
     *
     * @param  string  $text  The words.
     */
    public static function cut(string $text): string
    {
        return mb_strlen($text) > PluginCell::TEXT_MAX_LENGTH ? mb_substr($text, 0, PluginCell::TEXT_MAX_LENGTH - 1).'…' : $text;
    }

    /**
     * A cell of words, cut to the most a cell holds; null for words that are empty, which a cell never is.
     *
     * @param  string  $text  The words.
     */
    public static function textOf(string $text): ?PluginCell
    {
        return trim($text) === '' ? null : PluginCell::text(self::cut($text));
    }

    /**
     * A row of the cells given, leaving out each that is null, which is drawn as a dash.
     *
     * @param  array<string, ?PluginCell>  $cells  The cells, by column key.
     */
    public static function rowOf(array $cells): PluginRow
    {
        return new PluginRow(array_filter($cells, static fn (?PluginCell $cell): bool => $cell !== null));
    }

    /**
     * Each field's name with its system code, or null where it has none, from a map of names by name and by
     * system code: a name is a key equal to its value, and its system code the key, other than the name,
     * whose value it is.
     *
     * @param  array<array-key, string>  $fields  The name of each field, by its name and by its system code.
     * @return array<string, ?string>
     */
    private static function namesOf(array $fields): array
    {
        $names = [];
        foreach ($fields as $key => $name) {
            if ((string) $key === $name) {
                $names[$name] ??= null;
            }
        }
        foreach ($fields as $key => $name) {
            if ((string) $key !== $name && array_key_exists($name, $names) && $names[$name] === null) {
                $names[$name] = (string) $key;
            }
        }

        return $names;
    }

    /**
     * A count with its noun, one or many.
     *
     * @param  int  $count  The count.
     * @param  string  $one  The noun for one.
     * @param  string  $many  The noun for any other count.
     */
    public static function describeCount(int $count, string $one, string $many): string
    {
        return $count.' '.($count === 1 ? $one : $many);
    }

    /**
     * A level as the import's plan, in the shape it is kept in.
     *
     * @param  ImportedRecord  $plan  The plan {@see WildApricotImportSource::planOf()} made of it.
     * @return array{id: int, name: string, planPrice: ?int, planTerm: string, planTermAssumed: bool, planRenewsFromJoin: bool, peopleCovered: ?int, needsApproval: bool, description: ?string}
     */
    private static function levelOf(ImportedRecord $plan): array
    {
        $fields = $plan->fields;
        $price = $fields[ImportFields::PLAN_PRICE] ?? null;
        $people = $fields[ImportFields::PEOPLE_COVERED] ?? null;
        $description = $fields[ImportFields::DESCRIPTION] ?? null;

        return [
            'id' => (int) $plan->externalId,
            'name' => (string) $fields[ImportFields::NAME],
            'planPrice' => is_int($price) ? $price : null,
            'planTerm' => (string) $fields[ImportFields::PLAN_TERM],
            'planTermAssumed' => $fields[ImportFields::PLAN_TERM_ASSUMED] === true,
            'planRenewsFromJoin' => $fields[ImportFields::PLAN_RENEWS_FROM_JOIN] === true,
            'peopleCovered' => is_int($people) ? $people : null,
            'needsApproval' => $fields[ImportFields::NEEDS_APPROVAL] === true,
            'description' => is_string($description) ? self::cut($description) : null,
        ];
    }

    /**
     * The contact fields a kept value holds; null for another shape.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value kept.
     * @return ?array<string, string>
     */
    private static function fieldsIn(mixed $value): ?array
    {
        if (! is_array($value) || count($value) > 2 * PluginTable::MOST_ROWS) {
            return null;
        }
        $fields = [];
        foreach ($value as $key => $name) {
            if (! is_string($name)) {
                return null;
            }
            $fields[(string) $key] = $name;
        }

        return $fields;
    }

    /**
     * The member groups a kept value holds; null for another shape.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value kept.
     * @return ?list<array{0: int, 1: string, 2: string}>
     */
    private static function groupsIn(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > PluginTable::MOST_ROWS) {
            return null;
        }
        $groups = [];
        foreach ($value as $group) {
            if (! is_array($group) || count($group) !== 3 || ! is_int($group[0] ?? null) || ! is_string($group[1] ?? null) || ! is_string($group[2] ?? null)) {
                return null;
            }
            $groups[] = [$group[0], $group[1], self::cut($group[2])];
        }

        return $groups;
    }

    /**
     * The membership levels a kept value holds; null for another shape.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value kept.
     * @return ?list<array{id: int, name: string, planPrice: ?int, planTerm: string, planTermAssumed: bool, planRenewsFromJoin: bool, peopleCovered: ?int, needsApproval: bool, description: ?string}>
     */
    private static function levelsIn(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > PluginTable::MOST_ROWS) {
            return null;
        }
        $levels = [];
        foreach ($value as $level) {
            if (! is_array($level)
                || ! is_int($level['id'] ?? null) || ! is_string($level['name'] ?? null) || ! is_string($level['planTerm'] ?? null)
                || ! (is_int($level['planPrice'] ?? null) || ($level['planPrice'] ?? null) === null)
                || ! (is_int($level['peopleCovered'] ?? null) || ($level['peopleCovered'] ?? null) === null)
                || ! (is_string($level['description'] ?? null) || ($level['description'] ?? null) === null)
                || ! is_bool($level['planTermAssumed'] ?? null) || ! is_bool($level['planRenewsFromJoin'] ?? null) || ! is_bool($level['needsApproval'] ?? null)) {
                return null;
            }
            $levels[] = [
                'id' => $level['id'],
                'name' => $level['name'],
                'planPrice' => $level['planPrice'] ?? null,
                'planTerm' => $level['planTerm'],
                'planTermAssumed' => $level['planTermAssumed'],
                'planRenewsFromJoin' => $level['planRenewsFromJoin'],
                'peopleCovered' => $level['peopleCovered'] ?? null,
                'needsApproval' => $level['needsApproval'],
                'description' => isset($level['description']) ? self::cut($level['description']) : null,
            ];
        }

        return $levels;
    }
}
