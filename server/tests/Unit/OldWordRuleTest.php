<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test's rule `oldWord` (Tests\Support\Standards\OldWordAllowlist): a line that holds an
 * old word, the one for a plugin or queue, is found wherever the framework's, the libraries' and the job
 * queue's own names do not account for it, and a planted use beside an allowed one is found as well. The
 * samples are text in strings, never files of the repository.
 */
final class OldWordRuleTest extends TestCase
{
    public function test_a_planted_use_of_the_old_word_is_found_in_code_in_a_view_and_in_a_manifest(): void
    {
        $this->assertSame(['oldWord'], $this->rules('// The provider is switched off.', 'server/app/Services/Sample.php'));
        $this->assertSame(['oldWord'], $this->rules('<h1>Installed Providers</h1>', 'referenceFrontend/resources/views/admin/sample.blade.php'));
        $this->assertSame(['oldWord'], $this->rules('  "capability": "paymentProvider",', 'server/plugins/Sample/manifest.json'));
        $this->assertSame(['oldWord'], $this->rules('    command: ["--queue=providerCalls"]', 'compose.yml'));
        $this->assertSame(['oldWord'], $this->rules('const PROVIDER_ID = 1;', 'server/app/Support/Sample.php'));
    }

    public function test_the_frameworks_and_the_libraries_own_names_are_allowed(): void
    {
        foreach ([
            'final class SampleServiceProvider extends ServiceProvider',
            '// Each part registers its listeners in its own service provider.',
            'use App\\Providers\\SampleServiceProvider;',
            "foreach (glob(app_path('Providers/*.php')) as \$serviceProvider) {",
            '// Read through the user provider at each request.',
            '#[DataProvider(\'cases\')]',
            '$this->assertInstanceOf(LockProvider::class, $locks);',
            '$this->app->make(TwoFactorAuthenticationProvider::class);',
            "\$auth->provider('signInSessions', fn (): SignInSessionProvider => \$sessions);",
            '$loaded = $this->app->getLoadedProviders();',
        ] as $line) {
            $this->assertSame([], $this->rules($line, 'server/app/Sample.php'), $line);
        }
    }

    public function test_a_use_allowed_in_one_file_is_allowed_there_alone(): void
    {
        $this->assertSame([], $this->rules("            'provider' => null,", 'server/app/Services/SignIn/ClientService.php'));
        $this->assertSame(['oldWord'], $this->rules("            'provider' => null,", 'server/app/Services/SignIn/Sample.php'));
        $this->assertSame([], $this->rules("    'providers' => [", 'server/config/auth.php'));
        $this->assertSame([], $this->rules("    'providers' => ServiceProvider::defaultProviders()->merge([", 'server/config/app.php'));
        $this->assertSame([], $this->rules('    public const string PROVIDER = \'signInSessions\';', 'server/app/Models/SignIn/SignInSession.php'));
    }

    public function test_a_bare_use_beside_an_allowed_one_is_still_found(): void
    {
        $this->assertSame(['oldWord'], $this->rules('// This service provider binds the provider registry.', 'server/app/Providers/SampleServiceProvider.php'));
    }

    public function test_a_planted_queue_is_found_in_a_controller_a_view_a_spec_and_the_contract(): void
    {
        $this->assertSame(['oldWord'], $this->rules('final readonly class ListQueueItems', 'server/app/Http/Controllers/Api/Sample/ListQueueItems.php'));
        $this->assertSame(['oldWord'], $this->rules('<h1>Needs Attention queues</h1>', 'referenceFrontend/resources/views/admin/sample.blade.php'));
        $this->assertSame(['oldWord'], $this->rules('    await expect(page).toHaveURL(/\\/admin\\/queues$/);', 'tests/e2e/admin/sample/sample.spec.js'));
        $this->assertSame(['oldWord'], $this->rules('        "operationId": "listQueues",', 'api/openapi.json'));
    }

    public function test_the_job_queues_and_the_frameworks_names_for_a_queue_are_allowed(): void
    {
        foreach ([
            'final class JobQueueItem',
            "        \$exit = \$this->runCommand('queue:work', ['--once' => true]);",
            'final class RunImport implements ShouldQueue',
            '    command: ["php", "artisan", "queue:work", "--queue=long"]',
            '        $this->bus->dispatch((new FanOutHook($id))->onQueue($this->queue->name));',
            '// The queue the hooks part pushes its jobs onto.',
        ] as $line) {
            $this->assertSame([], $this->rules($line, 'server/app/Sample.php'), $line);
        }
    }

    public function test_in_the_task_lists_own_folders_nothing_allows_queue(): void
    {
        $this->assertSame(['oldWord'], $this->rules('        private TaskLists $queue,', 'server/app/Services/Tasks/Sample.php'));
        $this->assertSame([], $this->rules('        private TaskLists $queue,', 'server/app/Services/Payments/Sample.php'));
    }

    public function test_a_bare_queue_beside_an_allowed_one_is_still_found(): void
    {
        $this->assertSame(['oldWord'], $this->rules("        return JobQueueItem::of(\$item, 'queue item');", 'server/app/Sample.php'));
    }

    public function test_migrations_lock_files_documents_and_the_sweeps_own_record_are_not_read(): void
    {
        foreach ([
            'server/database/migrations/2026_01_01_000000_create_providers_table.php',
            'server/composer.lock',
            'tests/e2e/package-lock.json',
            'server/README.md',
            'server/tests/Support/Standards/OldWordAllowlist.php',
            'server/tests/Feature/Integrations/RenameToPluginsMigrationTest.php',
        ] as $relative) {
            $this->assertSame([], $this->rules('Schema::create(\'providers\');', $relative), $relative);
        }
    }

    /**
     * The rules a line breaks, of this rule's own type and every other.
     *
     * @param  string  $line  The line.
     * @param  string  $relative  The path it is read as, from the repository's root.
     * @return list<string>
     */
    private function rules(string $line, string $relative): array
    {
        return array_map(static fn (Finding $finding): string => $finding->rule, (new StandardsChecker('/nowhere'))->checkText($line, $relative));
    }
}
