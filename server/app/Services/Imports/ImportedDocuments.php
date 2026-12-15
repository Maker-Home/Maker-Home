<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Imports\ImportedDocument;
use App\Models\Imports\ImportLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one reader and writer of what an import keeps of each invoice, payment and session it read in full from
 * a source that gives outlines (docs/design.md MIG-2, MIG-3, MIG-6): the moment the source said it last
 * changed, or for a session the last moment the source gives it, and whether it was brought. A run sets each
 * outline beside it to find the payers whose documents are new here or changed at the source, and the
 * sessions that need a read in full, and reads only those in full. Nothing else about a document is kept
 * between runs: what was brought is in the ledger, or is the session. A moment is compared with the source's
 * own moment for the same document, never with this server's clock.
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
     * @param  ConnectionResolverInterface  $connections  Asks the catalogue whether the table is there. Its default connection is asked at each call.
     * @param  ImportLinkColumns  $columns  Which links still lead to their records.
     */
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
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
        $row = $this->connections->connection()->selectOne("select to_regclass('imported_documents') is not null as present");
        $this->seen = is_object($row) && ($row->present ?? false) === true;

        return $this->seen;
    }

    /**
     * The key of one document, as {@see keptOf()} answers by it.
     *
     * @param  ImportType  $type  Invoices, payments or sessions.
     * @param  string  $externalId  The source's id for it.
     */
    public static function key(ImportType $type, string $externalId): string
    {
        return $type->value.':'.$externalId;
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
        foreach (ImportedDocument::query()->where('plugin_id', $pluginId)->toBase()->select(['type', 'source_reference', 'source_changed_at'])->cursor() as $row) {
            /** @var object{type: string, source_reference: string, source_changed_at: ?string} $row */
            $kept[$row->type.':'.$row->source_reference] = $row->source_changed_at === null ? null : self::momentOf(CarbonImmutable::parse($row->source_changed_at));
        }

        return $kept;
    }

    /**
     * What is kept of each record of one type read in full from a source, by the source's id: the moment
     * kept, null where the source gave none, and whether it was brought.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportType  $type  The type.
     * @return array<string, array{moment: ?string, brought: bool}>
     */
    public function keptRowsOf(int $pluginId, ImportType $type): array
    {
        if (! $this->ready()) {
            return [];
        }
        $kept = [];
        foreach (ImportedDocument::query()->where('plugin_id', $pluginId)->where('type', $type->value)->toBase()->select(['source_reference', 'source_changed_at', 'brought'])->cursor() as $row) {
            /** @var object{source_reference: string, source_changed_at: ?string, brought: bool} $row */
            $kept[(string) $row->source_reference] = ['moment' => $row->source_changed_at === null ? null : self::momentOf(CarbonImmutable::parse($row->source_changed_at)), 'brought' => (bool) $row->brought];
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
            $linked = $this->columns->live(ImportLink::query())->where('plugin_id', $pluginId)->where('type', ImportLinkType::Person->value)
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
     * @param  ImportType  $type  Invoices, payments or sessions.
     * @param  string  $externalId  The source's id for it; never one that could hold a card's number.
     * @param  ?\DateTimeImmutable  $changedAt  When the source said it last changed, as it gave it in full; for a session, the last moment its outline gives it.
     * @param  bool  $brought  Whether it is brought here.
     *
     * @throws \LogicException For a type that is not kept as read.
     */
    public function keep(int $pluginId, ImportType $type, string $externalId, ?\DateTimeImmutable $changedAt, bool $brought): void
    {
        if ($type !== ImportType::Invoices && $type !== ImportType::Payments && $type !== ImportType::Events) {
            throw new \LogicException('Only an invoice, a payment or an event is kept as a record read.');
        }
        if (! $this->ready()) {
            return;
        }
        $row = ImportedDocument::query()->where('plugin_id', $pluginId)->where('type', $type->value)->where('source_reference', $externalId)->first() ?? new ImportedDocument;
        $moment = self::momentOf($changedAt);
        if ($row->exists && self::momentOf($row->source_changed_at) === $moment && $row->brought === $brought) {
            return;
        }
        $row->fill([
            'plugin_id' => $pluginId,
            'type' => $type,
            'source_reference' => $externalId,
            'source_changed_at' => $changedAt === null ? null : CarbonImmutable::instance($changedAt),
            'brought' => $brought,
        ]);
        $row->save();
    }

    /**
     * Forget what was kept of one document read in full, inside the caller's transaction: for a session
     * still to come that is now placed, which keeps nothing until it ends.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportType  $type  Invoices, payments or sessions.
     * @param  string  $externalId  The source's id for it.
     */
    public function forget(int $pluginId, ImportType $type, string $externalId): void
    {
        if (! $this->ready()) {
            return;
        }
        ImportedDocument::query()->where('plugin_id', $pluginId)->where('type', $type->value)->where('source_reference', $externalId)->first()?->delete();
    }
}
