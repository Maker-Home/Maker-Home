<?php

declare(strict_types=1);

namespace Tests\Support\Search\Broken;

/**
 * The ways {@see BrokenSearchEngine} is broken on purpose, each a rule of the search engine's
 * conformance suite that it then breaks.
 */
enum BrokenSearchFlaw: string
{
    /** Every fit makes the collection again, empty, though it held its fields already. */
    case RefitsAlways = 'refitsAlways';

    /** A fit to changed fields keeps the collection as it was first fitted. */
    case KeepsOldFields = 'keepsOldFields';

    /** A document written again under an id it holds keeps the first. */
    case KeepsTheFirstWrite = 'keepsTheFirstWrite';

    /** A document not of its fields' types is dropped and not named. */
    case NamesNoRefusal = 'namesNoRefusal';

    /** Removing an id it does not hold is refused as not found. */
    case RefusesRemovingUnknown = 'refusesRemovingUnknown';

    /** A collection's count keeps the documents removed from it. */
    case CountsRemoved = 'countsRemoved';

    /** The last document of a collection is never listed. */
    case ListsAllButTheLast = 'listsAllButTheLast';

    /** Words that hold a mark of a filter are read as part of the conditions, and loosen them. */
    case WordsLoosenConditions = 'wordsLoosenConditions';

    /** A condition above is read as at least. */
    case AboveIsAtLeast = 'aboveIsAtLeast';

    /** An ask is answered from every collection held. */
    case AnswersEveryCollection = 'answersEveryCollection';

    /** One ask that fails fails every ask. */
    case OneFailureFailsAll = 'oneFailureFailsAll';

    /** Words that are all exclusions are answered with every document held. */
    case ExclusionsFindEverything = 'exclusionsFindEverything';

    /** A text condition that holds a backslash drops the conditions after it. */
    case BackslashLoosens = 'backslashLoosens';

    /** Whether there are more is always no. */
    case NeverMore = 'neverMore';
}
