<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\TestCase;

/**
 * Each permission's two marks are the design's catalogue's (docs/design.md PRM-1, PRM-5, API-10): whether a
 * holder reads a person's personal data, and the types of record a holding of it may be limited to. The
 * catalogue's columns are kept beside the tests in `permissionMarks.tsv`, one row a key; the catalogue and the
 * code name the same keys.
 */
final class PermissionMarksTest extends TestCase
{
    /** The design's marks of each key: key, readsPersonalData (`yes` or blank), mayBeLimitedTo (types, space separated). */
    private const string MARKS = __DIR__.'/../../Support/Permissions/permissionMarks.tsv';

    /** The keys of the website directory, whose operations are switched off until its form is decided again (DIR-1 to DIR-5): their rows stay and are skipped. */
    private const array SWITCHED_OFF = ['members.websiteDirectory.view', 'members.websiteDirectoryListing.mine.edit', 'members.websiteDirectoryListing.mine.view'];

    public function test_the_catalogue_and_the_code_name_the_same_permissions(): void
    {
        $code = array_map(static fn (Permission $permission): string => $permission->value, Permission::cases());
        sort($code);
        $design = array_values(array_diff(array_keys(self::marks()), self::SWITCHED_OFF));
        sort($design);

        $this->assertSame([], array_values(array_diff($design, $code)), 'Keys of the catalogue the code does not have.');
        $this->assertSame([], array_values(array_diff($code, $design)), 'Keys of the code the catalogue does not have.');
    }

    public function test_each_permission_reads_personal_data_as_the_catalogue_says(): void
    {
        $differ = [];
        foreach (self::marks() as $key => [$readsPersonalData]) {
            $permission = Permission::tryFrom($key);
            if ($permission !== null && $permission->readsPersonalData() !== $readsPersonalData) {
                $differ[] = $key.': the catalogue '.($readsPersonalData ? 'yes' : 'no');
            }
        }

        $this->assertSame([], $differ);
    }

    public function test_each_permission_may_be_limited_to_the_types_the_catalogue_says(): void
    {
        $differ = [];
        foreach (self::marks() as $key => [, $limits]) {
            $permission = Permission::tryFrom($key);
            if ($permission === null) {
                continue;
            }
            $code = array_map(static fn (HoldingLimitType $type): string => $type->value, $permission->mayBeLimitedTo());
            sort($code);
            if ($code !== $limits) {
                $differ[] = $key.': the catalogue ['.implode(' ', $limits).'], the code ['.implode(' ', $code).']';
            }
        }

        $this->assertSame([], $differ);
    }

    /**
     * The catalogue's marks, by key: whether it reads personal data, and the types it may be limited to, sorted.
     *
     * @return array<string, array{0: bool, 1: list<string>}>
     */
    private static function marks(): array
    {
        $lines = file(self::MARKS, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new \RuntimeException('The catalogue\'s marks cannot be read.');
        }
        $marks = [];
        foreach (array_slice($lines, 1) as $line) {
            [$key, $reads, $limits] = array_pad(explode("\t", $line), 3, '');
            $types = $limits === '' ? [] : explode(' ', $limits);
            sort($types);
            $marks[$key] = [$reads === 'yes', $types];
        }

        return $marks;
    }
}
