<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginAction;
use App\Contracts\Capabilities\PluginActions;
use App\Contracts\Capabilities\PluginCell;
use App\Contracts\Capabilities\PluginFact as Fact;
use App\Contracts\Capabilities\PluginFacts as Facts;
use App\Contracts\Capabilities\PluginForm;
use App\Contracts\Capabilities\PluginRecordReference;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginTable;
use App\Contracts\Capabilities\PluginText;
use App\Enums\Integrations\PluginCellType;
use App\Enums\Integrations\PluginReferenceType;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Services\Integrations\PluginCellReferences;
use App\Services\Integrations\PluginPages;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Makes the answer for the sections a plugin describes of its page (INT-6, API-5): each as the contract's
 * section of its type. A table answers one page of its rows, paged by the shared pager over what the plugin
 * gave, and the records the cells of that page name are read in one statement for each type. An action
 * says whether the caller may press it.
 */
final readonly class PluginOwnSections
{
    /**
     * @param  PluginPages  $pages  Whether the caller holds an action's permission.
     * @param  PluginCellReferences  $references  The records the cells name.
     * @param  CursorPager  $pager  Pages a table's rows.
     */
    public function __construct(
        private PluginPages $pages,
        private PluginCellReferences $references,
        private CursorPager $pager,
    ) {}

    /**
     * The sections, each a table at its first page with its total.
     *
     * @param  list<PluginText|PluginTable|PluginForm|PluginActions|Facts>  $sections  The sections the caller may be shown.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  Caller  $caller  Who is calling.
     * @return list<PluginSection>
     */
    public function list(array $sections, InstalledPlugin $plugin, Caller $caller): array
    {
        $made = [];
        foreach ($sections as $section) {
            $one = $this->one($section, $plugin, $caller, new PageRequest(returnTotalSize: true));
            if ($one instanceof PluginSection) {
                $made[] = $one;
            }
        }

        return $made;
    }

    /**
     * One section, a table at the page asked.
     *
     * @param  PluginText|PluginTable|PluginForm|PluginActions|Facts  $section  The section, which the caller may be shown.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  Caller  $caller  Who is calling.
     * @param  PageRequest  $page  The page of a table asked.
     * @return PluginSection|Refusal A refusal with code `invalidArgument` for a cursor this table did not give.
     */
    public function one(PluginText|PluginTable|PluginForm|PluginActions|Facts $section, InstalledPlugin $plugin, Caller $caller, PageRequest $page): PluginSection|Refusal
    {
        $entry = fn (PluginAction $action): PluginActionEntry => PluginActionEntry::of($action, $this->pages->canInvoke($action, $caller));

        return match (true) {
            $section instanceof PluginText => PluginSection::ofText($section->key, $section->title, PluginTextSection::of($section)),
            $section instanceof Facts => PluginSection::ofFacts(new PluginFacts(array_map(static fn (Fact $fact): PluginFact => PluginFact::of($fact), $section->facts)), $section->key, $section->title),
            $section instanceof PluginForm => PluginSection::ofForm($section->key, $section->title, new PluginFormSection(array_map(PluginFormField::of(...), $section->fields), $entry($section->action))),
            $section instanceof PluginActions => PluginSection::ofActions($section->key, $section->title, new PluginActionsSection(array_map($entry, $section->actions))),
            default => $this->table($section, $plugin, $page),
        };
    }

    /**
     * A table at a page.
     *
     * @param  PluginTable  $table  The table.
     * @param  InstalledPlugin  $plugin  The plugin, whose table the cursor is bound to.
     * @param  PageRequest  $page  The page asked.
     */
    private function table(PluginTable $table, InstalledPlugin $plugin, PageRequest $page): PluginSection|Refusal
    {
        $places = array_keys($table->rows);
        $sliced = $this->pager->slice($places, $page, static fn (int $place): string => (string) $place, $table->hasMore, 'pluginSection:'.$plugin->id->value.':'.$table->key);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }
        $shown = array_map(static fn (int $place): PluginRow => $table->rows[$place], $sliced->items);
        $named = $this->references->read(self::namedIn($shown));
        $rows = array_map(static fn (PluginRow $row): PluginTableRow => self::row($table, $row, $named), $shown);

        return PluginSection::ofTable($table->key, $table->title, new PluginTableSection(array_map(PluginColumnHeading::of(...), $table->columns), $rows, $sliced->nextCursor, $sliced->previousCursor, $sliced->totalSize, $sliced->totalSizeIsMore));
    }

    /**
     * A row as the contract gives it.
     *
     * @param  PluginTable  $table  The table, whose columns order the cells.
     * @param  PluginRow  $row  The row.
     * @param  array<string, array<string, Reference>>  $named  The records the cells name, by type and id.
     */
    private static function row(PluginTable $table, PluginRow $row, array $named): PluginTableRow
    {
        $cells = [];
        foreach ($table->columns as $column) {
            $cell = $row->cells[$column->key] ?? null;
            if ($cell !== null) {
                $cells[] = self::cell($column->key, $cell, $named);
            }
        }

        return new PluginTableRow($cells);
    }

    /**
     * A cell as the contract gives it.
     *
     * @param  string  $column  The key of its column.
     * @param  PluginCell  $cell  The cell.
     * @param  array<string, array<string, Reference>>  $named  The records the cells name, by type and id.
     */
    private static function cell(string $column, PluginCell $cell, array $named): PluginTableCell
    {
        if ($cell->type === PluginCellType::Reference && $cell->reference !== null) {
            $type = $cell->reference->recordType;
            $found = $named[$type->value][$cell->reference->id] ?? null;

            return $type === PluginReferenceType::Person
                ? new PluginTableCell($column, recordType: $type, person: $found)
                : new PluginTableCell($column, recordType: $type, reference: $found);
        }

        return new PluginTableCell(
            $column,
            text: $cell->text,
            number: $cell->number,
            money: $cell->money === null ? null : Money::of($cell->money),
            at: $cell->at,
            boolean: $cell->boolean,
            tone: $cell->tone,
        );
    }

    /**
     * The records the cells of some rows name.
     *
     * @param  list<PluginRow>  $rows  The rows.
     * @return list<PluginRecordReference>
     */
    private static function namedIn(array $rows): array
    {
        $named = [];
        foreach ($rows as $row) {
            foreach ($row->cells as $cell) {
                if ($cell->reference !== null) {
                    $named[] = $cell->reference;
                }
            }
        }

        return $named;
    }
}
