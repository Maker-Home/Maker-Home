<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Models\Imports\ImportedDocument;
use App\Models\Imports\ImportLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * The one reader and writer of what an import keeps of each invoice and payment it read in full from a
 * source that gives outlines (docs/design.md MIG-2, MIG-3): the moment the source said it last changed,
 * and whether it was brought. A run sets each outline beside it to find the payers whose documents are new
 * here or changed at the source, and reads only those in full. Nothing else about a document is kept
 * between runs: what was brought is in the ledger. A moment is compared with the source's own moment for
 * the same document, never with this server's clock.
 *
 * While the migration that makes its table is pending, nothing is kept and {@see ready()} says so, so the
 * run reads every document in full, as it does from a source that gives no outline.
 */
final class ImportedDocuments
{
    /** How a moment is compared: in universal time, to the microsecond the table keeps. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.u';

    /** How many ids one query looks for at a time. */
    private const int CHUNK = 1000;

    /** Whether the table has been seen; once seen, it is not asked about again. */
    private bool $seen = false;

    /**
     * @param  ConnectionInterface  $database  Asks the catalogue whether the table is there.
     * @param  ImportLinkColumns  $columns  Which links still lead to their records.
     */
    public function __construct(
        private readonly ConnectionInterface $database,
        private readonly ImportLinkColumns $columns,
    ) {}

    /**
     * Whether the table is there to keep what was read.
     */
    public function ready(): bool
    {
        if ($this->seen) {
            return true;
        }
        $row = $this->database->selectOne("select to_regclass('imported_documents') is not null as present");
        $this->seen = is_object($row) && ($row->present ?? false) === true;

        return $this->seen;
    }

    /**
     * The key of one document, as {@see keptOf()} answers by it.
     *
     * @param  ImportKind  $kind  Invoices or payments.
     * @param  string  $outsideId  The source's id for it.
     */
    public static function key(ImportKind $kind, string $outsideId): string
    {
        return $kind->value.':'.$outsideId;
    }

    /**
     * A moment as it is compared; null for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment.
     */
    public static function momentOf(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : CarbonImmutable::instance($moment)->utc()->format(self::MOMENT_FORMAT);
    }

    /**
     * The moment kept for each document of a source read in full, by {@see key()}: null where the source
     * said nothing of when it changed.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @return array<string, ?string>
     */
    public function keptOf(int $pluginId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $kept = [];
        foreach (ImportedDocument::query()->where('plugin_id', $pluginId)->toBase()->select(['kind', 'source_reference', 'source_changed_at'])->cursor() as $row) {
            /** @var object{kind: string, source_reference: string, source_changed_at: ?string} $row */
            $kept[$row->kind.':'.$row->source_reference] = $row->source_changed_at === null ? null : self::momentOf(CarbonImmutable::parse($row->source_changed_at));
        }

        return $kept;
    }

    /**
     * Which of some of the source's ids for people are linked to a person here, so their documents can be
     * placed.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $references  The source's ids for people.
     * @return array<string, true>
     */
    public function placedPeople(int $pluginId, array $references): array
    {
        $placed = [];
        foreach (array_chunk(array_values(array_unique($references)), self::CHUNK) as $chunk) {
            $linked = $this->columns->live(ImportLink::query())->where('plugin_id', $pluginId)->where('kind', ImportLinkKind::Person->value)
                ->whereIn('source_reference', $chunk)->pluck('source_reference')->all();
            foreach ($linked as $reference) {
                $placed[(string) $reference] = true;
            }
        }

        return $placed;
    }

    /**
     * Keep what was read in full of one document, inside the caller's transaction: written where it is new
     * or differs, left alone otherwise.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportKind  $kind  Invoices or payments.
     * @param  string  $outsideId  The source's id for it; never one that could hold a card's number.
     * @param  ?\DateTimeImmutable  $changedAt  When the source said it last changed, as it gave it in full.
     * @param  bool  $brought  Whether it is brought here.
     *
     * @throws \LogicException For a kind that is not a document.
     */
    public function keep(int $pluginId, ImportKind $kind, string $outsideId, ?\DateTimeImmutable $changedAt, bool $brought): void
    {
        if ($kind !== ImportKind::Invoices && $kind !== ImportKind::Payments) {
            throw new \LogicException('Only an invoice or a payment is kept as a document read.');
        }
        if (! $this->ready()) {
            return;
        }
        $row = ImportedDocument::query()->where('plugin_id', $pluginId)->where('kind', $kind->value)->where('source_reference', $outsideId)->first() ?? new ImportedDocument;
        $moment = self::momentOf($changedAt);
        if ($row->exists && self::momentOf($row->source_changed_at) === $moment && $row->brought === $brought) {
            return;
        }
        $row->fill([
            'plugin_id' => $pluginId,
            'kind' => $kind,
            'source_reference' => $outsideId,
            'source_changed_at' => $changedAt === null ? null : CarbonImmutable::instance($changedAt),
            'brought' => $brought,
        ]);
        $row->save();
    }
}
