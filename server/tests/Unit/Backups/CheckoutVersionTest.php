<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Support\Backups\CheckoutVersion;
use PHPUnit\Framework\TestCase;

/**
 * The version of the code a server runs (docs/design.md OPS-3, OPS-35): the commit its checkout is on,
 * read from the checkout's git files with no git to run: a detached head, a branch's own ref, a branch
 * among the packed refs, and a linked work tree's refs in the repository that holds them; anything else
 * is not known.
 */
final class CheckoutVersionTest extends TestCase
{
    public function test_the_commit_is_read_from_a_detached_head_a_branch_and_the_packed_refs(): void
    {
        $detached = bin2hex(random_bytes(20));
        $branch = bin2hex(random_bytes(20));
        $packed = bin2hex(random_bytes(20));

        $this->assertSame($detached, (new CheckoutVersion($this->checkout(['HEAD' => $detached."\n"])))->commit());
        $this->assertSame($branch, (new CheckoutVersion($this->checkout(['HEAD' => "ref: refs/heads/main\n", 'refs/heads/main' => $branch."\n"])))->commit());
        $this->assertSame($packed, (new CheckoutVersion($this->checkout(['HEAD' => "ref: refs/heads/main\n", 'packed-refs' => "# pack-refs with: peeled fully-peeled sorted\n".bin2hex(random_bytes(20))." refs/heads/other\n{$packed} refs/heads/main\n"])))->commit());
    }

    public function test_a_linked_work_tree_is_followed_to_the_refs_of_its_repository(): void
    {
        $commit = bin2hex(random_bytes(20));
        $repository = $this->checkout(['refs/heads/feature' => $commit."\n"]);
        $tree = sys_get_temp_dir().'/workTree-'.bin2hex(random_bytes(6));
        mkdir($tree.'/gitdir', 0o700, true);
        file_put_contents($tree.'/gitdir/HEAD', "ref: refs/heads/feature\n");
        file_put_contents($tree.'/gitdir/commondir', $repository.'/.git'."\n");
        file_put_contents($tree.'/.git', "gitdir: gitdir\n");

        $this->assertSame($commit, (new CheckoutVersion($tree))->commit());
    }

    public function test_a_checkout_it_cannot_read_has_no_version(): void
    {
        $this->assertNull((new CheckoutVersion(sys_get_temp_dir().'/noCheckout-'.bin2hex(random_bytes(6))))->commit());
        $this->assertNull((new CheckoutVersion($this->checkout(['HEAD' => "ref: refs/heads/gone\n"])))->commit());
        $this->assertNull((new CheckoutVersion($this->checkout(['HEAD' => "ref: refs/heads/../../outside\n"])))->commit());
        $this->assertNull((new CheckoutVersion($this->checkout(['HEAD' => "not a commit\n"])))->commit());
    }

    /**
     * A checkout of its own in the run's temporary folder, with some files in its `.git`.
     *
     * @param  array<string, string>  $files  Each file's text, by its path under `.git`.
     */
    private function checkout(array $files): string
    {
        $root = sys_get_temp_dir().'/checkout-'.bin2hex(random_bytes(6));
        foreach ($files as $path => $text) {
            $full = $root.'/.git/'.$path;
            if (! is_dir(dirname($full))) {
                mkdir(dirname($full), 0o700, true);
            }
            file_put_contents($full, $text);
        }
        if (! is_dir($root.'/.git')) {
            mkdir($root.'/.git', 0o700, true);
        }

        return $root;
    }
}
