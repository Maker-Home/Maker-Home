<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Support\Portal\PortalShell;
use PHPUnit\Framework\TestCase;

/**
 * The portal's shell: the worker's address changes when a file of the shell or the badge page changes, a file's address
 * carries its modification time, the manifest lists each icon, and a long name is shortened to its initials (POR-2).
 */
final class PortalShellTest extends TestCase
{
    public function test_the_worker_address_changes_when_a_file_of_the_shell_changes(): void
    {
        $folder = sys_get_temp_dir().'/portalShell'.bin2hex(random_bytes(4));
        $files = [PortalShell::SCRIPT, PortalShell::BADGE_SCRIPT, PortalShell::ENCODER, PortalShell::WORKER, ...array_values(PortalShell::ICONS), ...PortalShell::PAGE_ASSETS];
        foreach ([...array_map(static fn (string $file): string => 'public/'.$file, $files), ...array_map(static fn (string $view): string => 'views/'.$view, PortalShell::BADGE_VIEWS)] as $file) {
            if (! is_dir(dirname($folder.'/'.$file))) {
                mkdir(dirname($folder.'/'.$file), 0777, true);
            }
            touch($folder.'/'.$file, 1000);
        }
        $shell = new PortalShell($folder.'/public', $folder.'/views');
        $before = $shell->workerUrl('/portal/service-worker.js');

        touch($folder.'/views/features/badge/badge-notices.blade.php', 2000);
        clearstatcache();

        $this->assertSame('/portal/service-worker.js?v=1000', $before);
        $this->assertSame('/portal/service-worker.js?v=2000', $shell->workerUrl('/portal/service-worker.js'));
    }

    public function test_the_worker_address_changes_when_a_file_of_the_badge_page_changes(): void
    {
        $folder = sys_get_temp_dir().'/portalShell'.bin2hex(random_bytes(4));
        $files = [PortalShell::SCRIPT, PortalShell::BADGE_SCRIPT, PortalShell::ENCODER, PortalShell::WORKER, ...array_values(PortalShell::ICONS), ...PortalShell::PAGE_ASSETS];
        foreach ([...array_map(static fn (string $file): string => 'public/'.$file, $files), ...array_map(static fn (string $view): string => 'views/'.$view, PortalShell::BADGE_VIEWS)] as $file) {
            if (! is_dir(dirname($folder.'/'.$file))) {
                mkdir(dirname($folder.'/'.$file), 0777, true);
            }
            touch($folder.'/'.$file, 1000);
        }
        $shell = new PortalShell($folder.'/public', $folder.'/views');

        touch($folder.'/public/'.PortalShell::BADGE_SCRIPT, 3000);
        clearstatcache();
        $afterTheScript = $shell->version();
        touch($folder.'/views/portal/badge/show.blade.php', 4000);
        clearstatcache();

        $this->assertSame('3000', $afterTheScript);
        $this->assertSame('4000', $shell->version());
    }

    public function test_a_files_address_carries_its_modification_time(): void
    {
        $folder = sys_get_temp_dir().'/portalShell'.bin2hex(random_bytes(4));
        mkdir($folder.'/public/assets/portal', 0777, true);
        touch($folder.'/public/'.PortalShell::SCRIPT, 1234);

        $this->assertSame('/'.PortalShell::SCRIPT.'?v=1234', (new PortalShell($folder.'/public', $folder.'/views'))->urlOf(PortalShell::SCRIPT));
    }

    public function test_the_manifest_lists_each_icon_with_its_size_and_type(): void
    {
        $folder = sys_get_temp_dir().'/portalShell'.bin2hex(random_bytes(4));
        mkdir($folder.'/public/assets/portal', 0777, true);
        foreach (PortalShell::ICONS as $icon) {
            touch($folder.'/public/'.$icon, 99);
        }

        $icons = (new PortalShell($folder.'/public', $folder.'/views'))->manifestIcons();

        $this->assertSame(['192x192', '512x512', 'any'], array_column($icons, 'sizes'));
        $this->assertSame(['image/png', 'image/png', 'image/svg+xml'], array_column($icons, 'type'));
        $this->assertSame('/assets/portal/icon-192.png?v=99', $icons[0]['src']);
    }

    public function test_a_name_of_twelve_characters_or_fewer_is_its_own_short_name(): void
    {
        $this->assertSame('Sample Space', PortalShell::shortName('Sample Space'));
        $this->assertSame('Ünïcode Shop', PortalShell::shortName('Ünïcode Shop'), 'Twelve characters, counted as characters and not bytes.');
    }

    public function test_a_longer_name_is_shortened_to_the_first_letter_of_each_word_in_upper_case(): void
    {
        $this->assertSame('SSS', PortalShell::shortName('Sample  Space s'), 'Thirteen characters; words split on spaces, however many.');
        $this->assertSame('SOOM', PortalShell::shortName('Sample organization of Makers'));
    }
}
