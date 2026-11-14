<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Models\People\Person;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\PrintedCodes\PrintedCodeMade;

/**
 * Printed codes for tests (docs/codingStandards.md, Tests), made through the printed codes part's service
 * as an operation makes them, never by writing rows. The caller sets who is acting.
 */
final readonly class PrintedCodeFixture
{
    /**
     * @param  PrintedCodes  $codes  Makes and revokes the codes.
     * @param  PersonFixture  $people  Makes a person to hold one.
     */
    public function __construct(
        private PrintedCodes $codes,
        private PersonFixture $people,
    ) {}

    /**
     * A working code, with its text.
     *
     * @param  ?Person  $holder  Whose it is; a new adult when null.
     * @param  string  $label  What it is called.
     */
    public function code(?Person $holder = null, string $label = 'Sample tag'): PrintedCodeMade
    {
        return $this->codes->make($holder ?? $this->people->person(), $label);
    }

    /**
     * A code made and then revoked, with its text.
     *
     * @param  ?Person  $holder  Whose it is; a new adult when null.
     */
    public function revoked(?Person $holder = null): PrintedCodeMade
    {
        $made = $this->code($holder);

        return new PrintedCodeMade($this->codes->revoke($made->code), $made->text);
    }
}
