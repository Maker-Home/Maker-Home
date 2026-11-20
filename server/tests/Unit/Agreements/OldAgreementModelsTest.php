<?php

declare(strict_types=1);

namespace Tests\Unit\Agreements;

use PHPUnit\Framework\TestCase;

/**
 * The models of the agreements' old tables, `Agreement` and `AgreementVersion`, are kept only because committed
 * migrations call them (docs/design.md CNT-7, OPS-11): an agreement is a document that must be signed now, so
 * nothing outside `database/migrations` names either, and a use anywhere else fails here.
 */
final class OldAgreementModelsTest extends TestCase
{
    /** The two models, by their files under `app/Models/Agreements`. */
    private const array MODELS = ['Agreement', 'AgreementVersion'];

    public function test_nothing_but_a_committed_migration_names_the_old_agreement_models(): void
    {
        $root = dirname(__DIR__, 3);
        $uses = [];
        foreach (['app', 'database/fixtures', 'routes', 'tests', 'plugins'] as $folder) {
            if (! is_dir($root.'/'.$folder)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                $path = substr($file->getPathname(), strlen($root) + 1);
                if ($file->getExtension() !== 'php' || $path === 'tests/Unit/Agreements/OldAgreementModelsTest.php' || in_array($path, array_map(static fn (string $model): string => "app/Models/Agreements/{$model}.php", self::MODELS), true)) {
                    continue;
                }
                if (preg_match('/Models\\\\Agreements\\\\(Agreement|AgreementVersion)\b(?!Signature)/', (string) file_get_contents($file->getPathname())) === 1) {
                    $uses[] = $path;
                }
            }
        }

        $this->assertSame([], $uses, 'The old agreement models are named only by committed migrations.');
    }

    public function test_a_committed_migration_still_finds_them(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::MODELS as $model) {
            $this->assertFileExists("{$root}/app/Models/Agreements/{$model}.php");
        }
        $named = array_filter(glob($root.'/database/migrations/*.php') ?: [], static fn (string $file): bool => preg_match('/Models\\\\Agreements\\\\Agreement;/', (string) file_get_contents($file)) === 1);
        $this->assertNotSame([], $named, 'A committed migration calls the old model, so it is kept.');
    }
}
