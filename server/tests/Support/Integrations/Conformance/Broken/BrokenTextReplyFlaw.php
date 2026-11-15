<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

/**
 * The ways {@see BrokenTextReceiver} is broken on purpose, each a rule of the cases a text transport's
 * receiver is held to for replies that it then breaks.
 */
enum BrokenTextReplyFlaw: string
{
    /** A reply of stop is handed to the core as nothing. */
    case TellsNoStop = 'tellsNoStop';

    /** A reply of stop is handed to the core as help. */
    case StopIsHelp = 'stopIsHelp';

    /** Any reply that holds the word stop is handed to the core as a stop. */
    case ReadsAnyStop = 'readsAnyStop';

    /** What is kept of a reply is the whole reply, its words and its number. */
    case KeepsTheWords = 'keepsTheWords';

    /** A reply the core cannot take is answered as processed, so its call is lost. */
    case IgnoresTheRefusal = 'ignoresTheRefusal';

    /** A stop worked again is handed to the core in another form of its number, as another number. */
    case ChangesTheNumber = 'changesTheNumber';
}
