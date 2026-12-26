<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Contracts\SettingsReader;
use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\AssignMembershipRequest;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\RuleSchemas;
use App\Services\Contract\SchemaValidator;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\SchemaRegistry;
use App\Support\PublicId;
use App\Support\System\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tests\Support\StaticSettings;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\CheckedAfterRequest;
use Tests\Unit\Contract\Samples\HalfCheckedAfterRequest;
use Tests\Unit\Contract\Samples\ListSketchesRequest;
use Tests\Unit\Contract\Samples\LooseFieldsRequest;
use Tests\Unit\Contract\Samples\MakeSketchRequest;
use Tests\Unit\Contract\Samples\MisdescribedRequest;
use Tests\Unit\Contract\Samples\MisnamedRequest;
use Tests\Unit\Contract\Samples\OwnValidatorRequest;
use Tests\Unit\Contract\Samples\RulesHolder;
use Tests\Unit\Contract\Samples\SampleSketches;
use Tests\Unit\Contract\Samples\UncheckedAfterRequest;
use Tests\Unit\Contract\Samples\UnkeyedAfterRequest;
use Tests\Unit\Contract\Samples\UnknownNamedRequest;

/**
 * The contract says what the validator checks, no less and no more (API-1, SEC-17).
 */
final class RuleSchemasTest extends TestCase
{
    public function test_the_validator_and_the_contract_agree_on_every_body(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate(SampleSketches::register($this->app), SampleSketches::frame(), everyWebhook: false)));
        $base = '"title": "A sketch", "type": "draft", "note": null';
        $bodies = [
            'the place left out' => ["{{$base}}", true],
            'the place with its room' => ["{{$base}, \"place\": {\"room\": \"A1\"}}", true],
            'the place without its room' => ["{{$base}, \"place\": {\"row\": 3}}", false],
            'an empty place' => ["{{$base}, \"place\": {}}", false],
            'too few fields' => ['{"title": "A sketch", "type": "draft"}', false],
            'labels twice the same' => ["{{$base}, \"labels\": [\"a\", \"a\"]}", false],
            'labels each once' => ["{{$base}, \"labels\": [\"a\", \"b\"]}", true],
            'a blank note' => ['{"title": "A sketch", "type": "draft", "note": "", "shared": true}', false],
            'a blank room' => ["{{$base}, \"place\": {\"room\": \"\"}}", false],
            'a field it does not declare' => ["{{$base}, \"colour\": \"red\"}", false],
        ];

        foreach ($bodies as $case => [$json, $accepted]) {
            $this->assertSame($accepted, $this->formRequestAccepts(MakeSketchRequest::class, $json), "{$case}: the form request");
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

    public function test_a_list_of_allowed_values_that_leaves_one_with_no_meaning_stops_it_and_a_narrowed_enum_says_each(): void
    {
        $this->assertSame(['%s field shade: its words give no meaning for light, dark; name each value in backquotes, or take an enum rule'], $this->problems([
            'shade' => ['sometimes', 'string', 'in:light,dark'],
        ]));
        $this->assertSame(['%s field shades.*: its words give no meaning for light, dark; name each value in backquotes, or take an enum rule'], $this->problems([
            'shades' => ['sometimes', 'list'],
            'shades.*' => ['string', 'in:light,dark'],
        ]));

        RulesHolder::$rules = ['way' => ['sometimes', Rule::enum(AuthenticationWay::class)->only([AuthenticationWay::Password, AuthenticationWay::RecoveryCode])]];
        $input = $this->app->make(RuleSchemas::class)->input(RulesHolder::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));

        $this->assertSame("- `password`: The person's password.\n- `recoveryCode`: One of the person's recovery codes, each spent by its first use.", $input['body']['properties']['way']['description'] ?? null, 'An enum narrowed to some of its values says what each kept one means.');
    }

    public function test_sometimes_beside_required_and_a_moment_in_some_of_its_formats_stop_it(): void
    {
        $this->assertSame(['%s field title: says both sometimes and required, so whether it may be left out is not declared'], $this->problems([
            'title' => ['sometimes', 'required', 'string'],
        ]));
        $this->assertSame(['%s field at: a date_format is a day (Y-m-d) or a moment in every one of the formats Y-m-d\\TH:i:sP,Y-m-d\\TH:i:sp,Y-m-d\\TH:i:s.vP,Y-m-d\\TH:i:s.vp,Y-m-d\\TH:i:s.uP,Y-m-d\\TH:i:s.up, which the contract writes as date-time'], $this->problems([
            'at' => ['sometimes', 'string', 'date_format:Y-m-d\\TH:i:sP'],
        ]));
        $every = 'Y-m-d\\TH:i:s.up,Y-m-d\\TH:i:sP,Y-m-d\\TH:i:sp,Y-m-d\\TH:i:s.vP,Y-m-d\\TH:i:s.vp,Y-m-d\\TH:i:s.uP';
        $this->assertSame('date-time', $this->input(['at' => ['sometimes', 'string', 'date_format:'.$every]])['body']['properties']['at']['format'] ?? null, 'In any order.');
    }

    public function test_a_check_beyond_the_rules_is_said_of_the_field_it_can_fail_or_stops_it(): void
    {
        try {
            $this->app->make(RuleSchemas::class)->input(UncheckedAfterRequest::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));
            $this->fail('A check beyond the rules was left unsaid.');
        } catch (ContractError $error) {
            $this->assertSame([UncheckedAfterRequest::class.': its after() checks dueOn beyond its rules, and no Describes says of that field, with checkedBeyondRules, what it checks'], $error->problems);
        }
        $input = $this->app->make(RuleSchemas::class)->input(CheckedAfterRequest::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));

        $this->assertSame('When the sketch is due: a day after it was started.', $input['body']['properties']['dueOn']['description'] ?? null);
        $today = now()->format('Y-m-d');
        $yesterday = now()->subDay()->format('Y-m-d');
        $this->assertFalse($this->formRequestAccepts(CheckedAfterRequest::class, "{\"startedOn\": \"{$today}\", \"dueOn\": \"{$yesterday}\"}"), 'The form request runs the check the words say.');
        $this->assertTrue($this->formRequestAccepts(CheckedAfterRequest::class, "{\"startedOn\": \"{$yesterday}\", \"dueOn\": \"{$today}\"}"));
    }

    public function test_a_request_that_makes_its_own_validation_stops_it_and_none_can_take_an_undeclared_field(): void
    {
        try {
            $this->app->make(RuleSchemas::class)->input(OwnValidatorRequest::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));
            $this->fail('A validation made in place of the rules was written into the contract.');
        } catch (ContractError $error) {
            $this->assertSame([OwnValidatorRequest::class.': its validator() makes the validation in place of its rules, which the contract is written from'], $error->problems);
        }

        $this->assertFalse($this->formRequestAccepts(LooseFieldsRequest::class, '{"title": "A title", "extra": "taken?"}'), 'An undeclared field is refused whatever the request says.');
        $this->assertTrue($this->formRequestAccepts(LooseFieldsRequest::class, '{"title": "A title"}'));
        foreach (['prepareForValidation', 'validationData', 'validationRules', 'getValidatorInstance', 'validateResolved', 'shouldFailOnUnknownFields', 'withValidator', 'passedValidation', 'authorize'] as $hook) {
            $this->assertTrue((new \ReflectionMethod(ApiRequest::class, $hook))->isFinal(), $hook);
        }
    }

    public function test_every_field_a_check_beyond_the_rules_can_fail_is_said_or_it_stops(): void
    {
        foreach ([
            HalfCheckedAfterRequest::class => HalfCheckedAfterRequest::class.': its after() checks title beyond its rules, and no Describes says of that field, with checkedBeyondRules, what it checks',
            UnkeyedAfterRequest::class => UnkeyedAfterRequest::class.': its after() returns a check that is not keyed by the field it can fail',
        ] as $request => $problem) {
            try {
                $this->app->make(RuleSchemas::class)->input($request, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));
                $this->fail("{$request} was written.");
            } catch (ContractError $error) {
                $this->assertSame([$problem], $error->problems);
            }
        }
        $this->assertTrue((new \ReflectionMethod(ApiRequest::class, 'withValidator'))->isFinal(), 'No request checks its input in another hook.');
        $this->assertTrue((new \ReflectionMethod(ApiRequest::class, 'passedValidation'))->isFinal());
    }

    public function test_an_assigned_membership_that_ends_before_today_is_refused_by_its_form_request_and_the_contract_says_so(): void
    {
        $this->swap(SettingsReader::class, new StaticSettings([SystemSettings::ORGANIZATION_TIME_ZONE => 'America/New_York']));
        $input = $this->app->make(RuleSchemas::class)->input(AssignMembershipRequest::class, 'POST', new SchemaRegistry(ContractFrame::SCHEMAS));
        $sent = static fn (string $endsOn): string => (string) json_encode(['personId' => str_repeat('a', PublicId::LENGTH), 'planId' => str_repeat('b', PublicId::LENGTH), 'withoutCharge' => true, 'reason' => 'Given.', 'endsOn' => $endsOn]);
        $today = $this->app->make(MembershipDays::class)->today();
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');

        $this->assertStringContainsString('today or later', (string) ($input['body']['properties']['endsOn']['description'] ?? ''));
        $this->assertFalse($this->formRequestAccepts(AssignMembershipRequest::class, $sent($yesterday)));
        $this->assertTrue($this->formRequestAccepts(AssignMembershipRequest::class, $sent($today)));
    }

    public function test_a_required_child_of_a_parent_that_is_surely_there_is_required_inside_it(): void
    {
        $input = $this->input(['place' => ['required', 'array'], 'place.room' => ['required', 'string']]);

        $this->assertSame(['place'], $input['body']['names'] ?? null);
        $this->assertSame(['room'], $input['body']['properties']['place']['required'] ?? null);
    }

    public function test_present_must_be_sent_and_required_must_be_sent_with_something_in_it(): void
    {
        $contracts = [
            'a text that must be sent' => [
                ['note' => ['present', 'string']],
                ['left out' => ['{}', false], 'blank' => ['{"note": ""}', false], 'written' => ['{"note": "A note"}', true], 'null' => ['{"note": null}', false]],
            ],
            'a list that may be empty' => [
                ['labels' => ['present', 'list'], 'labels.*' => ['string']],
                ['left out' => ['{}', false], 'empty' => ['{"labels": []}', true], 'written' => ['{"labels": ["a"]}', true], 'null' => ['{"labels": null}', false]],
            ],
            'a list that may not be empty' => [
                ['labels' => ['required', 'list'], 'labels.*' => ['string']],
                ['left out' => ['{}', false], 'empty' => ['{"labels": []}', false], 'written' => ['{"labels": ["a"]}', true]],
            ],
            'a map that may not be empty' => [
                ['weights' => ['required', 'array'], 'weights.*' => ['integer']],
                ['left out' => ['{}', false], 'empty' => ['{"weights": {}}', false], 'written' => ['{"weights": {"a": 1}}', true]],
            ],
        ];

        foreach ($contracts as $contract => [$rules, $bodies]) {
            $input = $this->input($rules);
            $this->assertSame([array_key_first($rules)], $input['body']['names'] ?? null, "{$contract}: the field is required");
            $schema = ['type' => 'object', 'properties' => $input['body']['properties'] ?? [], 'required' => $input['body']['names'] ?? []];
            foreach ($bodies as $case => [$json, $accepted]) {
                RulesHolder::$rules = $rules;
                $this->assertSame($accepted, $this->formRequestAccepts(RulesHolder::class, $json), "{$contract}, {$case}: the form request");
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
     * Whether an operation's form request accepts a JSON body, made and checked as the API layer's input
     * step makes it: from the request, with every field it does not declare refused, its blanks refused
     * and its `after()` checks run.
     *
     * @param  class-string<ApiRequest>  $class  The form request.
     * @param  string  $json  The body as sent.
     */
    private function formRequestAccepts(string $class, string $json): bool
    {
        $this->swap('request', Request::create('/api/v1/sketches', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json));
        // A form request is handed a redirector it never uses here; this one needs no session.
        $this->swap(Redirector::class, new Redirector($this->app->make(UrlGenerator::class)));
        $this->app->forgetInstance($class);
        try {
            $this->app->make($class);
        } catch (ValidationException) {
            return false;
        }

        return true;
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

    public function test_a_description_and_a_default_are_said_once_of_what_the_rules_declare(): void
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
            '%s: a description names place.seat, which is not a key its rules declare',
            '%s: the field title is described twice',
            '%s: a description of the body as a whole is said once, of a JSON body with fields',
            '%s: a description says nothing',
            '%s: a default names nothing, which is not a field its rules declare at the top of the input',
            '%s: the default of title is not of the field\'s type',
        ], $problems('POST'));
        $this->assertContains('%s: a description of the body as a whole is said once, of a JSON body with fields', $problems('GET'), 'A query is no body.');
    }

    public function test_required_beside_nullable_stops_it_and_a_nullable_list_of_values_takes_null(): void
    {
        foreach ([['required', 'nullable', 'string'], ['required_with:place', 'nullable', 'string']] as $rules) {
            try {
                $this->input(['note' => $rules, 'place' => ['sometimes', 'string']]);
                $this->fail('required beside nullable was written.');
            } catch (ContractError $error) {
                $this->assertSame([RulesHolder::class.' field note: says '.explode(':', $rules[0])[0].' beside nullable, and '.explode(':', $rules[0])[0].' refuses the null that nullable lets in; a field that must be sent and may be null says present'], $error->problems);
            }
        }
        $input = $this->input(['tone' => ['sometimes', 'nullable', 'in:low']]);

        $this->assertSame(['type' => ['string', 'null'], 'enum' => ['low', null]], $input['body']['properties']['tone'] ?? null);
        $this->assertSame([], (new SchemaValidator)->problems(null, $input['body']['properties']['tone'], []), 'The contract takes the null the server takes.');
        $this->assertTrue($this->formRequestAccepts($this->requestWith(['tone' => ['sometimes', 'nullable', 'in:low']])::class, '{"tone": null}'));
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
