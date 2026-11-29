<?php

declare(strict_types=1);

namespace Tests\Unit\Lists;

use App\Http\Resources\Lists\ListNeighbor;
use App\Services\People\ProfileFieldPathResolver;
use App\Support\RecordKey;
use PHPUnit\Framework\TestCase;

/**
 * A neighbor named by its key takes a key's shape and nothing else (docs/design.md ADM-1): a key is its id, and
 * a public id, a name or a path refuses to stand as one.
 */
final class ListNeighborTest extends TestCase
{
    public function test_a_key_is_the_neighbors_id_and_anything_else_is_refused(): void
    {
        $neighbor = new ListNeighbor(RecordKey::of('tShirtSize', ProfileFieldPathResolver::KEY_PATTERN), 'T-shirt size');
        $this->assertSame(['tShirtSize', 'T-shirt size'], [$neighbor->id, $neighbor->name]);

        foreach (['Kq7mZx2NvR9tLb4WpY8sHd', 'T-shirt size', 'a/b', "skills\n", ''] as $notAKey) {
            try {
                RecordKey::of($notAKey, ProfileFieldPathResolver::KEY_PATTERN);
                $this->fail("{$notAKey} was taken as a key.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
