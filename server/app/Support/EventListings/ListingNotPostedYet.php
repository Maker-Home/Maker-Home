<?php

declare(strict_types=1);

namespace App\Support\EventListings;

/**
 * A listing that could not be sent to its place now (docs/design.md EVT-13, P8): the place was unavailable,
 * its plugin faulted, a transport could not take the message, or another run held the listing. Its job
 * throws it so the job queue tries again with growing delays; the event is never held back by it.
 */
final class ListingNotPostedYet extends \RuntimeException {}
