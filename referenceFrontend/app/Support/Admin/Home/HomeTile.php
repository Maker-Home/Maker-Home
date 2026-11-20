<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

/**
 * One tile of the numbers to watch, as the admin's home draws it (docs/design.md QUE-1, REP-1, D262):
 * the metric's name, its number in words, a second line where its tile has one, the part and the whole
 * of a metric that counts a part of one, and where it leads.
 */
final readonly class HomeTile
{
    /**
     * @param  string  $key  The metric's key, for its test id.
     * @param  string  $label  The metric's name.
     * @param  string  $figure  The number, as a page writes it.
     * @param  ?string  $note  The second line; null for none.
     * @param  ?string  $href  Where it leads; null where it leads nowhere.
     * @param  ?array{0: int, 1: int}  $progress  The part and the whole, as the API gave them, for a metric of a whole above nothing; null for none.
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $figure,
        public ?string $note,
        public ?string $href,
        public ?array $progress = null,
    ) {}
}
