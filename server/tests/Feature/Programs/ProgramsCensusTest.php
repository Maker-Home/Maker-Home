<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The programs part's records pass the audit census (AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and the database holds a
 * length and seats above nothing, and one line at most for a band of a program. A program's prices are its
 * pricing levels', which the events part keeps.
 */
final class ProgramsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['programs', 'program_age_lines', 'program_access_areas', 'program_access_tools', 'program_pictures', 'program_editable_fields'];

    public function test_no_programs_column_is_json(): void
    {
        $types = DB::table('information_schema.columns')->whereIn('table_name', self::TABLES)->where('table_schema', DB::raw('current_schema()'))->pluck('data_type')->all();

        $this->assertNotSame([], $types);
        $this->assertNotContains('json', $types);
        $this->assertNotContains('jsonb', $types);
    }

    public function test_a_length_and_seats_are_above_nothing_and_a_band_has_one_line_at_most(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK ((seats > 0))', $definition('programs_seats_above_nothing'));
        $this->assertSame('CHECK ((length_seconds > 0))', $definition('programs_length_above_nothing'));
        $this->assertSame('UNIQUE (program_id, from_age)', $definition('program_age_lines_program_id_from_age_unique'));
    }
}
