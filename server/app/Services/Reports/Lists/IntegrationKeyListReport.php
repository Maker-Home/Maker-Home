<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Reports\ListReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of integration keys, declared as a report (docs/design.md REP-3, ADM-1, INT-14, PRM-8), so it
 * can be saved as a view, exported and sent on a schedule: every key made by the end of a day, revoked
 * ones included, the newest first, under the filters of the list `listIntegrationKeys` by the same names.
 * It reads its rows through the list's own query ({@see IntegrationKeyService::listQuery()}), each value
 * checked by the list's own rules, and works each key out as the list's answer does: when it last called
 * and whether it is quiet from {@see KeyHealth}, where it stands and whether it outlives its maker from
 * {@see IntegrationKeyService::standingsOf()}, so each is as the list works it out now.
 *
 * It needs the permission that views keys, which is never held for some keys alone, so the list gives
 * every holder every key and the report does the same. It holds no personal data: no row names a person,
 * since the maker is not a column. No key's text, no part of it, and no key's permissions are a column.
 */
final readonly class IntegrationKeyListReport implements ListReport
{
    /** How many keys are read at once. */
    private const int BATCH = 500;

    /** The list's filters, each a yes or no, in its order. */
    private const array FILTERS = ['quiet', 'revoked', 'readsPersonalData', 'outlivesMaker'];

    /**
     * @param  IntegrationKeyService  $keys  The list's own query, and where each key stands.
     * @param  KeyHealth  $health  When each key last called and whether it is quiet.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private ListFilters $filters,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'integrationKeyList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Integration keys';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every integration key made by the end of a day: its type, where it stands, when it was last used and what it may reach.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Quiet', 'A key expected to call at an interval that has not called within it.'),
            new ReportNumber('Outlives its maker', 'A key still live whose maker can no longer make keys or has left.'),
        ];
    }

    /**
     * The filters of the list of keys, by their names there and in its order.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('quiet', 'Only keys that have, or have not, gone quiet.', ['true', 'false']),
            new ReportParameter('revoked', 'Only keys that are, or are not, revoked.', ['true', 'false']),
            new ReportParameter('readsPersonalData', 'Only keys that do, or do not, read personal data.', ['true', 'false']),
            new ReportParameter('outlivesMaker', 'Only keys that have, or have not, outlived their maker. A key that is revoked or past its end has outlived nobody.', ['true', 'false']),
        ];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('name', 'Name', ReportColumnType::Text),
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('state', 'State', ReportColumnType::Text),
            new ReportColumn('createdAt', 'Made', ReportColumnType::Text),
            new ReportColumn('lastUsedAt', 'Last used', ReportColumnType::Text),
            new ReportColumn('expiresAt', 'Expires', ReportColumnType::Text),
            new ReportColumn('quiet', 'Quiet', ReportColumnType::Boolean),
            new ReportColumn('readsPersonalData', 'Reads personal data', ReportColumnType::Boolean),
            new ReportColumn('outlivesMaker', 'Outlives its maker', ReportColumnType::Boolean),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that views integration keys.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemIntegrationKeyView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * Its list's operation asks nothing for everyone beside the report's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function listPermissions(): array
    {
        return [];
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past day tells when each key was made, which the list shows already.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * The keys made by the query's moment that the list's filters keep, in the list's order, read a batch
     * at a time, each batch's health, makers and standings read together. A filter the list would refuse
     * finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListIntegrationKeysRequest, $query->parameters)) {
            return [];
        }
        $given = [];
        foreach (self::FILTERS as $filter) {
            $value = $query->parameter($filter);
            $given[$filter] = $value === null ? null : $value === 'true';
        }
        $keys = $this->keys->listQuery($given['quiet'], $given['revoked'], $given['readsPersonalData'], $given['outlivesMaker'])
            ->where('integration_keys.created_at', '<=', $query->atText());
        $rows = [];
        foreach ($keys->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<IntegrationKey> $batch */
            $batch = array_values($chunk->all());
            $health = $this->health->of($batch);
            $standings = $this->keys->standingsOf($batch);
            foreach ($batch as $key) {
                $standing = $standings[$key->id];
                $rows[] = new ReportRowValues(null, [
                    'name' => $key->name,
                    'type' => $key->type()->value,
                    'state' => $standing->state->value,
                    'createdAt' => self::moment($key->created_at),
                    'lastUsedAt' => self::moment($health[$key->id]->lastUsedAt ?? null),
                    'expiresAt' => self::moment($key->expires_at),
                    'quiet' => $health[$key->id]->quiet ?? false,
                    'readsPersonalData' => KeyStanding::readsPersonalData($key->givenPermissions()),
                    'outlivesMaker' => $standing->outlivesMaker,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * A moment as a cell writes it, in UTC; null for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment.
     */
    private static function moment(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
