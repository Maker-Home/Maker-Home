<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Support\Api\PathRecords;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\PersonFixture;
use Tests\Feature\Documents\DocumentFilePartTest;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * A parameter that declares itself a part of the record before it narrows to that record (docs/design.md
 * SEC-10): another parent's record is answered as an id of none, so a caller who reached one parent learns
 * nothing of another's parts. Each part with a record at hand is resolved under its own parent and another; a
 * document's files are held to it beside the documents' other tests ({@see DocumentFilePartTest}).
 */
final class PathPartsNarrowTest extends IntegrationKeysTestCase
{
    public function test_a_part_of_one_person_is_none_under_another(): void
    {
        $people = $this->app->make(PersonFixture::class);
        $owner = $people->withSignIn();
        $other = $people->person();
        $card = $this->app->make(AccessCardFixture::class)->assign($owner);
        $session = $this->callers->signedIn($owner)['session'];

        foreach (['accessCardId' => $card->public_id, 'signInSessionId' => $session->public_id] as $part => $id) {
            $this->assertNotNull($this->partUnder('personId', $owner->public_id, $part, $id), $part.' under its own person.');
            $this->assertNull($this->partUnder('personId', $other->public_id, $part, $id), $part.' under another person.');
        }
    }

    /**
     * A part resolved under a parent, each as the path resolves it.
     *
     * @param  string  $parent  The parent's parameter.
     * @param  string  $parentId  The parent's id.
     * @param  string  $part  The part's parameter.
     * @param  string  $partId  The part's id.
     */
    private function partUnder(string $parent, string $parentId, string $part, string $partId): ?object
    {
        $resolvers = $this->app->make(PathRecords::class);
        $resolved = $resolvers->resolverFor($parent)->resolve($parentId, []) ?? throw new \LogicException("No record for {$parent}.");

        return $resolvers->resolverFor($part)->resolve($partId, [$parent => $resolved]);
    }
}
