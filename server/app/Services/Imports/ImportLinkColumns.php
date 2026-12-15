<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkEnd;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Which of the later columns of the import's links are there to be read, and which of the later ends a
 * link can be written with (codingStandards, Database changes: code survives a pending migration). While
 * the end of a link is not there, as when the code is in place and its migration not yet applied, every
 * link reads as live, nothing can be ended, and the operations that end or settle a link by hand are
 * refused; while the person of a membership record's link is not there, it is neither written nor read,
 * a membership's link reads as naming no person, and those operations are refused too; while a link
 * cannot end for a move to another plan, or because the source switched its record off, a run that
 * ends a membership for that reason leaves its links live; while a link cannot name a session, a run reads
 * no session; while a session's link cannot keep the digest of what the import last wrote on it, none is kept
 * and a run brings every linked session up to date; while a link cannot name a registration, a run brings no
 * registration.
 *
 * A column or an end once seen is remembered for as long as this object lives; one not seen is asked
 * about again, so a migration applied while a worker runs is followed at its next read.
 */
final class ImportLinkColumns
{
    /** The column that says when a link ended. */
    private const string ENDED_AT = 'ended_at';

    /** The column that names the person of a membership record's link. */
    private const string PERSON_REFERENCE = 'person_reference';

    /** The column that names the session of a session's link. */
    private const string EVENT_ID = 'session_id';

    /** The column that names the registration of a registration's link. */
    private const string EVENT_REGISTRATION_ID = 'registration_id';

    /** The column that keeps the digest of what the import last wrote on a session. */
    private const string WRITTEN_DIGEST = 'written_digest';

    /** The check that holds a link's end to the ends it may have. */
    private const string END_CHECK = 'import_links_end_known';

    /** @var array<string, true> The columns and ends seen, by name. */
    private array $seen = [];

    /**
     * @param  ConnectionResolverInterface  $connections  Asks the catalogue which columns are there. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether a link can end, and so whether an ended link is told from a live one.
     */
    public function ends(): bool
    {
        return $this->has(self::ENDED_AT);
    }

    /**
     * Whether a membership record's link keeps the source's id of its person.
     */
    public function keepsPerson(): bool
    {
        return $this->has(self::PERSON_REFERENCE);
    }

    /**
     * Whether a link can name a session, and so whether a run reads sessions.
     */
    public function linksSessions(): bool
    {
        return $this->has(self::EVENT_ID);
    }

    /**
     * Whether a link can name a registration, and so whether a run brings the registrations of sessions.
     */
    public function linksRegistrations(): bool
    {
        return $this->has(self::EVENT_REGISTRATION_ID);
    }

    /**
     * Whether a session's link keeps the digest of what the import last wrote on the session.
     */
    public function keepsDigest(): bool
    {
        return $this->has(self::WRITTEN_DIGEST);
    }

    /**
     * Whether a link can end because its membership was ended for a move to another plan.
     */
    public function endsForMove(): bool
    {
        return $this->endsAs(ImportLinkEnd::MovedPlan);
    }

    /**
     * Whether a link can end for a reason a later migration allowed: whether the check on a link's end
     * names it yet.
     *
     * @param  ImportLinkEnd  $why  The end.
     */
    public function endsAs(ImportLinkEnd $why): bool
    {
        $end = 'end:'.$why->value;
        if (isset($this->seen[$end])) {
            return true;
        }
        $row = $this->connections->connection()->selectOne("select exists (select 1 from pg_constraint where conrelid = 'import_links'::regclass and conname = ? and position(? in pg_get_constraintdef(oid)) > 0) as present", [self::END_CHECK, "'".$why->value."'"]);
        if ($this->ends() && is_object($row) && ($row->present ?? false) === true) {
            $this->seen[$end] = true;

            return true;
        }

        return false;
    }

    /**
     * Keep a query over the links, or over a join that holds them as `import_links`, to those that still
     * lead to their records; every link does while its end cannot be read.
     *
     * @template TQuery of Builder|EloquentBuilder<\App\Models\Imports\ImportLink>
     *
     * @param  TQuery  $query  The query.
     * @param  string  $table  The name the links have in it.
     * @return TQuery
     */
    public function live(Builder|EloquentBuilder $query, string $table = 'import_links'): Builder|EloquentBuilder
    {
        if ($this->ends()) {
            $query->whereNull($table.'.'.self::ENDED_AT);
        }

        return $query;
    }

    /**
     * Whether a column of the links is there, remembered once seen.
     *
     * @param  string  $column  The column.
     */
    private function has(string $column): bool
    {
        if (isset($this->seen[$column])) {
            return true;
        }
        $row = $this->connections->connection()->selectOne("select exists (select 1 from information_schema.columns where table_schema = current_schema() and table_name = 'import_links' and column_name = ?) as present", [$column]);
        if (is_object($row) && ($row->present ?? false) === true) {
            $this->seen[$column] = true;

            return true;
        }

        return false;
    }
}
