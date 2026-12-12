<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * What the answer writer makes of a record that is not given to the caller ({@see ResponseWriter}): a
 * mark no answer's value can be, so the record is left out of its list, or its field out of the answer.
 */
enum NotGiven
{
    case Record;
}
