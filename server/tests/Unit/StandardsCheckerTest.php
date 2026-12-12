<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;
use Tests\Support\Standards\StandardsVisitor;

/**
 * Each parse rule finds what it is for and lets the rest be. The samples are code in strings, so they are
 * never loaded.
 */
final class StandardsCheckerTest extends TestCase
{
    public function test_a_function_without_doc_comment_or_types_is_found(): void
    {
        $rules = $this->rules('server/app/Support/Sample.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Support;
            final class Sample
            {
                public $count;
                public function total($value) { return $value; }
            }
            PHP);

        $this->assertSame(['propertyType', 'phpdoc', 'paramType', 'returnType'], $rules);
    }

    public function test_a_test_method_and_a_lifecycle_method_need_no_doc_comment(): void
    {
        $this->assertSame([], $this->rules('server/tests/Unit/SampleTest.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Tests\Unit;
            final class SampleTest extends \PHPUnit\Framework\TestCase
            {
                protected function setUp(): void {}
                public function testSomethingHolds(): void {}
            }
            PHP));
    }

    public function test_a_file_without_strict_types_is_found(): void
    {
        $this->assertSame(['strictTypes'], $this->rules('server/app/Support/Sample.php', "<?php\nnamespace App\\Support;\n"));
        $this->assertSame(['strictTypes'], $this->rules('server/config/sample.php', "<?php\ndeclare(strict_types=0);\nreturn [];\n"));
    }

    public function test_a_strict_types_declaration_that_is_not_the_first_statement_is_found(): void
    {
        $this->assertSame(['strictTypes'], $this->rules('server/app/Support/Sample.php', "<?php\nnamespace App\\Support;\ndeclare(strict_types=1);\n"));
    }

    public function test_a_blade_view_needs_no_strict_types_and_keeps_the_other_rules(): void
    {
        $this->assertSame([], $this->rules('server/resources/views/signIn.blade.php', "<main>\n    <h1>{{ \$title }}</h1>\n</main>\n"));
        $this->assertSame([], $this->rules('server/resources/views/signIn.blade.php', "@php\n    \$shown = true;\n@endphp\n<p>{{ \$shown }}</p>\n"));
        $this->assertSame(['environment'], $this->rules('server/resources/views/signIn.blade.php', "<p><?php echo env('MH_NAME'); ?></p>\n"));
        $this->assertSame(['strictTypes'], $this->rules('server/resources/views/sample.php', "<p>A view that is not Blade.</p>\n"));
    }

    public function test_a_file_with_strict_types_passes_behind_a_shebang_too(): void
    {
        $this->assertSame([], $this->rules('server/config/sample.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n"));
        $this->assertSame([], $this->rules('mh', "#!/usr/bin/env php\n<?php\n\ndeclare(strict_types=1);\n\n\$front = 1;\n"));
    }

    public function test_an_untyped_class_constant_is_found(): void
    {
        $this->assertSame(['constantType', 'constantType'], $this->rules('server/app/Support/Sample.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Support;
            /** A sample. */
            final class Sample
            {
                private const LIMIT = 50, FLOOR = 1;
            }
            PHP));
    }

    public function test_an_untyped_constant_is_found_in_a_php_interface_a_trait_an_enum_and_an_anonymous_class(): void
    {
        $this->assertSame(['constantType', 'constantType', 'constantType', 'constantType'], $this->rules('server/app/Support/Sample.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Support;
            /** A sample. */
            interface SampleContract
            {
                public const LIMIT = 1;
            }
            /** A sample. */
            trait SampleTrait
            {
                public const LIMIT = 1;
            }
            /** A sample. */
            enum SampleEnum: string
            {
                public const LIMIT = 1;
            }
            $sample = new class
            {
                public const LIMIT = 1;
            };
            PHP));
    }

    public function test_a_typed_class_constant_and_an_enum_case_pass(): void
    {
        $this->assertSame([], $this->rules('server/app/Support/Sample.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Support;
            /** A sample. */
            enum Sample: string
            {
                public const string DEFAULT = 'one';
                case One = 'one';
            }
            PHP));
    }

    public function test_an_untyped_property_that_laravel_offers_an_attribute_for_is_found_and_named(): void
    {
        $findings = $this->findings('server/app/Console/Commands/SampleCommand.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Console\Commands;
            /** A sample. */
            final class SampleCommand extends \Illuminate\Console\Command
            {
                /** @var string */
                protected $signature = 'mh:sample';

                /** @var string */
                protected $description = 'A sample';
            }
            PHP);

        $this->assertSame(['propertyType', 'propertyType'], array_map(static fn (Finding $finding): string => $finding->rule, $findings));
        $this->assertStringContainsString('#[Illuminate\Console\Attributes\Signature]', $findings[0]->detail);
        $this->assertStringContainsString('#[Illuminate\Console\Attributes\Description]', $findings[1]->detail);
    }

    public function test_an_untyped_model_or_job_property_names_its_attribute(): void
    {
        $findings = $this->findings('server/app/Models/Sample.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Models;
            /** A sample. */
            final class Sample extends \Illuminate\Database\Eloquent\Model
            {
                /** @var list<string> */
                protected $guarded = [];

                /** @var string */
                protected $table = 'samples';
            }
            /** A sample. */
            final class SampleJob
            {
                /** @var int */
                public $tries = 3;
            }
            PHP);

        $this->assertSame([
            '$guarded has no type; use #[Illuminate\Database\Eloquent\Attributes\Guarded] on the class in its place',
            '$table has no type; use #[Illuminate\Database\Eloquent\Attributes\Table] on the class in its place',
            '$tries has no type; use #[Illuminate\Queue\Attributes\Tries] on the class in its place',
        ], array_map(static fn (Finding $finding): string => $finding->detail, $findings));
    }

    public function test_the_attribute_in_place_of_the_property_passes(): void
    {
        $this->assertSame([], $this->rules('server/app/Console/Commands/SampleCommand.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Console\Commands;
            use Illuminate\Console\Attributes\Description;
            use Illuminate\Console\Attributes\Signature;
            /** A sample. */
            #[Signature('mh:sample')]
            #[Description('A sample')]
            final class SampleCommand extends \Illuminate\Console\Command {}
            PHP));
    }

    public function test_an_untyped_property_laravel_declares_untyped_with_no_attribute_needs_its_type_in_the_doc_comment(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Tests;
            /** A sample. */
            abstract class SampleCase extends \Illuminate\Foundation\Testing\TestCase
            {
                DOC
                public $mockConsoleOutput = false;
            }
            PHP;

        $this->assertSame([], $this->rules('server/tests/SampleCase.php', str_replace('DOC', '/** @var bool */', $code)));
        $this->assertSame(['propertyType'], $this->rules('server/tests/SampleCase.php', str_replace('DOC', '/** Commands run for real. */', $code)));
        $this->assertSame(['propertyType'], $this->rules('server/tests/SampleCase.php', str_replace('DOC', '/** @var */', $code)));
        $this->assertSame(['propertyType'], $this->rules('server/tests/SampleCase.php', str_replace('DOC', '/** @var $mockConsoleOutput */', $code)));
    }

    public function test_an_untyped_property_the_parent_does_not_declare_is_found_even_with_its_type_in_the_doc_comment(): void
    {
        $this->assertSame(['propertyType'], $this->rules('server/app/Console/Commands/SampleCommand.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Console\Commands;
            /** A sample. */
            final class SampleCommand extends \Illuminate\Console\Command
            {
                /** @var int */
                public $extra = 1;
            }
            PHP));
    }

    public function test_a_command_that_reaches_laravels_command_through_a_parent_of_its_own_is_told_the_attribute(): void
    {
        $findings = $this->findings('server/app/Console/Commands/SampleCommand.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Console\Commands;
            /** A sample. */
            final class SampleCommand extends \App\Console\OneOffCommand
            {
                /** @var string */
                protected $signature = 'mh:oneoff:sample';
            }
            PHP);

        $this->assertSame(['propertyType'], array_map(static fn (Finding $finding): string => $finding->rule, $findings));
        $this->assertStringContainsString('#[Illuminate\Console\Attributes\Signature]', $findings[0]->detail);
    }

    public function test_every_attribute_named_in_place_of_a_property_is_laravels_and_replaces_one_it_declares(): void
    {
        foreach (StandardsVisitor::ATTRIBUTES as $base => $attributes) {
            if ($base !== '*') {
                $this->assertTrue(class_exists($base), $base);
            }
            foreach ($attributes as $property => $attribute) {
                $this->assertTrue(class_exists($attribute), $attribute);
                $this->assertNotSame([], (new \ReflectionClass($attribute))->getAttributes(\Attribute::class), $attribute.' is an attribute');
                if ($base !== '*' && (new \ReflectionClass($base))->hasProperty($property)) {
                    $this->assertFalse((new \ReflectionClass($base))->getProperty($property)->hasType(), $base.'::$'.$property.' is untyped');
                }
            }
        }
    }

    public function test_a_mixed_parameter_without_its_real_type_in_the_doc_comment_is_found(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Support;
            /** A sample. */
            final class Sample
            {
                /**
                 * Write one.
                 *
                 DOC
                 */
                public function write(mixed $value): void {}
            }
            PHP;

        $this->assertSame(['mixedType'], $this->rules('server/app/Support/Sample.php', str_replace('DOC', '@return void', $code)));
        $this->assertSame(['mixedType'], $this->rules('server/app/Support/Sample.php', str_replace('DOC', '@param  mixed  $value', $code)));
        $this->assertSame(['mixedType'], $this->rules('server/app/Support/Sample.php', str_replace('DOC', '@param  mixed  $value  The request, a Request.', $code)));
        $this->assertSame(['mixedType'], $this->rules('server/app/Support/Sample.php', str_replace('DOC', '@param  mixed|null  $value', $code)));
        $this->assertSame(['mixedType'], $this->rules('server/app/Support/Sample.php', str_replace('DOC', '@param  ?mixed  $value', $code)));
        $this->assertSame([], $this->rules('server/app/Support/Sample.php', str_replace('DOC', '@param  string|int  $value  The value.', $code)));
        $this->assertSame([], $this->rules('server/app/Support/Sample.php', str_replace('DOC', '@param  array<string, int>|string  $value  The rows, or the name of the file.', $code)));
        $this->assertSame([], $this->rules('server/app/Support/Sample.php', str_replace('DOC', "@param  array<string, mixed>|null  \$value\n                 *         The rows, on a line of their own.", $code)));
    }

    public function test_a_closure_or_an_arrow_function_without_its_types_is_found(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            $names = array_map(static fn ($scope): string => $scope->value, []);
            $count = array_filter([], static fn (int $value) => $value > 0);
            $work = function ($value) { return $value; };
            $typed = array_map(static fn (int $value): int => $value * 2, [1]);
            $done = static function (int $value): void {};
            PHP;

        $this->assertSame(['paramType', 'returnType', 'paramType', 'returnType'], $this->rules('server/tests/Unit/SampleTest.php', $code));
    }

    public function test_a_trait_method_that_replaces_a_parents_in_a_class_using_it_needs_the_override_attribute(): void
    {
        $trait = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Models\Concerns;
            use Illuminate\Database\Eloquent\Builder;
            /** A sample. */
            trait SampleWrites
            {
                /**
                 * Insert.
                 *
                 * @param  Builder<static>  $query  The query.
                 */
                ATTRIBUTE
                protected function performInsert(Builder $query): bool
                {
                    return true;
                }

                /** Its own. */
                public function sampleType(): string
                {
                    return 'sample';
                }
            }
            PHP;
        $user = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Models;
            /** A sample. */
            final class SampleModel extends \Illuminate\Database\Eloquent\Model
            {
                use Concerns\SampleWrites;
            }
            PHP;
        $checker = new StandardsChecker('/nowhere');

        $findings = $checker->checkSources(['server/app/Models/Concerns/SampleWrites.php' => str_replace('ATTRIBUTE', '', $trait), 'server/app/Models/SampleModel.php' => $user]);
        $this->assertSame(['server/app/Models/Concerns/SampleWrites.php  SampleWrites::performInsert()  override'], array_map(
            static fn (Finding $finding): string => $finding->file.'  '.$finding->function.'  '.$finding->rule,
            $findings,
        ));
        $this->assertSame([], $checker->checkSources(['server/app/Models/Concerns/SampleWrites.php' => str_replace('ATTRIBUTE', '#[\Override]', $trait), 'server/app/Models/SampleModel.php' => $user]));
        $this->assertSame([], $checker->checkSources(['server/app/Models/Concerns/SampleWrites.php' => str_replace('ATTRIBUTE', '', $trait)]));
    }

    public function test_a_trait_method_that_implements_a_php_interface_of_a_class_using_it_needs_the_override_attribute(): void
    {
        $this->assertSame(['override'], $this->rules('server/app/Support/Sample.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Support;
            /** A sample. */
            trait SampleCount
            {
                /** How many. */
                public function count(): int
                {
                    return 0;
                }
            }
            /** A sample. */
            enum SampleEnum: string implements \Countable
            {
                use SampleCount;

                case One = 'one';
            }
            PHP));
    }

    public function test_a_facade_or_a_helper_outside_wiring_is_found(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Support;
            use Illuminate\Support\Facades\Log;
            /** A sample. */
            final class Sample
            {
                /** Log. */
                public function run(): void { Log::info('x'); \DB::table('x'); $at = now(); $value = config('app.name'); }
            }
            PHP;

        $this->assertSame(['facade', 'facade', 'facade', 'helper', 'helper'], $this->rules('server/app/Support/Sample.php', $code));
        $this->assertSame([], $this->rules('server/app/Providers/SampleServiceProvider.php', $code));
    }

    public function test_the_environment_is_read_in_configuration_only(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            $one = env('MH_DB');
            $two = getenv('MH_DB');
            $three = $_SERVER['MH_DB'];
            PHP;

        $this->assertSame(['environment', 'environment', 'environment'], $this->rules('server/app/Support/Sample.php', $code));
        $this->assertSame([], $this->rules('server/config/sample.php', $code));
        $this->assertSame(['environment'], $this->rules('server/tests/Unit/Sample.php', $code));
    }

    public function test_the_encrypted_cast_and_crypt_are_found_everywhere(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            use Illuminate\Support\Facades\Crypt;
            $casts = ['secret' => 'encrypted', 'list' => 'encrypted:array'];
            $sealed = encrypt('x');
            PHP;

        $this->assertSame(['encryptedCast', 'encryptedCast', 'encryptedCast', 'encryptedCast'], $this->rules('server/database/migrations/sample.php', $code));
    }

    public function test_a_policy_class_and_a_gate_definition_are_found(): void
    {
        $this->assertSame(['policy', 'policy'], $this->rules('server/app/Providers/SampleServiceProvider.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            /** A sample. */
            final class RoomPolicy {}
            \Illuminate\Support\Facades\Gate::define('x', fn (): bool => true);
            PHP));
    }

    public function test_only_an_enum_of_the_catalogues_carries_the_mark_of_an_entry_a_path_may_name(): void
    {
        $sample = static fn (string $namespace, string $declaration): string => "<?php\ndeclare(strict_types=1);\nnamespace {$namespace};\nuse App\\Contracts\\CatalogueEntryInPath;\n/** A sample. */\n{$declaration}\n";

        $this->assertSame([], $this->rules('server/app/Enums/Catalogue/SampleGroup.php', $sample('App\\Enums\\Catalogue', "enum SampleGroup: string implements CatalogueEntryInPath\n{\n    /** One. */\n    case One = 'one';\n}")));
        $this->assertSame(['catalogueEntry'], $this->rules('server/app/Models/Sample.php', $sample('App\\Models', 'final class Sample implements CatalogueEntryInPath {}')), 'A record.');
        $this->assertSame(['catalogueEntry'], $this->rules('server/app/Enums/SampleType.php', $sample('App\\Enums', "enum SampleType: string implements CatalogueEntryInPath\n{\n    /** One. */\n    case One = 'one';\n}")), 'An enum outside the catalogues.');
        $this->assertSame(['catalogueEntry'], $this->rules('server/app/Enums/Catalogue/Deeper/SampleType.php', $sample('App\\Enums\\Catalogue\\Deeper', "enum SampleType: string implements \\App\\Contracts\\CatalogueEntryInPath\n{\n    /** One. */\n    case One = 'one';\n}")), 'An enum below the catalogues, named whole.');
        $this->assertSame(['catalogueEntry'], $this->rules('server/app/Contracts/SampleEntry.php', $sample('App\\Contracts', 'interface SampleEntry extends CatalogueEntryInPath {}')), 'An interface that passes the mark on.');
    }

    public function test_a_models_static_query_is_found_outside_the_services(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            $count = \Illuminate\Notifications\DatabaseNotification::query()->count();
            PHP;

        $this->assertSame(['modelQuery'], $this->rules('server/app/Support/Sample.php', $code));
        $this->assertSame([], $this->rules('server/app/Services/People/Sample.php', $code));
    }

    public function test_a_word_on_the_list_is_found_in_any_spelling_and_the_list_names_nothing(): void
    {
        $checker = new StandardsChecker('/nowhere');
        $word = 'probeword';
        $this->assertNotContains(hash('sha256', $word), StandardsChecker::WORD_HASHES);
        $this->assertSame(['probe', 'word', 'mh', 'test', 'unit', '204b'], StandardsChecker::words('ProbeWord mh_test unit-204b'));

        $this->assertNotSame([], StandardsChecker::WORD_HASHES);
        foreach (StandardsChecker::WORD_HASHES as $hash) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        }
        $this->assertSame([], $checker->checkText('A plain line about rooms and readers.', 'dev/README.md'));

        $listed = new StandardsChecker('/nowhere', [hash('sha256', 'probe')]);
        $this->assertSame(['organizationWord', 'organizationWord', 'organizationWord'], array_map(
            static fn (Finding $finding): string => $finding->rule,
            $listed->checkText('ProbeWord probe_word PROBE', 'dev/sample.md'),
        ));
        $this->assertSame(['organizationWord', 'organizationWord'], array_map(
            static fn (Finding $finding): string => $finding->rule,
            $listed->checkText('probes and probees', 'dev/sample.md'),
        ));
        $this->assertSame([], $listed->checkText('probing a prober', 'dev/sample.md'));
    }

    public function test_a_listed_word_is_found_however_it_is_written_and_only_when_listed(): void
    {
        $listed = new StandardsChecker('/nowhere', [hash('sha256', 'probeword')]);
        $default = new StandardsChecker('/nowhere');
        $spellings = ['probeword', 'Probeword', 'PROBEWORD', 'someProbewordList', 'probeword_list', 'ProbeWord', 'probeWord', 'probe_word', 'probeWordName', 'probewords', 'ProbeWords'];

        foreach ($spellings as $spelling) {
            $text = "A first line.\nThe {$spelling} here.";
            $this->assertSame(
                ['dev/sample.md  line 2  organizationWord'],
                array_map(static fn (Finding $finding): string => $finding->file.'  '.$finding->function.'  '.$finding->rule, $listed->checkText($text, 'dev/sample.md')),
                $spelling,
            );
            $this->assertSame([], $default->checkText($text, 'dev/sample.md'), $spelling);
        }
        $this->assertSame([], $listed->checkText('a probe or a word, a word or a probe', 'dev/sample.md'));
    }

    public function test_a_products_name_is_found_under_either_apps_app_folder_and_nowhere_else(): void
    {
        $listed = new StandardsChecker('/nowhere', [], [hash('sha256', 'probeproduct')]);
        $rules = static fn (array $findings): array => array_map(static fn (Finding $finding): string => $finding->file.'  '.$finding->function.'  '.$finding->rule, $findings);

        $this->assertSame(['server/app/Services/Sample.php  line 2  productName'], $rules($listed->checkText("<?php\n// Charged through ProbeProduct.", 'server/app/Services/Sample.php')));
        $this->assertSame(['referenceFrontend/app/Sample.php  line 1  productName'], $rules($listed->checkText('$probe_product = 1;', 'referenceFrontend/app/Sample.php')));
        $this->assertSame([], $listed->checkText('ProbeProduct', 'server/plugins/ProbeProduct/manifest.json'), 'A plugin\'s folder names its product.');
        $this->assertSame([], $listed->checkText('ProbeProduct', 'server/tests/Unit/SampleTest.php'));
        $this->assertSame([], $listed->checkText('ProbeProduct', 'dev/README.md'));
        $this->assertSame([], $listed->checkText('a probe of the product', 'server/app/Services/Sample.php'));
    }

    public function test_a_products_name_is_found_in_each_apps_routes_views_database_and_scripts_and_not_its_sandbox_settings(): void
    {
        $listed = new StandardsChecker('/nowhere', [], [hash('sha256', 'probeproduct')]);
        foreach (['server/routes/api/sample.php', 'server/resources/views/sample.blade.php', 'server/database/fixtures/SampleFixture.php', 'referenceFrontend/resources/views/checkout.blade.php', 'referenceFrontend/public/assets/checkout.js', 'referenceFrontend/routes/web/sample.php'] as $path) {
            $this->assertSame(['productName'], array_map(static fn (Finding $finding): string => $finding->rule, $listed->checkText('if (plugin === "ProbeProduct") {}', $path)), $path);
        }
        $this->assertSame([], $listed->checkText('ProbeProduct', 'server/config/sandbox.php'));
        $this->assertSame([], $listed->checkText('// A call ProbeProduct sends.', 'server/database/migrations/2000_01_01_000000_sample.php'), 'A migration that ran is never edited.');
        $this->assertSame([], $listed->checkText('ProbeProduct', 'server/plugins/ProbeProduct/Plugin.php'));
    }

    public function test_a_products_name_that_is_also_a_word_is_found_as_a_value_or_a_name_and_never_in_prose(): void
    {
        $listed = new StandardsChecker('/nowhere', [], [], [hash('sha256', 'probe')]);
        $file = static fn (string $body): string => "<?php\ndeclare(strict_types=1);\nnamespace App\\Services;\n".$body;

        $this->assertSame(['line 4'], self::productFindings($listed->checkPhp($file('function sample(string $name): bool { return $name === \'Probe\'; }'), 'server/app/Services/sample.php')));
        $this->assertSame(['line 4'], self::productFindings($listed->checkPhp($file('use App\\Probe\\Sample;'), 'server/app/Services/sample.php')));
        $this->assertSame(['line 4', 'line 4'], self::productFindings($listed->checkPhp($file('function sample(): int { $probe = 1; return $probe - 1; }'), 'server/app/Services/sample.php')));
        $this->assertSame(['line 1'], self::productFindings($listed->checkText("if (plugin === 'probe') {}", 'referenceFrontend/public/assets/checkout.js')));
        $this->assertSame([], self::productFindings($listed->checkPhp($file("// One black path on a white probe.\nfunction isProbeLike(string \$text): bool { return \$text === 'a probe shape'; }"), 'server/app/Services/sample.php')));
        $this->assertSame([], self::productFindings($listed->checkText('a white probe that frames it', 'server/app/Services/sample.php')));
        $this->assertSame([], self::productFindings($listed->checkPhp($file('function sample(): string { return \'Probe\'; }'), 'server/tests/Unit/SampleTest.php')), 'The tests name products.');
    }

    public function test_each_held_products_name_in_its_usual_spellings_is_found_under_an_app_by_the_default_checker(): void
    {
        $checker = new StandardsChecker('/nowhere');
        foreach (['AffiniPay', 'affinipay', 'PayPal', 'paypal', 'PAYPAL', 'Slack', 'slack', 'SES', 'AmazonSES', 'Wild Apricot', 'WildApricot', 'wild_apricot', 'wildApricot'] as $spelling) {
            $this->assertNotSame([], self::productFindings($checker->checkText("<?php\n// Sent through {$spelling}.", 'server/app/Services/Sample.php')), $spelling);
        }
        foreach (['Square', 'square', 'SQUARE'] as $spelling) {
            $code = "<?php\ndeclare(strict_types=1);\nnamespace App\\Services;\nfunction sample(string \$name): bool { return \$name === '{$spelling}'; }";
            $this->assertSame(['line 4'], self::productFindings($checker->checkPhp($code, 'server/app/Services/sample.php')), $spelling);
        }
    }

    /**
     * Where each finding of the rule on products' names is.
     *
     * @param  list<Finding>  $findings  The findings.
     * @return list<string>
     */
    private static function productFindings(array $findings): array
    {
        return array_values(array_map(static fn (Finding $finding): string => $finding->function, array_filter($findings, static fn (Finding $finding): bool => $finding->rule === 'productName')));
    }

    public function test_the_list_of_products_names_nothing_and_is_not_the_organizations(): void
    {
        $this->assertNotSame([], StandardsChecker::PRODUCT_HASHES);
        foreach ([...StandardsChecker::PRODUCT_HASHES, ...StandardsChecker::PRODUCT_WORD_HASHES] as $hash) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
            $this->assertNotContains($hash, StandardsChecker::WORD_HASHES);
        }
        $this->assertSame([], (new StandardsChecker('/nowhere'))->checkText('Charged through a payment plugin, told by a message transport.', 'server/app/Services/Sample.php'));
    }

    public function test_the_database_driver_is_reached_only_by_the_audit_path(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Services\People;
            use Illuminate\Database\Connection;
            final class Sample
            {
                /**
                 * Reach the database around the guard.
                 *
                 * @param  Connection  $connection  The connection.
                 */
                public function reach(Connection $connection): void
                {
                    $connection->getPdo()->exec('DELETE FROM people');
                    $connection?->getReadPdo();
                    $connection->getRawPdo();
                    $connection->setPdo(null);
                    new \PDO('pgsql:');
                    \PDO::connect('pgsql:');
                    new \Pdo\Pgsql('pgsql:');
                    pg_query('DELETE FROM people');
                }
            }
            PHP;
        $found = array_fill(0, 8, 'databaseDriver');

        $this->assertSame($found, $this->rules('server/app/Services/People/Sample.php', $code));
        $this->assertSame($found, $this->rules('server/app/Support/Sample.php', $code));
        $this->assertSame($found, $this->rules('server/plugins/Sample/Sample.php', $code));
        $this->assertSame([], $this->rules('server/app/Services/Audit/Sample.php', $code));
        $this->assertSame([], $this->rules('server/tests/Feature/Sample.php', $code));
    }

    public function test_no_server_code_branches_on_a_roster_types_key(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Services\Events;
            use App\Support\Events\RosterType;
            use App\Support\Events\RosterTypes;
            final class Sample
            {
                /**
                 * Branch on a key.
                 *
                 * @param  object  $course  The course.
                 * @param  string  $rosterType  A key.
                 * @param  object  $query  A query.
                 */
                public function branch(object $course, string $rosterType, object $query): void
                {
                    if ($course->roster_type === 'onboarding') {
                    }
                    if (RosterTypes::STANDARD != $rosterType) {
                    }
                    $words = match ($course->rosterType) {
                        default => '',
                    };
                    in_array($rosterType, ['onboarding'], true);
                    $query->where('roster_type', 'onboarding');
                    new RosterType('onboarding', 'Onboarding');
                }

                /**
                 * Read a key without branching on it.
                 *
                 * @param  RosterTypes  $types  The types.
                 * @param  ?string  $rosterType  A key.
                 */
                public function read(RosterTypes $types, ?string $rosterType): string
                {
                    return $rosterType === null ? $types->inForce(null) : $types->inForce($rosterType);
                }
            }
            PHP;
        $found = array_fill(0, 6, 'rosterTypeKey');

        $this->assertSame($found, $this->rules('server/app/Services/Events/Sample.php', $code));
        $this->assertSame($found, $this->rules('server/plugins/Sample/Sample.php', $code));
        $this->assertSame($found, $this->rules('server/database/fixtures/Samples/Sample.php', $code));
        $this->assertSame(array_fill(0, 5, 'rosterTypeKey'), $this->rules('server/app/Providers/SampleServiceProvider.php', $code), 'A service provider declares a type with its key.');
        $this->assertSame([], $this->rules('server/tests/Feature/Sample.php', $code));
    }

    public function test_no_server_code_but_the_scope_step_and_the_test_of_a_tokens_choice_asks_the_steps_own_test_of_scopes(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Services\Events;
            use App\Enums\Catalogue\TokenScope;
            use App\Http\Middleware\CheckScope;
            use App\Support\Api\Caller;
            final class Sample
            {
                /**
                 * Ask the step's own test.
                 *
                 * @param  Caller  $caller  Who is calling.
                 */
                public function inScope(Caller $caller): bool
                {
                    return CheckScope::admits($caller, [TokenScope::Everything]);
                }
            }
            PHP;

        $this->assertSame(['scopeTest'], $this->rules('server/app/Services/Events/Sample.php', $code));
        $this->assertSame(['scopeTest'], $this->rules('server/plugins/Sample/Sample.php', $code));
        $this->assertSame([], $this->rules('server/app/Support/Api/TokenChoice.php', $code));
        $this->assertSame([], $this->rules('server/app/Http/Middleware/CheckScope.php', $code));
        $this->assertSame([], $this->rules('server/tests/Feature/Sample.php', $code));
    }

    public function test_every_php_file_in_the_repository_is_parsed_the_frontend_included(): void
    {
        $root = sys_get_temp_dir().'/standardsRoot'.bin2hex(random_bytes(6));
        $bad = "<?php\nnamespace App;\nfinal class Bad\n{\n    public \$count;\n}\n";
        $files = [
            'referenceFrontend/app/Bad.php' => $bad,
            'referenceFrontend/artisan' => "#!/usr/bin/env php\n<?php\n\$count = 1;\n",
            'server/vendor/sample/Ignored.php' => $bad,
            '.hidden/Ignored.php' => $bad,
            'dev/notes.txt' => 'Not PHP.',
        ];
        try {
            foreach ($files as $relative => $contents) {
                $this->assertTrue(is_dir(dirname($root.'/'.$relative)) || mkdir(dirname($root.'/'.$relative), 0700, true));
                $this->assertNotFalse(file_put_contents($root.'/'.$relative, $contents));
            }

            $this->assertSame([
                'referenceFrontend/app/Bad.php  -  strictTypes',
                'referenceFrontend/app/Bad.php  Bad  propertyType',
                'referenceFrontend/artisan  -  strictTypes',
            ], array_map(static fn (Finding $finding): string => $finding->file.'  '.$finding->function.'  '.$finding->rule, (new StandardsChecker($root))->check()));
        } finally {
            foreach (array_keys($files) as $relative) {
                @unlink($root.'/'.$relative);
            }
            foreach (['referenceFrontend/app', 'referenceFrontend', 'server/vendor/sample', 'server/vendor', 'server', '.hidden', 'dev', ''] as $folder) {
                @rmdir($root.($folder === '' ? '' : '/'.$folder));
            }
        }
    }

    public function test_what_a_browser_run_leaves_is_never_read_and_the_specs_beside_it_are(): void
    {
        $root = sys_get_temp_dir().'/standardsRoot'.bin2hex(random_bytes(6));
        $oldWord = '// The pro'."vider is switched off.\n";
        $files = [
            'tests/e2e/admin/sample.spec.js' => $oldWord,
            'tests/e2e/report/index.html' => $oldWord,
            'tests/e2e/runs/sample/results/page.html' => $oldWord,
            'tests/e2e/serverLog' => $oldWord,
            'tests/e2e/frontendLog' => $oldWord,
        ];
        try {
            foreach ($files as $relative => $contents) {
                $this->assertTrue(is_dir(dirname($root.'/'.$relative)) || mkdir(dirname($root.'/'.$relative), 0700, true));
                $this->assertNotFalse(file_put_contents($root.'/'.$relative, $contents));
            }

            $this->assertSame(
                ['tests/e2e/admin/sample.spec.js  oldWord'],
                array_map(static fn (Finding $finding): string => $finding->file.'  '.$finding->rule, (new StandardsChecker($root))->check()),
            );
        } finally {
            foreach (array_keys($files) as $relative) {
                @unlink($root.'/'.$relative);
            }
            foreach (['tests/e2e/admin', 'tests/e2e/report', 'tests/e2e/runs/sample/results', 'tests/e2e/runs/sample', 'tests/e2e/runs', 'tests/e2e', 'tests', ''] as $folder) {
                @rmdir($root.($folder === '' ? '' : '/'.$folder));
            }
        }
    }

    public function test_the_frontend_reaching_into_the_server_is_found(): void
    {
        $checker = new StandardsChecker('/nowhere');

        $this->assertSame(['frontendReachesServer'], array_map(
            static fn (Finding $finding): string => $finding->rule,
            $checker->checkText("require __DIR__.'/../../server/vendor/autoload.php';", 'referenceFrontend/app/Sample.php'),
        ));
        $this->assertSame([], $checker->checkText("require __DIR__.'/../vendor/autoload.php';", 'referenceFrontend/app/Sample.php'));
    }

    public function test_no_class_of_the_server_keeps_a_database_connection_in_a_property(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Services\Events;
            use Illuminate\Database\Connection;
            use Illuminate\Database\ConnectionInterface;
            use Illuminate\Database\ConnectionResolverInterface;
            final class Sample
            {
                /** The connection, kept. */
                private ?Connection $kept = null;

                /**
                 * @param  ConnectionInterface  $database  The connection, kept.
                 * @param  ConnectionResolverInterface  $connections  The database, asked at each call.
                 */
                public function __construct(
                    private readonly ConnectionInterface $database,
                    private readonly ConnectionResolverInterface $connections,
                ) {}

                /**
                 * A connection given for one call, not kept.
                 *
                 * @param  ConnectionInterface  $connection  The connection.
                 */
                public function count(ConnectionInterface $connection): int
                {
                    return $connection->table('people')->count();
                }
            }
            PHP;
        $found = ['keptConnection', 'keptConnection'];

        $this->assertSame($found, $this->rules('server/app/Services/Events/Sample.php', $code));
        $this->assertSame($found, $this->rules('server/app/Http/Middleware/Sample.php', $code));
        $this->assertSame([], $this->rules('server/tests/Feature/Sample.php', $code));
        $this->assertSame([], $this->rules('server/database/fixtures/Samples/Sample.php', $code));
    }

    public function test_money_worked_outside_money_is_found_by_what_it_touches_what_it_makes_and_where_it_is(): void
    {
        $code = static fn (string $namespace, string $class, string $body): string => <<<PHP
            <?php
            declare(strict_types=1);
            namespace {$namespace};
            use App\\Support\\Memberships\\Money;
            final class {$class}
            {
                /**
                 * A sample.
                 *
                 * @param  Money  \$one  An amount.
                 * @param  Money  \$other  Another.
                 * @param  object  \$holder  What holds an amount.
                 * @param  int  \$count  A count.
                 */
                public function work(Money \$one, Money \$other, object \$holder, int \$count): mixed
                {
                    return {$body};
                }
            }
            PHP;
        $elsewhere = static fn (string $body): array => ['server/app/Services/Events/Sample.php', $code('App\\Services\\Events', 'Sample', $body)];
        $inPart = static fn (string $body): array => ['server/app/Services/Ledger/Sample.php', $code('App\\Services\\Ledger', 'Sample', $body)];
        $found = [
            'a product of an amount' => $elsewhere('$one->amount * 2'),
            'a rounding of an amount' => $elsewhere('intdiv($holder->amount, $count)'),
            'an amount made by a difference' => $elsewhere('new Money($one->amount - $other->amount, $one->currency)'),
            'an amount made by a minus sign' => $elsewhere('new Money(-$one->amount, $one->currency)'),
            'a sum beside a held amount' => $elsewhere('$holder->amount->amount + $count'),
            'a division in a money part' => $inPart('intdiv($count, 7)'),
            'a rounding in a money part' => $inPart('round($count / 3)'),
            'the frontend\'s difference of held amounts' => ['referenceFrontend/app/Support/Sample.php', $code('App\\Support', 'Sample', '$holder->amount->amount - $holder->refunded->amount')],
            'the frontend\'s amount made by a difference' => ['referenceFrontend/app/Support/Sample.php', str_replace('use App\\Support\\Memberships\\Money;', 'use App\\ApiClient\\Money;', $code('App\\Support', 'Sample', 'new Money($count - 1, \'USD\')'))],
            'an amount made outside any function' => ['server/app/Services/Events/Sample.php', str_replace('final class', "\$made = new Money(\$count - 1, 'USD');\nfinal class", $code('App\\Services\\Events', 'Sample', '$count'))],
            'an amount made in a class\'s constant' => ['server/app/Services/Events/Sample.php', str_replace("final class Sample\n{\n", "final class Sample\n{\n    private const int TWICE = Sample::ONE->amount * 2;\n", $code('App\\Services\\Events', 'Sample', '$count'))],
        ];
        foreach ($found as $case => [$relative, $sample]) {
            $this->assertContains('moneyArithmetic', $this->rules($relative, $sample), $case);
        }
        $passed = [
            'a count divided elsewhere' => $elsewhere('intdiv($count, 60)'),
            'Money\'s own operations' => $inPart('$one->plus($other)->minus($one)->negated()'),
            'a sum of integers' => $inPart('$count + $holder->total - 1'),
            'a division on the list of those not of money' => ['server/app/Support/Billing/BillingDay.php', str_replace('function work(', 'function monthsAfter(', $code('App\\Support\\Billing', 'BillingDay', 'intdiv($count, 12)'))],
            'the ground of money' => ['server/app/Support/Money/Allocation.php', $code('App\\Support\\Money', 'Allocation', 'new Money(intdiv($one->amount * $count, 7), $one->currency)')],
            'a test' => ['server/tests/Unit/SampleTest.php', $code('Tests\\Unit', 'SampleTest', '$one->amount * 2')],
        ];
        foreach ($passed as $case => [$relative, $sample]) {
            $this->assertNotContains('moneyArithmetic', $this->rules($relative, $sample), $case);
        }
        $this->assertContains('moneyArithmetic', $this->rules('server/app/Support/Billing/BillingDay.php', str_replace('function work(', 'function monthsAfter(', $code('App\\Support\\Billing', 'BillingDay', '$one->amount * 2'))), 'The list passes a division in a money part, not an amount worked.');
        $this->assertContains('moneyArithmetic', $this->rules('server/app/Support/Billing/BillingDay.php', $code('App\\Support\\Billing', 'BillingDay', 'intdiv($count, 12)')), 'The list passes the function it names alone.');
    }

    public function test_a_call_of_cursor_paginate_is_found_everywhere_but_the_two_pagers(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Services\Events;
            use Illuminate\Database\Eloquent\Builder;
            final class Sample
            {
                /**
                 * A page read and then kept in part.
                 *
                 * @param  Builder<\App\Models\Events\Event>  $query  The query.
                 */
                public function page(Builder $query): int
                {
                    return count(array_filter($query->cursorPaginate(2)->items())) + count($query?->cursorPaginate(2)->items() ?? []);
                }
            }
            PHP;

        $this->assertSame(['cursorPaginate', 'cursorPaginate'], $this->rules('server/app/Services/Events/Sample.php', $code));
        $this->assertSame(['cursorPaginate', 'cursorPaginate'], $this->rules('server/tests/Feature/Sample.php', $code));
        $this->assertSame([], $this->rules('server/app/Support/Api/CursorPager.php', $code));
        $this->assertSame([], $this->rules('server/app/Support/Api/SectionPager.php', $code));
    }

    public function test_a_cursor_built_opened_or_read_outside_the_shared_pagers_is_found(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Services\Events;
            use App\Support\Api\CursorPager;
            use Illuminate\Pagination\Cursor;
            final readonly class Sample
            {
                /**
                 * @param  CursorPager  $pager  The pager.
                 */
                public function __construct(private CursorPager $pager) {}

                /**
                 * A cursor of its own.
                 *
                 * @param  string  $sent  The cursor sent.
                 */
                public function page(string $sent): string
                {
                    return $this->pager->seal(new Cursor(['name' => $this->pager->open($sent)?->parameter('name')]));
                }
            }
            PHP;

        $this->assertSame(['cursor', 'cursor', 'cursor', 'cursor'], $this->rules('server/app/Services/Events/Sample.php', $code));
        $this->assertSame([], $this->rules('server/app/Support/Api/SamplePager.php', $code));
        $this->assertSame([], $this->rules('server/tests/Feature/Sample.php', $code));
    }

    public function test_a_list_answer_whose_two_cursors_are_not_read_from_one_page_is_found(): void
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Http\Controllers\Api\Events;
            use App\Http\Resources\Events\SampleList;
            use App\Support\Api\Page;
            final readonly class ListSamples
            {
                /**
                 * The answers.
                 *
                 * @param  Page<mixed>  $page  The page.
                 * @param  Page<mixed>  $other  Another page.
                 * @return list<SampleList>
                 */
                public function __invoke(Page $page, Page $other): array
                {
                    return [
                        new SampleList($page->items, $page->nextCursor, $page->previousCursor, null, null),
                        new SampleList($page->items, $page->nextCursor, null, null, null),
                        new SampleList($page->items, $page->nextCursor, $other->previousCursor, null, null),
                        new SampleList($page->items, null, $page->previousCursor, null, null),
                    ];
                }
            }
            PHP;

        $this->assertSame(['listCursors', 'listCursors', 'listCursors', 'listCursors'], $this->rules('server/app/Http/Controllers/Api/Events/ListSamples.php', $code));
        $this->assertSame([], $this->rules('server/app/Support/Api/SamplePager.php', $code));
        $this->assertSame([], $this->rules('server/tests/Feature/Sample.php', $code));
    }

    public function test_a_contract_method_that_begins_with_a_preposition_or_a_participle_is_found_outside_the_folders_still_to_be_renamed(): void
    {
        $sample = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Contracts\Sample;
            interface Sample
            {
                /** One. */
                public function ofEach(array $keys): array;
                /** Two. */
                public function held(): array;
                /** Three. */
                public function listGuardiansByPerson(array $people): array;
                /** Four. */
                public function isOffered(): bool;
            }
            PHP;

        $this->assertSame(['ofEach', 'held'], array_map(static fn (Finding $finding): string => $finding->function, array_values(array_filter($this->findings('server/app/Contracts/Sample/Sample.php', $sample), static fn (Finding $finding): bool => $finding->rule === 'contractMethodName'))));
        $this->assertSame([], $this->rules('server/app/Contracts/People/Sample.php', $sample), 'A folder still to be renamed is not read.');
        $this->assertSame([], $this->rules('server/app/Services/Sample.php', str_replace('interface Sample', 'interface Elsewhere', $sample)), 'Only the contracts are read.');
    }

    public function test_a_test_that_travels_back_from_a_clock_its_base_stopped_after_its_own_set_up_is_found(): void
    {
        $base = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Tests\Feature\Samples;
            /** A base whose set-up moves the clock. */
            abstract class SampleTestCase extends \Tests\TestCase
            {
                #[\Override]
                protected function setUp(): void
                {
                    SET_UP
                }
                OVERRIDE
            }
            PHP;
        $test = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Tests\Feature\Samples;
            final class SampleTest extends SampleTestCase
            {
                public function test_sample(): void
                {
                    $this->travel(5)->minutes();
                    $this->travelBack();
                }
            }
            PHP;
        $override = "/** Back to the base's moment. */\n#[\\Override]\npublic function travelBack(): \\DateTimeInterface\n{\n    return \\Carbon\\CarbonImmutable::now();\n}";
        $found = function (string $setUp, string $overrides = '') use ($base, $test): array {
            $findings = (new StandardsChecker('/nowhere'))->checkSources([
                'server/tests/Feature/Samples/SampleTestCase.php' => str_replace(['SET_UP', 'OVERRIDE'], [$setUp, $overrides], $base),
                'server/tests/Feature/Samples/SampleTest.php' => $test,
            ]);

            return array_values(array_map(static fn (Finding $finding): string => $finding->file.'  '.$finding->function, array_filter($findings, static fn (Finding $finding): bool => $finding->rule === 'stoppedClock')));
        };

        $this->assertSame(['server/tests/Feature/Samples/SampleTest.php  SampleTest'], $found('parent::setUp(); $this->freezeTime();'));
        $this->assertSame(['server/tests/Feature/Samples/SampleTest.php  SampleTest'], $found('parent::setUp(); \Carbon\Carbon::setTestNow(\Carbon\Carbon::now());'));
        $this->assertSame([], $found('$this->freezeTime(); parent::setUp();'), 'Stopped before the base\'s set-up, the moment is the one the test began at.');
        $this->assertSame([], $found('parent::setUp(); $this->travelTo(now()->subDay()); $this->travelBack();'), 'A set-up that travels back leaves the clock where the test began.');
        $this->assertSame([], $found('parent::setUp(); $this->freezeTime();', $override), 'The base returns to its own moment.');
    }

    /**
     * What a sample breaks, in the order found.
     *
     * @param  string  $relative  Where the sample pretends to be.
     * @param  string  $code  The sample.
     * @return list<Finding>
     */
    private function findings(string $relative, string $code): array
    {
        return (new StandardsChecker('/nowhere'))->checkPhp($code, $relative);
    }

    /**
     * The rules a sample breaks, in the order found.
     *
     * @param  string  $relative  Where the sample pretends to be.
     * @param  string  $code  The sample.
     * @return list<string>
     */
    private function rules(string $relative, string $code): array
    {
        return array_map(static fn (Finding $finding): string => $finding->rule, (new StandardsChecker('/nowhere'))->checkPhp($code, $relative));
    }
}
