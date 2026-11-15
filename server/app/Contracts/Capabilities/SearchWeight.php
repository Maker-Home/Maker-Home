<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A field the words of an ask are matched against, with its weight (docs/design.md ADM-13): a match in a
 * field of a greater weight ranks a document higher.
 */
final readonly class SearchWeight
{
    /** The greatest weight. */
    public const int MOST = 100;

    /**
     * @param  string  $field  The field, which its collection declares as searched.
     * @param  int  $weight  Its weight, from 1 to {@see MOST}.
     *
     * @throws \InvalidArgumentException When the weight is out of its range.
     */
    public function __construct(
        public string $field,
        public int $weight = 1,
    ) {
        if ($weight < 1 || $weight > self::MOST) {
            throw new \InvalidArgumentException('A weight is from 1 to '.self::MOST.'.');
        }
    }
}
