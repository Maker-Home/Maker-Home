<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * What a route declared a part of its record names ({@see PathCensus::PART_OF}): one of the record's own facts or
 * files, or a note or a picture added to it.
 */
enum PartType: string
{
    /** One of the record's own facts, as an area's hours. */
    case Fact = 'fact';

    /** One of the record's own files, as a signature's scan. */
    case File = 'file';

    /** A note added to the record. */
    case Note = 'note';

    /** A picture added to the record. */
    case Picture = 'picture';
}
