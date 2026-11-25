<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Support\Api\PathRecords;
use App\Support\PublicId;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * The table of ids of none (SEC-10): every operation whose path names a record, asked by every type of caller of
 * the table of holders, on the same world, once with the records the world chooses and then with each id of its
 * path replaced in turn by a well-formed id of no record, by a badly shaped id and, for a parameter that is a part
 * of the one before it, by a real record of its type under another parent; and the four operations that name a
 * record in their body, with that id replaced by one of no record. The public operations whose read is refused
 * by a permission are asked too, with a draft event, a plan not sold online, an item not offered and a retired
 * document in place of the world's records. Each cell is written as the table of holders writes it.
 *
 * `missing.tsv` is written from the code it runs on where `MH_MISSING_WRITE` is set, and asked again otherwise.
 * Beside each row's cells it keeps each caller's refusal, decoded, for the test that compares two of them.
 */
abstract class MissingTable extends HoldersTable
{
    /** The table, beside this class. */
    protected const string MISSING = __DIR__.'/missing.tsv';

    /** The row of the records the world chose. */
    public const string BASE = 'base';

    /** The row of a public operation asked of a record its read refuses without a permission. */
    public const string HIDDEN = 'hidden';

    /** The row of a well-formed id of no record. */
    public const string NONE = 'none';

    /** The row of a badly shaped id. */
    public const string BADLY_SHAPED = 'badlyShaped';

    /** The row of a real record of the part's type under another parent. */
    public const string OTHER_PARENT = 'otherParent';

    /** The body records: the operation, and the field of its body that names a record. */
    public const array BODY_RECORDS = ['addCourseInstructor' => 'personId', 'addGuardian' => 'guardianPersonId', 'pointCheckInTablet' => 'hardwareId', 'tieChatAccount' => 'pluginId'];

    /** The column of the record each parent's part names its parent by. */
    private const array PARENT_COLUMNS = ['personId' => 'person_id', 'documentId' => 'document_id', 'courseId' => 'course_id', 'eventId' => 'event_id', 'itemId' => 'item_id', 'membershipId' => 'membership_id', 'queueKey' => 'queue_id'];

    /** @var ?array{0: string, 1: string, 2: string} The replacement the next calls are made with: where (`path` or `body`), the name, the value. */
    private ?array $replacing = null;

    /** Whether the row being asked names a record the world holds none of, so it is not kept. */
    private bool $unmade = false;

    /** @var array<string, array<string, array<string, array<string, mixed>>>> Each row's refusals, by row's name and caller. */
    protected array $refusals = [];

    /**
     * The value that replaces an id: a well-formed one of no record, or a badly shaped one, by what the parameter
     * names (a public id, a number, a version, or a key of a list).
     *
     * @param  string  $parameter  The parameter.
     * @param  string  $type  {@see self::NONE} or {@see self::BADLY_SHAPED}.
     */
    public static function replacement(string $parameter, string $type): string
    {
        if ($type === self::BADLY_SHAPED) {
            return 'not an id!';
        }

        return match (true) {
            str_ends_with($parameter, 'Number') => '987654',
            str_ends_with($parameter, 'Version') => '98.76.54',
            str_ends_with($parameter, 'Id') => PublicId::fromBits(str_repeat("\x5A", 16))->value,
            default => 'noSuchKey',
        };
    }

    /**
     * The name of a row of the table.
     *
     * @param  string  $asker  The asker.
     * @param  string  $parameter  The parameter replaced, or `-`.
     * @param  string  $type  The row's type.
     */
    public static function rowName(string $asker, string $parameter, string $type): string
    {
        return $asker."\t".$parameter."\t".$type;
    }

    /**
     * Ask every operation that names a record, as {@see self} says: each row's cells, by row's name and caller.
     *
     * @return array<string, array<string, string>>
     */
    protected function measureMissing(): array
    {
        $askers = array_values(array_filter($this->world(), static fn (HolderAsker $asker): bool => $asker->type === HolderAsker::OPERATION));
        $askers = [...$askers, ...$this->publicAskers()];
        usort($askers, static fn (HolderAsker $a, HolderAsker $b): int => strcmp($a->name, $b->name));
        // The operations whose route keeps its own transactions are asked last, as the table of holders asks them,
        // since what they write is not rolled back.
        $askers = [...array_filter($askers, fn (HolderAsker $asker): bool => ! $this->keepsOwnTransactions($asker)), ...array_filter($askers, $this->keepsOwnTransactions(...))];
        $hidden = $this->hiddenRecords();
        $rows = [];
        foreach ($askers as $asker) {
            $parameters = $asker->parameters();
            $body = self::BODY_RECORDS[$asker->operationId] ?? null;
            if ($parameters === [] && $body === null) {
                continue;
            }
            $this->rowOf($rows, $asker, '-', self::BASE, null);
            foreach ($parameters as $at => $parameter) {
                if (isset($hidden[$parameter]) && $this->isPublic($asker)) {
                    $this->rowOf($rows, $asker, $parameter, self::HIDDEN, ['path', $parameter, $hidden[$parameter]]);
                }
                $this->rowOf($rows, $asker, $parameter, self::NONE, ['path', $parameter, self::replacement($parameter, self::NONE)]);
                $this->rowOf($rows, $asker, $parameter, self::BADLY_SHAPED, ['path', $parameter, self::replacement($parameter, self::BADLY_SHAPED)]);
                $parent = $this->partOf($parameter);
                if ($parent !== null && in_array($parent, array_slice($parameters, 0, $at), true)) {
                    $this->rowOf($rows, $asker, $parameter, self::OTHER_PARENT, ['other', $parameter, $parent]);
                }
            }
            if ($body !== null) {
                $this->rowOf($rows, $asker, $body, self::NONE, ['body', $body, self::replacement($body, self::NONE)]);
            }
        }

        return $rows;
    }

    /**
     * Write the table from what the code answers.
     */
    protected function writeMissing(): void
    {
        $rows = $this->measureMissing();
        $columns = HolderCallers::columns();
        $lines = ["asker\tparameter\ttype\t".implode("\t", $columns)];
        foreach ($rows as $name => $cells) {
            $lines[] = $name."\t".implode("\t", array_map(static fn (string $column): string => $cells[$column] ?? '-', $columns));
        }
        file_put_contents(self::MISSING, implode("\n", $lines)."\n");
        $this->assertNotSame([], $rows);
        fwrite(STDERR, 'Rows: '.count($rows).', callers: '.count($columns).".\n".implode("\n", $this->uncalled)."\n");
    }

    /**
     * The table as it was written: each row's cells, by row's name and caller.
     *
     * @return array<string, array<string, string>>
     */
    protected function missingTable(): array
    {
        $lines = file(self::MISSING, FILE_IGNORE_NEW_LINES) ?: [];
        $header = array_slice(explode("\t", (string) array_shift($lines)), 3);
        $rows = [];
        foreach ($lines as $line) {
            $cells = explode("\t", $line);
            $rows[implode("\t", array_slice($cells, 0, 3))] = array_combine($header, array_slice($cells, 3));
        }

        return $rows;
    }

    /**
     * The parameter a path parameter is a part of, as its resolver declares it; null where it is judged as a first
     * record or has no resolver.
     *
     * @param  string  $parameter  The parameter.
     */
    protected function partOf(string $parameter): ?string
    {
        $resolvers = $this->app->make(PathRecords::class);

        return $resolvers->has($parameter) ? $resolvers->resolverFor($parameter)->partOf() : null;
    }

    /**
     * Whether an asker's operation is public.
     *
     * @param  HolderAsker  $asker  The asker.
     */
    protected function isPublic(HolderAsker $asker): bool
    {
        return ((new HolderAskers($this->contract(), []))->operations()[$asker->operationId]['permission'] ?? 'public') === 'public';
    }

    /**
     * What the table of ids of none asks beyond the world ({@see HolderMakings::forMissing()}).
     *
     * @param  HolderMakings  $makings  Makes records as an admin would.
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions.
     * @return list<string> What could not be made, with the reason.
     */
    #[\Override]
    protected function madeBeyond(HolderMakings $makings, \Closure $call): array
    {
        return $makings->forMissing($call);
    }

    /**
     * The path's values and the body, with the replacement the row is asked with in place of the world's id.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  array<string, string>  $values  The path's values.
     * @param  ?array<string, mixed>  $body  The body, its placeholders filled.
     * @return array{0: array<string, string>, 1: ?array<string, mixed>}
     */
    #[\Override]
    protected function varied(HolderAsker $asker, array $values, ?array $body): array
    {
        if ($this->replacing === null) {
            return [$values, $body];
        }
        [$where, $name, $value] = $this->replacing;
        if ($where === 'body') {
            $body = [...($body ?? []), $name => $value];
        } elseif ($where === 'other') {
            $other = $this->underAnotherParent($name, $value, $values);
            $this->unmade = $this->unmade || $other === null;
            $values[$name] = $other ?? $values[$name];
        } else {
            $values[$name] = $value;
        }

        return [$values, $body];
    }

    /**
     * Ask one row and keep its cells and refusals; an other parent's row only where the world holds such a record.
     *
     * @param  array<string, array<string, string>>  $rows  The rows so far.
     * @param  HolderAsker  $asker  The asker.
     * @param  string  $parameter  The parameter replaced, or `-`.
     * @param  string  $type  The row's type.
     * @param  ?array{0: string, 1: string, 2: string}  $replacing  The replacement, or null for the world's records.
     */
    private function rowOf(array &$rows, HolderAsker $asker, string $parameter, string $type, ?array $replacing): void
    {
        $this->replacing = $replacing;
        $this->unmade = false;
        try {
            $cells = $this->row($asker);
        } catch (\Throwable $thrown) {
            $this->uncalled[] = $asker->name.' '.$parameter.' '.$type.': '.$thrown->getMessage();
            $cells = [];
        } finally {
            $this->replacing = null;
        }
        if ($cells === [] || $this->wasUnmade()) {
            return;
        }
        $name = self::rowName($asker->name, $parameter, $type);
        $rows[$name] = $cells;
        $this->refusals[$name] = $this->rowErrors;
    }

    /**
     * Whether the row last asked named a record of another parent the world holds none of, which
     * {@see self::varied()} says as the row is asked.
     */
    private function wasUnmade(): bool
    {
        return $this->unmade;
    }

    /**
     * A real record of a part's type under another parent than the one the path names, by public id; null where
     * the world holds none.
     *
     * @param  string  $parameter  The part's parameter.
     * @param  string  $parent  The parameter of its parent.
     * @param  array<string, string>  $values  The path's values.
     */
    private function underAnotherParent(string $parameter, string $parent, array $values): ?string
    {
        $db = $this->app->make(ConnectionInterface::class);
        $world = $this->holderWorld();
        $column = self::PARENT_COLUMNS[$parent] ?? null;
        if ($parameter === 'documentVersionNumber') {
            $document = $db->table('documents')->where('public_id', $values[$parent] ?? '')->value('id');
            $number = $db->table('document_versions')->where('document_id', '<>', $document)->whereNotIn('number', $db->table('document_versions')->where('document_id', $document)->select('number'))->value('number');

            return $number === null ? null : (string) $number;
        }
        if ($parameter === 'queueItemId') {
            return $this->itemOfAnotherQueue((string) ($values[$parent] ?? ''));
        }
        $table = $world->tableOf($parameter);
        $parentTable = $parent === 'queueKey' ? 'queues' : $world->tableOf($parent);
        if ($table === null || $parentTable === null || $column === null) {
            return null;
        }
        $key = $db->table($parentTable)->where($parent === 'queueKey' ? 'key' : 'public_id', $values[$parent] ?? '')->value('id');
        $other = $db->table($table)->whereNotNull($column)->where($column, '<>', $key ?? 0)->orderBy('id')->value('public_id');

        return $other === null ? null : (string) $other;
    }

    /**
     * The id of an item of a queue other than the one named, as an admin lists it; null where no other queue
     * holds one.
     *
     * @param  string  $queueKey  The queue the path names.
     */
    private function itemOfAnotherQueue(string $queueKey): ?string
    {
        $db = $this->app->make(ConnectionInterface::class);
        foreach ($db->table('queues')->where('queue_key', '<>', $queueKey)->orderBy('queue_key')->pluck('queue_key')->all() as $other) {
            $items = (array) ($this->asAdmin('listQueueItems', ['queueKey' => (string) $other], null)['items'] ?? []);
            $id = ((array) ($items[0] ?? []))['id'] ?? null;
            if (is_string($id)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The public operations whose path names a record, as askers.
     *
     * @return list<HolderAsker>
     */
    private function publicAskers(): array
    {
        $only = (string) getenv('MH_HOLDERS_ONLY');
        $bodies = $this->bodies();
        $found = [];
        foreach ((new HolderAskers($this->contract(), []))->operations() as $name => $operation) {
            if ($operation['permission'] !== 'public' || ! str_contains($operation['path'], '{') || ($only !== '' && preg_match('/'.$only.'/', $name) !== 1)) {
                continue;
            }
            $found[] = new HolderAsker($name, $name, $operation['method'], $operation['path'], $operation['ifMatch'], HolderAsker::OPERATION, '', $bodies[$name] ?? null);
        }

        return $found;
    }

    /**
     * The records a public read refuses without a permission, from the sample set: a draft event, a plan not
     * sold online, an item not offered and a retired document, by the parameter that names each; one the sample
     * set holds none of is left out.
     *
     * @return array<string, string>
     */
    private function hiddenRecords(): array
    {
        $db = $this->app->make(ConnectionInterface::class);
        $found = [
            'eventId' => $db->table('events')->whereNull('published_at')->where('private', false)->orderBy('id')->value('public_id'),
            'planId' => $db->table('plans')->where(static fn (Builder $plan): Builder => $plan->where('public_can_buy', false)->orWhere('needs_approval', true))->orderBy('id')->value('public_id'),
            'itemId' => $db->table('items')->where('offered', false)->orderBy('id')->value('public_id'),
            'documentId' => $db->table('documents')->whereNotNull('retired_at')->orderBy('id')->value('public_id'),
        ];

        return array_map(strval(...), array_filter($found, static fn (mixed $value): bool => $value !== null));
    }
}
