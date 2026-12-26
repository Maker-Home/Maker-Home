<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Support\Contract\Example;
use App\Support\Sessions\RosterType as DeclaredRosterType;

/**
 * A roster type, as the API gives it (EVT-1): which page a session's instructors use for its
 * people, which a program chooses. A frontend matches its key to a screen, and offers its name.
 */
#[Example(['key' => 'standard', 'name' => 'Standard roster'])]
final readonly class RosterType
{
    /**
     * @param  string  $key  The key a program stores, 1 to 64 letters and digits.
     * @param  string  $name  What a person reads, as "Standard roster".
     */
    public function __construct(
        public string $key,
        public string $name,
    ) {}

    /**
     * The answer for one declared type.
     *
     * @param  DeclaredRosterType  $type  The type.
     */
    public static function of(DeclaredRosterType $type): self
    {
        return new self($type->key, $type->name);
    }
}
