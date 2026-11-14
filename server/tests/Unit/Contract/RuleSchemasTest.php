<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Http\Requests\ApiRequest;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\RuleSchemas;
use App\Services\Contract\SchemaValidator;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\SchemaRegistry;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\ListSketchesRequest;
use Tests\Unit\Contract\Samples\MakeSketchRequest;
use Tests\Unit\Contract\Samples\MisdescribedRequest;
use Tests\Unit\Contract\Samples\MisnamedRequest;
use Tests\Unit\Contract\Samples\RulesHolder;
use Tests\Unit\Contract\Samples\SampleSketches;
use Tests\Unit\Contract\Samples\UnknownNamedRequest;

/**
 * The contract says what the validator checks, no less and no more (docs/design.md API-1, SEC-17): the
 * sample's rules and its contract give the same verdict on the same input, and a rule whose meaning the
 * contract cannot state stops the generator.
 */
final class RuleSchemasTest extends TestCase
{
    public function test_the_validator_and_the_contract_agree_on_every_body(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate(SampleSketches::register($this->app), SampleSketches::frame())));
        $base = '"title": "A sketch", "kind": "draft", "note": null';
        $bodies = [
            'the place left out' => ["{{$base}}", true],
            'the place with its room' => ["{{$base}, \"place\": {\"room\": \"A1\"}}", true],
            'the place without its room' => ["{{$base}, \"place\": {\"row\": 3}}", false],
            'an empty place' => ["{{$base}, \"place\": {}}", false],
            'too few fields' => ['{"title": "A sketch", "kind": "draft"}', false],
            'labels twice the same' => ["{{$base}, \"labels\": [\"a\", \"a\"]}", false],
            'labels each once' => ["{{$base}, \"labels\": [\"a\", \"b\"]}", true],
        ];

        foreach ($bodies as $case => [$json, $accepted]) {
            /** @var array<string, mixed> $body */
            $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($accepted, $this->validatorAccepts($body), "{$case}: the validator");
            /** @var \stdClass $sent */
            $sent = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $problems = $this->app->make(SchemaValidator::class)->problems(
                $sent,
                ['$ref' => '#/components/schemas/makeSketchRequest'],
                $contract['components']['schemas'],
            );
            $this->assertSame($accepted, $problems === [], "{$case}: the contract (".implode('; ', $problems).')');
        }
    }

    public function test_a_query_boolean_takes_what_a_client_built_from_the_contract_writes(): void
    {
        $rules = (new ListSketchesRequest)->rules();

        $this->assertTrue(Validator::make(['shared' => 'true'], $rules)->passes());
        $this->assertTrue(Validator::make(['shared' => 'false'], $rules)->passes());
        $this->assertFalse(Validator::make(['shared' => 'yes'], $rules)->passes());
        $this->assertFalse(Validator::make(['shared' => 'true'], ['shared' => ['boolean']])->passes(), 'Laravel\'s own rule refuses the text true.');
    }

    public function test_a_rule_whose_meaning_the_contract_cannot_state_stops_it(): void
    {
        $this->assertSame(['%s field place.room: the rule required makes place required too, which may be left out or null; give place required, or place.room required_with:place'], $this->problems([
            'place' => ['sometimes', 'array'],
            'place.room' => ['required', 'string'],
        ]));
        $this->assertSame(['%s field place: its fields that say required_with:place are not required in an empty place, which is then accepted; give place min:1'], $this->problems([
            'place' => ['sometimes', 'array'],
            'place.room' => ['required_with:place', 'string'],
        ]));
        $this->assertSame(['%s field place.room: required_with has a translation only as required_with:<its own parent>, which is required inside the parent'], $this->problems([
            'place' => ['sometimes', 'array', 'min:1'],
            'place.room' => ['required_with:title', 'string'],
        ]));
        $this->assertSame(['%s field title: distinct has a translation only on the items of a list'], $this->problems([
            'title' => ['sometimes', 'string', 'distinct'],
        ]));
        $this->assertSame(['%s field shared: the boolean rule refuses the text true and false that a query carries; a query\'s boolean is App\Support\Contract\QueryBoolean'], $this->problems([
            'shared' => ['sometimes', 'boolean'],
        ], 'GET'));
    }

    public function test_a_required_child_of_a_parent_that_is_surely_there_is_required_inside_it(): void
    {
        $input = $this->input(['place' => ['required', 'array'], 'place.room' => ['required', 'string']]);

        $this->assertSame(['place'], $input['body']['names'] ?? null);
        $this->assertSame(['room'], $input['body']['properties']['place']['required'] ?? null);
    }

    public function test_present_is_a_field_that_must_be_sent_and_may_be_empty(): void
    {
        $contracts = [
            'a text that may be empty' => [
                ['note' => ['present', 'string']],
                ['left out' => ['{}', false], 'empty' => ['{"note": ""}', true], 'written' => ['{"note": "A note"}', true], 'null' => ['{"note": null}', false]],
            ],
            'a list that may be empty' => [
                ['labels' => ['present', 'list'], 'labels.*' => ['string']],
                ['left out' => ['{}', false], 'empty' => ['{"labels": []}', true], 'written' => ['{"labels": ["a"]}', true], 'null' => ['{"labels": null}', false]],
            ],
        ];

        foreach ($contracts as $contract => [$rules, $bodies]) {
            $input = $this->input($rules);
            $this->assertSame([array_key_first($rules)], $input['body']['names'] ?? null, "{$contract}: the field is required");
            $schema = ['type' => 'object', 'properties' => $input['body']['properties'] ?? [], 'required' => $input['body']['names'] ?? []];
            foreach ($bodies as $case => [$json, $accepted]) {
                /** @var array<string, mixed> $body */
                $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame($accepted, Validator::make($body, $rules)->passes(), "{$contract}, {$case}: the validator");
                /** @var \stdClass $sent */
                $sent = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                $problems = $this->app->make(SchemaValidator::class)->problems($sent, $schema, []);
                $this->assertSame($accepted, $problems === [], "{$contract}, {$case}: the contract (".implode('; ', $problems).')');
            }
        }
    }

    public function test_rules_that_need_a_request_behind_them_stop_it_by_name(): void
    {
        $request = new class extends ApiRequest
        {
            /**
             * Rules that read the route.
             *
             * @return array<string, mixed>
             */
            #[\Override]
            public function rules(): array
            {
                $route = $this->route() ?? throw new \LogicException('There is no route.');

                return ['title' => ['string', 'max:'.$route->uri()]];
            }
        };

        try {
            $this->app->make(RuleSchemas::class)->input($request::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));
            $this->fail('The rules were read.');
        } catch (ContractError $error) {
            $this->assertCount(1, $error->problems);
            $this->assertStringStartsWith($request::class.': its rules cannot be read without a request: ', $error->problems[0]);
        }
    }

    public function test_the_least_number_of_fields_is_checked_as_the_contract_writes_it(): void
    {
        $rules = array_keys((new MakeSketchRequest)->rules());
        $least = new MinimumFields(1);

        $empty = Validator::make([], []);
        $least->check($empty, [], $rules);
        $named = Validator::make([], []);
        $least->check($named, ['note' => null], $rules);
        $unknown = Validator::make([], []);
        $least->check($unknown, ['place.room' => 'A1'], $rules);

        $this->assertSame(['*' => ['The change names no field.']], $empty->errors()->toArray());
        $this->assertSame([], $named->errors()->toArray());
        $this->assertTrue($unknown->errors()->isNotEmpty(), 'Only the body\'s own fields count.');
    }

    /**
     * Whether Laravel's validator, with the request's check of its least number of fields, accepts a body.
     *
     * @param  array<string, mixed>  $body  The body.
     */
    private function validatorAccepts(array $body): bool
    {
        $rules = (new MakeSketchRequest)->rules();
        $validator = Validator::make($body, $rules);
        $validator->after(static function (\Illuminate\Validation\Validator $validator) use ($body, $rules): void {
            (new MinimumFields(3))->check($validator, $body, array_keys($rules));
        });

        return $validator->passes();
    }

    /**
     * The input a request with these rules is written as.
     *
     * @param  array<string, mixed>  $rules  The rules.
     * @param  string  $method  The operation's method.
     * @return array<string, mixed>
     */
    private function input(array $rules, string $method = 'POST'): array
    {
        $request = $this->requestWith($rules);

        return $this->app->make(RuleSchemas::class)->input($request::class, $method, new SchemaRegistry(ContractFrame::SCHEMAS));
    }

    public function test_a_description_is_said_once_of_a_field_at_the_top_of_the_input_or_of_a_body(): void
    {
        $problems = static function (string $method): array {
            try {
                app(RuleSchemas::class)->input(MisdescribedRequest::class, $method, new SchemaRegistry(ContractFrame::SCHEMAS));
            } catch (ContractError $error) {
                return array_map(static fn (string $problem): string => str_replace(MisdescribedRequest::class, '%s', $problem), $error->problems);
            }

            return [];
        };

        $this->assertSame([
            '%s: a description names nothing, which is not a field its rules declare at the top of the input',
            '%s: a description names place.room, which is not a field its rules declare at the top of the input',
            '%s: the field title is described twice',
            '%s: a description of the body as a whole is said once, of a JSON body with fields',
            '%s: a description says nothing',
        ], $problems('POST'));
        $this->assertContains('%s: a description of the body as a whole is said once, of a JSON body with fields', $problems('GET'), 'A query is no body.');
    }

    public function test_a_named_input_is_an_object_and_one_name_is_one_object(): void
    {
        $problems = [];
        try {
            $this->app->make(RuleSchemas::class)->input(MisnamedRequest::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));
        } catch (ContractError $error) {
            $problems = $error->problems;
        }

        $this->assertSame([
            MisnamedRequest::class.' field title: NamedInput names an object of named fields, and nothing else',
            MisnamedRequest::class.' field spot: the schema sketchPlaceInput is already another object\'s',
        ], $problems);

        $this->expectException(ContractError::class);
        $this->expectExceptionMessage(UnknownNamedRequest::class.': NamedInput names nowhere, which its rules do not declare');
        $this->app->make(RuleSchemas::class)->input(UnknownNamedRequest::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));
    }

    /**
     * What stops a request with these rules, with its class written as `%s`.
     *
     * @param  array<string, mixed>  $rules  The rules.
     * @param  string  $method  The operation's method.
     * @return list<string>
     */
    private function problems(array $rules, string $method = 'POST'): array
    {
        $request = $this->requestWith($rules);
        try {
            $this->app->make(RuleSchemas::class)->input($request::class, $method, new SchemaRegistry(ContractFrame::SCHEMAS));
        } catch (ContractError $error) {
            return array_map(static fn (string $problem): string => str_replace($request::class, '%s', $problem), $error->problems);
        }
        $this->fail('The rules were written into the contract.');
    }

    /**
     * A form request with these rules, its class name the generator can read.
     *
     * @param  array<string, mixed>  $rules  The rules.
     */
    private function requestWith(array $rules): ApiRequest
    {
        RulesHolder::$rules = $rules;

        return new RulesHolder;
    }
}
