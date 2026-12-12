<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use PHPUnit\Framework\TestCase;

/**
 * The plan a membership is on is worked out in one place (docs/design.md MEM-7, P6): the plan it was opened
 * on, read from `memberships.plan_id`, is read by `MembershipPlans` alone, which adds the changes of plan in
 * effect. Any other read of that column under the server's code would answer a membership's first plan as
 * its plan now. The memberships part's writer still writes the column when it opens a membership, and the
 * billing contract's stub, which answers only while nothing binds the contract, reads it as it was written.
 */
final class MembershipPlanReadsTest extends TestCase
{
    /** What reads the column: a membership's attribute, the column named with its table, or a query of memberships that names it. */
    private const array READS = [
        '/membership\??->plan_id\b/i',
        '/\$stored\??->plan_id\b/',
        '/memberships\.plan_id\b/',
        '/Membership::query\(\)[^;]*[\'"]plan_id[\'"]/s',
    ];

    /** The files that may read it, from the server's folder. */
    private const array ALLOWED = [
        'app/Services/Memberships/MembershipPlans.php',
        'app/Models/Memberships/Membership.php',
        'app/Services/Stubs/PlanOnRecordTermPlans.php',
    ];

    public function test_the_patterns_find_each_way_of_reading_the_column(): void
    {
        $samples = [
            '$plan = $plans[$membership->plan_id];',
            '$key = $standing->membership?->plan_id;',
            "\$inner->whereIn('memberships.plan_id', \$keys);",
            "Membership::query()->where('person_id', \$holder)->where('plan_id', \$plan->id)->get();",
        ];
        foreach ($samples as $index => $sample) {
            $this->assertNotSame([], self::readsIn($sample), "Sample {$index} is found.");
        }
        $this->assertSame([], self::readsIn("(new PlanGracePeriod(['plan_id' => \$stored->id]))->save(); \$earlier->plan_id;"), 'Another table\'s column is not this one.');
    }

    public function test_only_the_plans_of_memberships_read_the_column(): void
    {
        $server = dirname(__DIR__, 3);
        $found = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($server.'/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($server) + 1);
            if (in_array($relative, self::ALLOWED, true)) {
                continue;
            }
            foreach (self::readsIn((string) file_get_contents($file->getPathname())) as $read) {
                $found[] = "{$relative}: {$read}";
            }
        }

        $this->assertSame([], $found);
    }

    /**
     * Each read of the column a text holds.
     *
     * @param  string  $text  The text.
     * @return list<string>
     */
    private static function readsIn(string $text): array
    {
        $reads = [];
        foreach (self::READS as $pattern) {
            $matches = [];
            preg_match_all($pattern, $text, $matches);
            foreach ($matches[0] as $match) {
                $reads[] = mb_substr($match, 0, 80);
            }
        }

        return $reads;
    }
}
