<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Enums\WorkingTable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The record tables some work writes: each table an insert, an update or a delete reaches while it runs,
 * but the working tables ({@see WorkingTable}). A GET writes none (RFC 9110, section 9.2.1).
 */
final class RecordWrites
{
    /** @var list<string> The tables written while listening, in the order first written. */
    private array $written = [];

    /** Whether the listener is taking the statements now. */
    private bool $listening = false;

    /** Listen to every statement from now, taking only those sent inside {@see self::of()}. */
    public function __construct()
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($this->listening) {
                $table = self::tableWritten($query->sql);
                if ($table !== null && WorkingTable::tryFrom($table) === null && ! in_array($table, $this->written, true)) {
                    $this->written[] = $table;
                }
            }
        });
    }

    /**
     * The record tables a piece of work writes.
     *
     * @param  \Closure(): mixed  $work  The work, as a call of an operation.
     * @return list<string>
     */
    public function of(\Closure $work): array
    {
        $this->written = [];
        $this->listening = true;
        try {
            $work();
        } finally {
            $this->listening = false;
        }

        return $this->written;
    }

    /**
     * The table a statement writes; null for one that writes none.
     *
     * @param  string  $sql  The statement as sent.
     */
    public static function tableWritten(string $sql): ?string
    {
        if (preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+"?([a-z_][a-z0-9_]*)"?/i', $sql, $match) !== 1) {
            return null;
        }

        return strtolower($match[1]);
    }
}
