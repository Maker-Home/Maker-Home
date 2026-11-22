<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\GravatarLookup;
use App\Support\Refusal;

/**
 * The lookup on a development site (docs/design.md MEM-13): it reaches nothing and answers that there is
 * no picture, so a development site sends no hash anywhere.
 */
final readonly class NoGravatarLookup implements GravatarLookup
{
    /**
     * No picture, asked of nobody.
     *
     * @param  string  $addressHash  The hash, which goes nowhere.
     */
    #[\Override]
    public function picture(string $addressHash): string|Refusal|null
    {
        return null;
    }
}
