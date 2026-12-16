<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditFingerprinter;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WriteGuard;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\System\PublicIdRewriteReport;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Gives every id that is not {@see PublicId::LENGTH} characters a new one of that length, once, in one
 * transaction (docs/codingStandards.md, Database and data; `mh oneoff rewrite-public-ids`). Nothing resolves
 * an old id afterwards.
 *
 * It runs as a migration's work ({@see MigrationWindow::during()}), since it writes every table and the audit
 * trail around the audit path, and it writes no entry. In the one transaction:
 *
 * 1. Every row of every table that has a `public_id` column, and every job queue item (whose id is
 *    kept in its payload), whose id is not of the length is given a new id from {@see PublicIdGenerator},
 *    one that no row carries, kept in a temporary map of old to new. So is every record the audit trail
 *    names that is no longer on file, so its history and every mention of it move with the rest. An id
 *    that two tables both carry is given one new id in both.
 * 2. The `cache` table is emptied: the server's cache store is the database (server/config/cache.php),
 *    what it holds is made again when next asked for, and a cached value is PHP serialized text that a
 *    later read would refuse if a length in it were wrong.
 * 3. The map is applied to every text and JSON column of every table that names a record by its id, found
 *    by value and not by a list: a whole value that is an old id is replaced, and so is every old id that
 *    stands alone inside a longer value (`referral:<id>`, a hook's ids, a setting keyed by person, a queued
 *    job's payload). A PHP serialized string, `s:<length>:"<text>"`, is read whole, its quote escaped once
 *    for each JSON text it sits in (a queued job's command is serialized text inside the payload's JSON),
 *    and its length is written again for the text it holds after the ids in it are replaced. A `body` or
 *    `kept_body` column is left, since it holds prose or what was sent or received, which is kept as it was;
 *    so are a column the keyring encrypted (`encrypted_…`), a token, a hash and a fingerprint, since no id
 *    stands in them as text. Only an id in the map is replaced, and every id in the map is one a row
 *    carried, so no other text of the length is touched: a request's id is kept as it was.
 * 4. The audit trail's chain is made again from its first changed entry (docs/design.md AUD-6): every
 *    fingerprint is taken again over the entry as it now reads, with the one before. The chain is walked
 *    first and the run is refused where it is broken, so the run never hides a break. A record of a backup
 *    that names the trail's last place is given that place's new fingerprint, so the next backup's check
 *    against its copy holds; a copy of the trail made before the run holds the old fingerprints.
 *
 * The refusing triggers of the trail and the ledger stand down for the transaction and stand again in it,
 * and every foreign key that names a `public_id` is dropped and made again with the same definition, so it
 * is checked whole at the end.
 */
final readonly class PublicIdRewrite
{
    /** How many rows are read at a time. */
    private const int CHUNK = 1000;

    /** The temporary map of old ids to new. */
    private const string MAP = 'public_id_rewrite_map';

    /** The temporary list of ids of the length already kept, which no new id may be. */
    private const string KEPT = 'public_id_rewrite_kept';

    /** @var list<string> The columns left: prose and what was sent or received, kept as it was, and tokens, hashes and fingerprints, in which no id stands as text. */
    private const array LEFT = ['public_id', 'body', 'kept_body', 'token', 'hash', 'fingerprint', 'previous_fingerprint', 'audit_last_fingerprint'];

    /** The tables of the job queue whose payloads keep each job queue item's id. */
    private const array JOB_TABLES = ['jobs', 'failed_jobs'];

    /** A run of letters and digits that stands alone inside a longer text. */
    private const string WORD = '/(?<![A-Za-z0-9])[A-Za-z0-9]+(?![A-Za-z0-9])/';

    /** The start of a PHP serialized string, `s:<length>:"`, its quote escaped once for each JSON text it sits in. */
    private const string SERIALIZED = '/(?<![A-Za-z0-9])s:(\d+):(\\\\*)"/';

    /** @var list<int> The ways a JSON text may have been written, tried in turn to write a serialized string again as it was. */
    private const array JSON_WAYS = [\JSON_UNESCAPED_UNICODE, 0, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES, \JSON_UNESCAPED_SLASHES];

    /**
     * @param  ConnectionResolverInterface  $connections  The database; its default connection is asked at each use.
     * @param  PublicIdGenerator  $ids  Draws the new ids.
     * @param  MigrationWindow  $migrations  Lets the run write as a migration's work.
     * @param  AuditChainVerifier  $verifier  Walks the trail's chain before the run.
     * @param  AuditFingerprinter  $fingerprinter  Takes each fingerprint again.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PublicIdGenerator $ids,
        private MigrationWindow $migrations,
        private AuditChainVerifier $verifier,
        private AuditFingerprinter $fingerprinter,
    ) {}

    /**
     * How many ids each table holds that are not of the length, the job queue items included: what a run would
     * give new ids. Empty when there is nothing to do.
     *
     * @return array<string, int> By table.
     */
    public function survey(): array
    {
        $connection = $this->connections->connection();
        $counts = [];
        foreach ($this->tablesWithIds($connection) as $table) {
            $count = $connection->table($table)->whereRaw('length(public_id) <> ?', [PublicId::LENGTH])->count();
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }
        $items = count($this->jobQueueItemIds($connection));
        if ($items > 0) {
            $counts['job queue items'] = $items;
        }

        return $counts;
    }

    /**
     * Give every id that is not of the length a new one, and write the map wherever an old id is named.
     *
     * @throws \RuntimeException When the trail's chain is broken before the run.
     */
    public function run(): PublicIdRewriteReport
    {
        $verdict = $this->verifier->verify();
        if (! $verdict->isWhole()) {
            throw new \RuntimeException('The audit trail\'s chain is broken before the run: '.$verdict->reason.' Remaking the chain would hide it, so nothing was changed.');
        }

        return $this->migrations->during(function (): PublicIdRewriteReport {
            $connection = $this->connections->connection();

            return $connection->transaction(function () use ($connection): PublicIdRewriteReport {
                $triggered = $this->tablesWithTriggers($connection);
                foreach ($triggered as $table) {
                    $connection->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
                }
                $foreignKeys = $this->foreignKeysToIds($connection);
                foreach ($foreignKeys as $key) {
                    $connection->statement("ALTER TABLE {$key['table']} DROP CONSTRAINT {$key['name']}");
                }

                $this->makeMap($connection);
                $given = [];
                foreach ($this->tablesWithIds($connection) as $table) {
                    $count = $connection->update("UPDATE {$table} AS t SET public_id = m.new FROM ".self::MAP.' AS m WHERE t.public_id = m.old');
                    if ($count > 0) {
                        $given[$table] = $count;
                    }
                }
                $clients = $connection->select('SELECT c.name, m.old, m.new FROM oauth_clients AS c JOIN '.self::MAP.' AS m ON m.new = c.public_id ORDER BY c.name');
                $connection->statement('TRUNCATE cache');
                $named = $this->applyMap($connection);
                $rechained = $this->rechain($connection);
                $connection->update('UPDATE backup_runs AS b SET audit_last_fingerprint = a.fingerprint FROM audit_entries AS a WHERE a.sequence = b.audit_last_sequence AND a.fingerprint <> b.audit_last_fingerprint');

                foreach ($foreignKeys as $key) {
                    $connection->statement("ALTER TABLE {$key['table']} ADD CONSTRAINT {$key['name']} {$key['definition']}");
                }
                foreach ($triggered as $table) {
                    $connection->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
                }
                $connection->statement('DROP TABLE '.self::MAP);
                $connection->statement('DROP TABLE '.self::KEPT);

                return new PublicIdRewriteReport(
                    $given,
                    $named,
                    $rechained,
                    array_map(static fn (object $client): array => ['name' => self::text($client, 'name'), 'old' => self::text($client, 'old'), 'new' => self::text($client, 'new')], array_values($clients)),
                );
            });
        });
    }

    /**
     * Fill the map: a new id for every old one, the job queue items included, none of them one a row carries.
     *
     * @param  ConnectionInterface  $connection  The run's connection.
     */
    private function makeMap(ConnectionInterface $connection): void
    {
        $connection->statement('CREATE TEMPORARY TABLE '.self::MAP.' (old text PRIMARY KEY, new text NOT NULL UNIQUE) ON COMMIT DROP');
        $connection->statement('CREATE TEMPORARY TABLE '.self::KEPT.' (id text PRIMARY KEY) ON COMMIT DROP');
        $tables = $this->tablesWithIds($connection);
        foreach ($tables as $table) {
            $connection->insert('INSERT INTO '.self::KEPT." (id) SELECT public_id FROM {$table} WHERE length(public_id) = ? ON CONFLICT DO NOTHING", [PublicId::LENGTH]);
        }
        foreach ($tables as $table) {
            $after = '';
            do {
                $olds = $connection->table($table)->whereRaw('length(public_id) <> ?', [PublicId::LENGTH])->where('public_id', '>', $after)
                    ->orderBy('public_id')->limit(self::CHUNK)->pluck('public_id')->all();
                $this->mapAll($connection, array_values(array_map(static fn (mixed $old): string => is_scalar($old) ? (string) $old : '', $olds)));
                $last = end($olds);
                $after = is_scalar($last) ? (string) $last : $after;
            } while (count($olds) === self::CHUNK);
        }
        $this->mapAll($connection, $this->jobQueueItemIds($connection));
        $gone = $connection->table(WriteGuard::AUDIT_ENTRIES)->whereRaw('length(record_public_id) <> ?', [PublicId::LENGTH])->whereRaw("record_public_id ~ '^[A-Za-z0-9]+$'")
            ->distinct()->orderBy('record_public_id')->pluck('record_public_id')->all();
        foreach (array_chunk(array_map(strval(...), $gone), self::CHUNK) as $chunk) {
            $this->mapAll($connection, $chunk);
        }
    }

    /**
     * Give each of some old ids not yet in the map a new id, drawing again any that is taken.
     *
     * @param  ConnectionInterface  $connection  The run's connection.
     * @param  list<string>  $olds  The old ids.
     */
    private function mapAll(ConnectionInterface $connection, array $olds): void
    {
        $waiting = $olds === [] ? [] : array_values(array_diff($olds, $connection->table(self::MAP)->whereIn('old', $olds)->pluck('old')->all()));
        while ($waiting !== []) {
            $rows = [];
            $bindings = [];
            foreach ($waiting as $old) {
                $rows[] = '(?, ?)';
                array_push($bindings, $old, $this->ids->next()->value);
            }
            $mapped = $connection->select('INSERT INTO '.self::MAP.' (old, new) SELECT v.old, v.new FROM (VALUES '.implode(', ', $rows).') AS v (old, new) '
                .'WHERE NOT EXISTS (SELECT 1 FROM '.self::KEPT.' AS k WHERE k.id = v.new) ON CONFLICT DO NOTHING RETURNING old', $bindings);
            $waiting = array_values(array_diff($waiting, array_map(static fn (object $row): string => self::text($row, 'old'), $mapped)));
        }
    }

    /**
     * Write the map wherever an old id is named: a whole value in one statement a column, an id inside a
     * longer value row by row.
     *
     * @param  ConnectionInterface  $connection  The run's connection.
     * @return array<string, int> How many rows changed, by `table.column`.
     *
     * @throws \JsonException When a value read as JSON is not JSON.
     */
    private function applyMap(ConnectionInterface $connection): array
    {
        $named = [];
        $columns = $connection->select(
            "SELECT c.table_name, c.column_name, c.data_type FROM information_schema.columns AS c JOIN information_schema.tables AS t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE' "
            ."WHERE c.table_schema = current_schema() AND c.data_type IN ('text', 'character varying', 'json', 'jsonb') ORDER BY c.table_name, c.column_name",
        );
        $lengths = array_map(static fn (object $row): string => '[A-Za-z0-9]{'.self::text($row, 'length').'}', $connection->select('SELECT DISTINCT length(old) AS length FROM '.self::MAP.' ORDER BY 1'));
        if ($lengths === []) {
            return [];
        }
        $holdsOld = '(^|[^A-Za-z0-9])('.implode('|', $lengths).')([^A-Za-z0-9]|$)';
        foreach ($columns as $column) {
            $table = self::text($column, 'table_name');
            $name = self::text($column, 'column_name');
            $type = self::text($column, 'data_type');
            if (in_array($name, self::LEFT, true) || str_starts_with($name, 'encrypted_') || $table === 'migrations') {
                continue;
            }
            $json = in_array($type, ['json', 'jsonb'], true);
            $changed = 0;
            if (! $json) {
                $changed += $connection->update("UPDATE {$table} AS t SET {$name} = m.new FROM ".self::MAP." AS m WHERE t.{$name} = m.old");
            }
            $text = $json ? "{$name}::text" : $name;
            $rows = array_values(array_map(static fn (object $row): string => self::text($row, 'place'), $connection->select("SELECT ctid::text AS place FROM {$table} WHERE {$text} ~ ?", [$holdsOld])));
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $places = '{'.implode(',', array_map(static fn (string $place): string => '"'.$place.'"', $chunk)).'}';
                $values = $connection->select("SELECT ctid::text AS place, {$text} AS value FROM {$table} WHERE ctid = ANY(?::tid[])", [$places]);
                $tokens = [];
                foreach ($values as $row) {
                    self::walk(self::text($row, 'value'), static function (string $word) use (&$tokens): string {
                        $tokens[] = $word;

                        return $word;
                    });
                }
                $map = $tokens === [] ? [] : $connection->table(self::MAP)->whereIn('old', array_values(array_unique($tokens)))->pluck('new', 'old')->all();
                if ($map === []) {
                    continue;
                }
                foreach ($values as $row) {
                    $value = self::text($row, 'value');
                    $rewritten = self::rewritten($value, $map);
                    if ($rewritten !== $value) {
                        $connection->update("UPDATE {$table} SET {$name} = ?".($json ? "::{$type}" : '').' WHERE ctid = ?::tid', [$rewritten, self::text($row, 'place')]);
                        $changed++;
                    }
                }
            }
            if ($changed > 0) {
                $named["{$table}.{$name}"] = $changed;
            }
        }

        return $named;
    }

    /**
     * A text with every old id in a map replaced by its new one, and the length of every PHP serialized string
     * that held one written again.
     *
     * @param  string  $value  The text.
     * @param  array<string, string>  $map  Old ids to new.
     */
    public static function rewritten(string $value, array $map): string
    {
        return self::walk($value, static fn (string $word): string => $map[$word] ?? $word);
    }

    /**
     * A text with every run of letters and digits that stands alone given to a function and replaced by what it
     * answers, each PHP serialized string read whole and its length written again where its text changed.
     *
     * @param  string  $value  The text.
     * @param  \Closure(string): string  $replace  Answers each run with what replaces it.
     */
    private static function walk(string $value, \Closure $replace): string
    {
        $out = '';
        $at = 0;
        while (preg_match(self::SERIALIZED, $value, $found, \PREG_OFFSET_CAPTURE, $at) === 1) {
            $start = $found[0][1];
            $open = $start + strlen($found[0][0]);
            $escape = $found[2][0];
            $string = self::serializedString($value, $open, (int) $found[1][0], $escape);
            if ($string === null) {
                $out .= self::words(substr($value, $at, $open - $at), $replace);
                $at = $open;

                continue;
            }
            [$text, $stored] = $string;
            $out .= self::words(substr($value, $at, $start - $at), $replace);
            $new = self::walk($text, $replace);
            $written = $new === $text ? null : self::escaped($new, substr($value, $open, $stored), strlen($escape));
            $out .= $written === null ? substr($value, $start, $open + $stored - $start) : 's:'.strlen($new).':'.$escape.'"'.$written;
            $at = $open + $stored;
        }

        return $out.self::words(substr($value, $at), $replace);
    }

    /**
     * A text with every run of letters and digits that stands alone replaced by what a function answers.
     *
     * @param  string  $value  The text.
     * @param  \Closure(string): string  $replace  Answers each run with what replaces it.
     */
    private static function words(string $value, \Closure $replace): string
    {
        return (string) preg_replace_callback(self::WORD, static fn (array $found): string => $replace($found[0]), $value);
    }

    /**
     * The text of a PHP serialized string that starts at a place, and how many bytes of the value it takes as
     * written there; null where no serialized string of the length the prefix gives ends with its quote.
     *
     * @param  string  $value  The whole text.
     * @param  int  $open  Where the string's text starts, after its opening quote.
     * @param  int  $length  The length the prefix gives, in bytes of the string's own text.
     * @param  string  $escape  The backslashes before the opening quote: none, or one JSON escaping for each JSON text the string sits in.
     * @return array{0: string, 1: int}|null
     */
    private static function serializedString(string $value, int $open, int $length, string $escape): ?array
    {
        $depth = self::depth(strlen($escape));
        if ($depth === null || $length > strlen($value) - $open) {
            return null;
        }
        if ($depth === 0) {
            return ($value[$open + $length] ?? '') === '"' ? [substr($value, $open, $length), $length] : null;
        }
        $close = $escape.'"';
        $from = $open;
        while (($end = strpos($value, $close, $from)) !== false) {
            $text = self::unescaped(substr($value, $open, $end - $open), $depth);
            if ($text !== null && strlen($text) >= $length) {
                return strlen($text) === $length ? [$text, $end - $open] : null;
            }
            $from = $end + 1;
        }

        return null;
    }

    /**
     * How many JSON texts a quote sits in, from the backslashes before it: none, 1, 3, 7 and so on; null for any
     * other count.
     *
     * @param  int  $backslashes  The backslashes before the quote.
     */
    private static function depth(int $backslashes): ?int
    {
        $depth = 0;
        while ($backslashes > 0) {
            if ($backslashes % 2 === 0) {
                return null;
            }
            $backslashes = intdiv($backslashes - 1, 2);
            $depth++;
        }

        return $depth;
    }

    /**
     * A text as it read before it was escaped into some JSON texts, one inside the other; null where it is not
     * such a text.
     *
     * @param  string  $written  The text as written.
     * @param  int  $depth  How many JSON texts it sits in.
     */
    private static function unescaped(string $written, int $depth): ?string
    {
        for ($level = 0; $level < $depth; $level++) {
            $read = json_decode('"'.$written.'"');
            if (! is_string($read)) {
                return null;
            }
            $written = $read;
        }

        return $written;
    }

    /**
     * A serialized string's new text escaped into its JSON texts the way its old text was, each JSON text written
     * the way it was, so nothing but the ids changes; null where the new text cannot be written as JSON.
     *
     * @param  string  $new  The new text.
     * @param  string  $written  The old text as it was written.
     * @param  int  $backslashes  The backslashes before the opening quote.
     */
    private static function escaped(string $new, string $written, int $backslashes): ?string
    {
        $levels = [$written];
        for ($level = self::depth($backslashes) ?? 0; $level > 0; $level--) {
            $levels[] = (string) json_decode('"'.end($levels).'"');
        }
        $levels = array_reverse($levels);
        for ($level = 1, $count = count($levels); $level < $count; $level++) {
            $way = \JSON_UNESCAPED_UNICODE;
            foreach (self::JSON_WAYS as $candidate) {
                if (self::escapedOnce($levels[$level - 1], $candidate) === $levels[$level]) {
                    $way = $candidate;

                    break;
                }
            }
            $new = self::escapedOnce($new, $way);
            if ($new === null) {
                return null;
            }
        }

        return $new;
    }

    /**
     * A text escaped into one JSON text written one way, without its quotes; null where it cannot be.
     *
     * @param  string  $text  The text.
     * @param  int  $way  The flags the JSON text is written with.
     */
    private static function escapedOnce(string $text, int $way): ?string
    {
        $json = json_encode($text, $way);

        return $json === false ? null : substr($json, 1, -1);
    }

    /**
     * Take every fingerprint of the trail again from the first entry that changed, each with the one before.
     *
     * @param  ConnectionInterface  $connection  The run's connection.
     * @return int How many entries were given a new fingerprint.
     *
     * @throws \JsonException When an entry's changes are not JSON.
     */
    private function rechain(ConnectionInterface $connection): int
    {
        $previous = AuditFingerprinter::GENESIS;
        $after = 0;
        $changed = 0;
        do {
            $rows = $connection->table(WriteGuard::AUDIT_ENTRIES)->where('sequence', '>', $after)->orderBy('sequence')->limit(self::CHUNK)->get();
            foreach ($rows as $row) {
                $columns = (array) $row;
                $wasPrevious = self::text($row, 'previous_fingerprint');
                $was = self::text($row, 'fingerprint');
                $columns['previous_fingerprint'] = $previous;
                $fingerprint = $this->fingerprinter->fingerprint($columns);
                if ($fingerprint !== $was || $previous !== $wasPrevious) {
                    $connection->update('UPDATE audit_entries SET previous_fingerprint = ?, fingerprint = ? WHERE id = ?', [$previous, $fingerprint, self::text($row, 'id')]);
                    $changed++;
                }
                $previous = $fingerprint;
                $after = (int) self::text($row, 'sequence');
            }
        } while ($rows->count() === self::CHUNK);

        return $changed;
    }

    /**
     * Every table that has a `public_id` column.
     *
     * @param  ConnectionInterface  $connection  The connection.
     * @return list<string>
     */
    private function tablesWithIds(ConnectionInterface $connection): array
    {
        return array_values(array_map(static fn (object $row): string => self::text($row, 'table_name'), $connection->select(
            "SELECT c.table_name FROM information_schema.columns AS c JOIN information_schema.tables AS t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE' "
            ."WHERE c.table_schema = current_schema() AND c.column_name = 'public_id' ORDER BY c.table_name",
        )));
    }

    /**
     * Every table with a trigger of this system's own, which stands down for the run.
     *
     * @param  ConnectionInterface  $connection  The connection.
     * @return list<string>
     */
    private function tablesWithTriggers(ConnectionInterface $connection): array
    {
        return array_values(array_map(static fn (object $row): string => self::text($row, 'name'), $connection->select(
            'SELECT DISTINCT c.relname AS name FROM pg_trigger AS g JOIN pg_class AS c ON c.oid = g.tgrelid JOIN pg_namespace AS n ON n.oid = c.relnamespace '
            .'WHERE NOT g.tgisinternal AND n.nspname = current_schema() ORDER BY 1',
        )));
    }

    /**
     * Every foreign key that names a `public_id` column, with its definition.
     *
     * @param  ConnectionInterface  $connection  The connection.
     * @return list<array{table: string, name: string, definition: string}>
     */
    private function foreignKeysToIds(ConnectionInterface $connection): array
    {
        return array_values(array_map(static fn (object $row): array => ['table' => self::text($row, 'table_name'), 'name' => self::text($row, 'name'), 'definition' => self::text($row, 'definition')], $connection->select(
            "SELECT c.conrelid::regclass::text AS table_name, c.conname AS name, pg_get_constraintdef(c.oid) AS definition FROM pg_constraint AS c WHERE c.contype = 'f' "
            ."AND EXISTS (SELECT 1 FROM unnest(c.confkey) AS k JOIN pg_attribute AS a ON a.attrelid = c.confrelid AND a.attnum = k WHERE a.attname = 'public_id') ORDER BY 1, 2",
        )));
    }

    /**
     * The id of every item of the job queue that is not of the length, as its payload keeps it.
     *
     * @param  ConnectionInterface  $connection  The connection.
     * @return list<string>
     */
    private function jobQueueItemIds(ConnectionInterface $connection): array
    {
        $ids = [];
        foreach (self::JOB_TABLES as $table) {
            foreach ($connection->table($table)->whereRaw('payload LIKE ?', ['%"mhJob":{"id":"%'])->orderBy('id')->lazyById(self::CHUNK) as $row) {
                if (preg_match('/"mhJob":\{"id":"([A-Za-z0-9]+)"/', self::text($row, 'payload'), $found) === 1 && strlen($found[1]) !== PublicId::LENGTH) {
                    $ids[] = $found[1];
                }
            }
        }

        return $ids;
    }

    /**
     * A column of a row the database gave, as text; empty where it holds none.
     *
     * @param  object  $row  The row.
     * @param  string  $column  The column.
     */
    private static function text(object $row, string $column): string
    {
        $value = ((array) $row)[$column] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
