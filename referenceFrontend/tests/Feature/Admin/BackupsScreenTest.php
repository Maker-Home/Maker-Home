<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminFeedback;
use App\Support\Kit\NoPermission;

/**
 * The status and backups screen (docs/design.md OPS-4, OPS-36) through the whole frontend, the API
 * answering as the contract describes readHealth and readBackupStatus.
 */
final class BackupsScreenTest extends SystemScreenTestCase
{
    public function test_the_last_good_backup_and_the_last_restore_are_shown_with_the_systems_health(): void
    {
        $this->signInHolding(PermissionKey::SystemBackupView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/health', 200, ['etag' => '"r0fb84d4a2823d5ca10b948e8e10d808d"', 'status' => 'ok']);
        $this->respond('GET', '/api/v1/backups/status', 200, [
            'etag' => '"r3b912f3eb4f23d86c9200fdb01deeb20"',
            'lastGoodBackup' => ['finishedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'sizeBytes' => 1234567, 'destination' => 'folderBackup', 'location' => 'backups/sample.dump.enc'],
            'lastRestoreTest' => ['finishedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'outcome' => 'succeeded'],
            'stale' => false,
            'lastWholeStoredFiles' => ['finishedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'sizeBytes' => 2345, 'destination' => 'folderBackup', 'location' => 'backups/sample.files.enc'],
        ]);

        $response = $this->get('/admin/backups')->assertOk();

        $response->assertSee('data-testid="fresh"', false)->assertSee('1.2 MB')->assertSee('title="1,234,567 bytes"', false)->assertSee('folderBackup')->assertSee('backups/sample.dump.enc');
        $response->assertSeeInOrder(['Stored files backup', 'Last full backup', '2.3 KB', 'backups/sample.files.enc']);
        $response->assertSee('data-testid="restoreOutcome">Passed</span>', false)->assertSee('>working</span>', false)->assertSee('The backup is up to date.');
        $this->assertMatchesRegularExpression('#<div class="mh-header__actions">\s*<a class="mh-badge-button" href="/portal/badge" aria-label="Show my membership QR code" data-testid="badgeButton">#', (string) $response->getContent(), 'The admin header holds the badge button first on the right, which only a phone shows.');
        self::assertNothingInline($response);
    }

    public function test_a_sentence_a_write_flashed_is_said_before_the_pages_head_though_the_page_draws_none_of_its_own(): void
    {
        $this->signInHolding(PermissionKey::SystemBackupView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/health', 200, ['etag' => '"r0fb84d4a2823d5ca10b948e8e10d808d"', 'status' => 'ok']);
        $this->respond('GET', '/api/v1/backups/status', 200, ['etag' => '"r6164bc6fee7436b3a78536736f766b97"', 'lastGoodBackup' => null, 'lastRestoreTest' => null, 'stale' => true, 'lastWholeStoredFiles' => null]);

        $html = (string) $this->withSession([AdminFeedback::DONE => 'The backup was started.'])->get('/admin/backups')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-mh-notice data-testid="done">The backup was started.</div>'));
        $this->assertLessThan(strpos($html, '<h1'), strpos($html, 'The backup was started.'));
    }

    public function test_no_backup_at_all_is_shown_as_stale(): void
    {
        $this->signInHolding(PermissionKey::SystemBackupView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/health', 200, ['etag' => '"r4cc6f497863aa7c6020962c20ff98ab7"', 'status' => 'failing']);
        $this->respond('GET', '/api/v1/backups/status', 200, ['etag' => '"r6164bc6fee7436b3a78536736f766b97"', 'lastGoodBackup' => null, 'lastRestoreTest' => ['finishedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'outcome' => 'failed'], 'stale' => true, 'lastWholeStoredFiles' => null]);

        $response = $this->get('/admin/backups')->assertOk();

        $response->assertSee('data-testid="stale"', false)->assertSee('The backup is out of date.')->assertSee('There has been no successful backup yet.')->assertSee('>Failed</span>', false)->assertSee('not working');
        $response->assertSee('There has been no full backup of the stored files yet.');
    }

    public function test_an_empty_history_shows_no_backup_and_no_restore_test(): void
    {
        $this->signInHolding(PermissionKey::SystemBackupView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/health', 200, ['etag' => '"r4cc6f497863aa7c6020962c20ff98ab7"', 'status' => 'failing']);
        $this->respond('GET', '/api/v1/backups/status', 200, ['etag' => '"r6164bc6fee7436b3a78536736f766b97"', 'lastGoodBackup' => null, 'lastRestoreTest' => null, 'stale' => true, 'lastWholeStoredFiles' => null]);

        $response = $this->get('/admin/backups')->assertOk();

        $response->assertSee('There has been no successful backup yet.')->assertSee('There has been no full backup of the stored files yet.')->assertSee('No restore test has been run.');
    }

    public function test_a_person_the_api_refuses_sees_its_words_beside_the_health_and_no_menu_entry(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/health', 200, ['etag' => '"r0fb84d4a2823d5ca10b948e8e10d808d"', 'status' => 'ok']);
        $this->refuse('GET', '/api/v1/backups/status', 403, 'permissionMissing', 'You may not see the backups.');

        $response = $this->get('/admin/backups')->assertForbidden();

        $response->assertSee('You may not see the backups.')->assertSee('>working</span>', false)->assertDontSee('Database backup');
        $response->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Backups</span>', false);
    }

    public function test_the_menu_offers_the_backups_to_a_person_who_may_see_them(): void
    {
        $this->signInHolding(PermissionKey::SystemBackupView);
        $this->homeWithNoTaskLists();
        $this->get('/admin')->assertOk()->assertSee('<span class="nav-link-title">Backups</span>', false);
    }
}
