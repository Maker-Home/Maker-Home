<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\TestCase;

/**
 * Every permission of the catalogue has short words of its own, written for a member
 * ({@see Permission::summary()}, docs/design.md PRM-1, PRM-3): words for each case, no two cases alike,
 * twelve words at most, no full stop at the end, and none of an admin's words: no code mark, no bracket,
 * no requirement's id, and no talk of levels, callers, relationships, scopes or what stands apart. A case
 * added without words fails by its name.
 */
final class PermissionSummaryTest extends TestCase
{
    private const int MOST_WORDS = 12;

    /** @var list<string> */
    private const array ADMIN_WORDS = ['level', 'levels', 'caller', 'relationship', 'apart', 'scope'];

    public function test_every_permission_has_short_words_of_its_own_written_for_a_member(): void
    {
        $owners = [];
        foreach (Permission::cases() as $permission) {
            if ($permission->isMine()) {
                continue;
            }
            $words = $permission->words();
            $name = $permission->name;
            $this->assertNotSame('', $words, "{$name} has no short words.");
            $this->assertArrayNotHasKey($words, $owners, "{$name} has the same words as ".($owners[$words] ?? '').'.');
            $owners[$words] = $name;
            $this->assertLessThanOrEqual(self::MOST_WORDS, count(preg_split('/\s+/', trim($words)) ?: []), "{$name}: '{$words}' is too long.");
            $this->assertStringEndsNotWith('.', $words, "{$name} ends in a full stop.");
            $this->assertDoesNotMatchRegularExpression('/[`()\[\]{}]/', $words, "{$name} holds a backtick or a bracket.");
            $this->assertDoesNotMatchRegularExpression('/\b[A-Z]+-\d+\b/', $words, "{$name} holds a requirement's id.");
            foreach (self::ADMIN_WORDS as $word) {
                $this->assertDoesNotMatchRegularExpression('/\b'.$word.'\b/i', $words, "{$name} says '{$word}'.");
            }
        }
        $this->assertCount(count(array_filter(Permission::cases(), static fn (Permission $permission): bool => ! $permission->isMine())), $owners, 'A mine key shares its twin\'s words; every other key has words of its own.');
    }
}
