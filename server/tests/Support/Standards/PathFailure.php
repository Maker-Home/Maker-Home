<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Each way a path breaks the path rule ({@see PathRule}), with the words a finding says.
 */
enum PathFailure: string
{
    /** A segment that is not a word in lowerCamelCase, an id in braces or `current`. */
    case NotASegment = 'notASegment';

    /** An id or `current` that follows no word. */
    case IdFollowsNoWord = 'idFollowsNoWord';

    /** A verb that is not the last word of its path. */
    case VerbNotLast = 'verbNotLast';

    /** A verb under another method than POST. */
    case VerbNotPost = 'verbNotPost';

    /** A POST to a word that is no verb of the catalogue, at an address that is no collection. */
    case UndeclaredVerb = 'undeclaredVerb';

    /** A POST that ends on a part. */
    case PostOnPart = 'postOnPart';

    /** A POST to a word that is a collection at another address only. */
    case CollectionElsewhere = 'collectionElsewhere';

    /** A POST that ends on an id or `current`. */
    case PostOnId = 'postOnId';

    /** A PUT, a PATCH or a DELETE on a part that is no line of the census of parts. */
    case PartNotInCensus = 'partNotInCensus';

    /** A PUT or a DELETE that sets or removes a collection whole and is not named, or a PATCH of a collection. */
    case CollectionNotNamed = 'collectionNotNamed';

    /** An address that takes both a POST and a PUT. */
    case PostAndPut = 'postAndPut';

    /** A line of a census whose route is not in the set. */
    case CensusLineUnused = 'censusLineUnused';

    /**
     * What a finding says.
     */
    public function words(): string
    {
        return match ($this) {
            self::NotASegment => 'a segment is not a word in lowerCamelCase, an id in braces or current',
            self::IdFollowsNoWord => 'an id or current follows no word',
            self::VerbNotLast => 'a verb is not the last word of its path',
            self::VerbNotPost => 'a verb is under another method than POST',
            self::UndeclaredVerb => 'a POST ends on a word that is no verb of the catalogue, at an address that is no collection',
            self::PostOnPart => 'a POST ends on a part',
            self::CollectionElsewhere => 'a POST ends on a word that is a collection at another address only',
            self::PostOnId => 'a POST ends on an id or current',
            self::PartNotInCensus => 'it ends on a part that is no line of the census of parts',
            self::CollectionNotNamed => 'it sets or removes a collection whole and is not named for it',
            self::PostAndPut => 'its address takes both a POST and a PUT',
            self::CensusLineUnused => 'a line of a census names a route that is not in the set',
        };
    }
}
