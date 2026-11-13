<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * A message a transport could not take now, left waiting to be handed over again (docs/design.md
 * SLK-11, P8, NTF-6): thrown out of a send so that the job it runs in is tried again, which hands the
 * same message over under the same idempotency key, so the transport never sends it twice. It is not a
 * fault of the caller's. A job that has spent its tries leaves the message waiting, to be tried again
 * with the job.
 */
final class MessageNotYetSent extends \RuntimeException {}
