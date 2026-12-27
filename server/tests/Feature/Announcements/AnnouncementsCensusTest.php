<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Enums\Catalogue\HookName;

/**
 * The announcements part's record passes the audit census, and the part is no second broadcast system and no
 * notification type (AUD-9, AUD-1, MSG-12).
 */
final class AnnouncementsCensusTest extends AnnouncementsTestCase
{
    public function test_nothing_in_the_part_sends_holds_a_recipient_or_names_a_plugin_and_no_hook_names_it(): void
    {
        $files = [];
        foreach (['app/Services/Announcements', 'app/Http/Controllers/Api/Announcements', 'app/Models/Announcements', 'app/Support/Announcements'] as $folder) {
            foreach (glob(base_path($folder).'/*.php') ?: [] as $file) {
                $files[$file] = (string) file_get_contents($file);
            }
        }
        $this->assertNotSame([], $files);
        foreach ($files as $file => $code) {
            // The pinned destinations are read and written through a transport, and nothing there sends a message.
            // A destination names its transport by id (`TransportDestination`), which sends nothing.
            $keeps = basename($file) === 'PinSync.php';
            $code = str_replace('TransportDestination', '', $code);
            foreach ([...($keeps ? [] : ['Transport', 'PluginRegistry']), 'Models\\Notifications', 'BroadcastRecipients', 'BroadcastSending', 'BroadcastHandOver', 'OutgoingMessage'] as $named) {
                $this->assertStringNotContainsString($named, $code, basename($file).' names '.$named.': the broadcasts part sends, and nothing here.');
            }
        }
        foreach (HookName::cases() as $hook) {
            $this->assertStringNotContainsStringIgnoringCase('announcement', $hook->value);
        }
    }
}
