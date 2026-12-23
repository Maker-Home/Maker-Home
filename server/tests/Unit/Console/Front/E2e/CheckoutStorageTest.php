<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front\E2e;

use App\Console\Front\E2e\CheckoutStorage;
use App\Console\Front\E2e\StageRunFolder;
use PHPUnit\Framework\TestCase;

/**
 * The check that a browser test run wrote nothing into the checkout's two storage folders.
 */
final class CheckoutStorageTest extends TestCase
{
    private string $checkout;

    public function test_a_checkout_left_alone_has_no_changes(): void
    {
        $before = CheckoutStorage::look($this->checkout);

        $this->assertSame([], CheckoutStorage::look($this->checkout)->changesSince($before));
    }

    public function test_a_new_file_a_new_folder_a_changed_file_and_a_removed_one_are_each_named(): void
    {
        $before = CheckoutStorage::look($this->checkout);
        touch($this->checkout.'/referenceFrontend/storage/framework/sessions/aSession');
        mkdir($this->checkout.'/server/storage/framework/views/aFolder');
        file_put_contents($this->checkout.'/server/storage/framework/.gitignore', "*\n!.gitignore\nmore\n");
        unlink($this->checkout.'/referenceFrontend/storage/framework/.gitignore');

        $this->assertSame([
            'referenceFrontend/storage/framework/sessions/aSession (new)',
            'server/storage/framework/.gitignore (changed)',
            'server/storage/framework/views/aFolder (new)',
            'referenceFrontend/storage/framework/.gitignore (gone)',
        ], CheckoutStorage::look($this->checkout)->changesSince($before));
    }

    public function test_only_the_two_storage_folders_are_looked_at_but_the_test_runs_own_and_a_missing_one_holds_nothing(): void
    {
        $before = CheckoutStorage::look($this->checkout);
        touch($this->checkout.'/server/elsewhere');
        mkdir($this->checkout.'/'.CheckoutStorage::OWN_RUNS.'/runs', 0700, true);
        touch($this->checkout.'/'.CheckoutStorage::OWN_RUNS.'/runs/1.log');
        StageRunFolder::removeTree($this->checkout.'/referenceFrontend');

        $this->assertSame([
            'referenceFrontend/storage/framework (gone)',
            'referenceFrontend/storage/framework/.gitignore (gone)',
            'referenceFrontend/storage/framework/sessions (gone)',
        ], CheckoutStorage::look($this->checkout)->changesSince($before));
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/checkout'.bin2hex(random_bytes(4));
        foreach (['server/storage/framework/views', 'referenceFrontend/storage/framework/sessions'] as $folder) {
            mkdir($this->checkout.'/'.$folder, 0700, true);
            file_put_contents($this->checkout.'/'.dirname($folder).'/.gitignore', "*\n!.gitignore\n");
        }
    }
}
