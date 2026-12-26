<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\SchemaValidator;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\DeclaresSchema;
use App\Support\Contract\LargestLimit;
use App\Support\Contract\QueryBoolean;
use App\Support\Documents\PlainDocumentText;
use App\Support\Integrations\PickSettingValue;
use App\Support\Integrations\PlainSettingValue;
use App\Support\Lists\DatePresetRule;
use App\Support\People\AnyProfileFieldValue;
use App\Support\Scheduling\JobParameterValue;
use App\Support\Settings\AnyObject;
use App\Support\Settings\AnyValue;
use App\Support\SignIn\RedirectUri;
use App\Support\WebUrl;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * A rule that writes its own schema is held to it: fed the same values, the two accept and refuse alike
 * (API-1, SEC-17).
 */
final class DeclaredRuleSchemasTest extends TestCase
{
    /**
     * The values each rule is fed, as JSON: those both accept, and those both refuse. A query's boolean
     * is held by its own test, since a query carries text and the schema says what a client writes. A largest
     * limit is held by the lists' tests: its schema says the largest, and its rule lets a larger limit through for
     * the form request to bring down (AIP-158).
     *
     * @return array<class-string<DeclaresSchema>, array{0: DeclaresSchema, 1: list<string>, 2: list<string>}>
     */
    private function samples(): array
    {
        return [
            JobParameterValue::class => [new JobParameterValue, ['"a word"', '12', '1.5', 'true', '"'.str_repeat('a', 1000).'"'], ['"'.str_repeat('a', 1001).'"', '[1]', '{"a": 1}']],
            RedirectUri::class => [new RedirectUri, ['"https://app.example.org/back"', '"https://app.example.org"', '"https://app.example.org/a@b?c=d"'],
                ['"http://app.example.org/back"', '"https://app.example.org/back#here"', '"https://someone@app.example.org/back"', '"https:///back"', '"app.example.org"', '12']],
            WebUrl::class => [new WebUrl, ['"https://quarry.example/lathe.pdf"', '"HTTP://Quarry.example"', '"https://quarry.example\\\\@other.example/"', '" https://quarry.example/"'],
                ['"javascript:alert(1)"', '"ftp://quarry.example/"', '"the lathe manual"', '"https://quarry.example/'.str_repeat('a', WebUrl::MAX).'"', '12']],
            PlainSettingValue::class => [new PlainSettingValue, ['"text"', '3', '2.5', 'false'], ['[1]', '{"a": 1}']],
            PickSettingValue::class => [new PickSettingValue, ['{"id": "1", "name": "Checking"}', '{}'], ['[1]', '"text"', '3']],
            AnyValue::class => [new AnyValue, ['"text"', '3', 'false', '[1]', '{"a": 1}'], []],
            AnyProfileFieldValue::class => [new AnyProfileFieldValue, ['"text"', '""', '12', '3.5', 'false', '["Wood shop", "CNC"]', '[]', 'null'], []],
            AnyObject::class => [new AnyObject, ['{"a": 1}', '{"a": {"b": [1]}}'], ['[1]', '"text"', '3']],
            DatePresetRule::class => [new DatePresetRule, ['"today"', '"last14Days"', '"last999Years"', '"quarterToDate"', '"lastQuarter"'], ['"last0Days"', '"last1000Days"', '"last07Days"', '"last7days"', '"thisDay"', '7']],
            PlainDocumentText::class => [PlainDocumentText::title(), ['"Workshop rules"', '"Rules \\u200f(1)\\u200e"', '""'],
                ['"Title\\n"', '"Tab\\there"', '"Pay \\u202efdp.exe"', '"Line \\u2028 split"', '"Next \\u0085 line"', '"Bell \\u0007"']],
        ];
    }

    public function test_each_rule_and_its_schema_give_the_same_verdict(): void
    {
        $validator = $this->app->make(SchemaValidator::class);
        foreach ($this->samples() as $class => [$rule, $accepted, $refused]) {
            foreach ([...array_fill_keys($accepted, true), ...array_fill_keys($refused, false)] as $json => $verdict) {
                $value = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame($verdict, Validator::make(['value' => $value], ['value' => [$rule]])->passes(), "{$class}, {$json}: the rule");
                /** @var \stdClass|array<mixed>|scalar|null $sent */
                $sent = json_decode((string) $json, false, 512, JSON_THROW_ON_ERROR);
                $problems = $validator->problems($sent, $rule->contractSchema(), ContractFrame::SCHEMAS);
                $this->assertSame($verdict, $problems === [], "{$class}, {$json}: the schema (".implode('; ', $problems).')');
            }
        }
    }

    public function test_what_no_pattern_holds_is_said_in_words(): void
    {
        $this->assertFalse(Validator::make(['value' => 'https://127.0.0.1/back'], ['value' => [new RedirectUri]])->passes());
        $this->assertStringContainsString('not a loopback IP address', (string) (new RedirectUri)->contractSchema()['description']);
        $this->assertFalse(Validator::make(['value' => 'https://someone@quarry.example/'], ['value' => [new WebUrl]])->passes());
        $this->assertStringContainsString('no user name or password', (string) (new WebUrl)->contractSchema()['description']);
    }

    public function test_every_rule_that_declares_its_schema_is_held_here(): void
    {
        $found = [];
        $root = dirname(__DIR__, 3).'/app';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($root) + 1));
            if (class_exists($class) && is_subclass_of($class, DeclaresSchema::class)) {
                $found[] = $class;
            }
        }
        sort($found);
        $held = [...array_keys($this->samples()), QueryBoolean::class, LargestLimit::class];
        sort($held);

        $this->assertSame($held, $found);
    }
}
