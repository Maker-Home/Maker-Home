<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Contract\MinimumFields;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * The form request of an operation (docs/design.md SEC-17, API-1): its `rules()` are the declaration of
 * the operation's input, and the one place input becomes typed values.
 *
 * A field it does not declare is refused, not ignored, in the query as in the body, and a body with
 * fewer fields than its {@see MinimumFields} says is refused. So is a value that is a blank string, an
 * empty one or one of spaces alone, in any field: Laravel's rules other than the implicit ones pass such
 * a value unchecked, and input is checked as it was sent, so a blank would otherwise reach the
 * operation as if it were a value. A field with nothing to say is left out, or sent as null where its
 * rules take null. A field whose whole value is the caller's own, which a request names in
 * {@see ownValues()}, such as a setting's value, takes a blank as any other value. Whether the caller
 * may make the call is the API layer's question, asked before the input is looked at, so `authorize()`
 * always answers yes here. A refusal leaves as the malformed envelope, naming each field at fault.
 *
 * A check that no rule can make, one that compares two fields or reads the clock, is made in `after()`
 * and nowhere else, so that the contract says it: the hook returns each check keyed by the field it can
 * fail, and the generator stops at a field so checked that `Describes` does not say is checked beyond its
 * rules (R260). The other hooks a form request has for checking its input are closed here: what is
 * prepared, read and checked, the validation made and the refusal of undeclared fields, which no
 * request can turn off. A request that makes its own validation in a `validator()` method, which Laravel
 * would call in place of the rules, stops the generator.
 */
abstract class ApiRequest extends FormRequest
{
    /**
     * The declaration of the operation's input: Laravel's validation rules, by field.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * Yes: the API layer has already decided who may call.
     */
    final public function authorize(): bool
    {
        return true;
    }

    /**
     * Nothing: a check beyond the rules is made in `after()`, where the contract reads it.
     *
     * @param  Validator  $validator  The validation.
     */
    final protected function withValidator(Validator $validator): void {}

    /**
     * Nothing: the input is checked before it passes, never after.
     */
    #[\Override]
    final protected function passedValidation(): void {}

    /**
     * Nothing: the input is checked as it was sent, never changed first.
     */
    #[\Override]
    final protected function prepareForValidation(): void {}

    /**
     * Yes, always: a field the rules do not declare is refused, and no request turns that off, by the
     * attribute Laravel offers or otherwise.
     */
    #[\Override]
    final protected function shouldFailOnUnknownFields(): bool
    {
        return true;
    }

    /**
     * The input checked: the query and the body, as Laravel reads them.
     *
     * @return array<array-key, mixed>
     */
    #[\Override]
    final public function validationData(): array
    {
        return parent::validationData();
    }

    /**
     * The rules checked: the request's `rules()`, which the contract is written from.
     *
     * @return array<array-key, mixed>
     */
    #[\Override]
    final protected function validationRules(): array
    {
        return parent::validationRules();
    }

    /**
     * The validation, made as Laravel makes it from the rules, with `after()` and the refusal of
     * undeclared fields and blanks.
     */
    #[\Override]
    final protected function getValidatorInstance(): Validator
    {
        return parent::getValidatorInstance();
    }

    /**
     * Check the input, as Laravel checks a form request once it is made.
     *
     * @throws ValidationException When the input is refused.
     */
    #[\Override]
    final public function validateResolved(): void
    {
        parent::validateResolved();
    }

    /**
     * Refuse the input, for the exception mapping to answer as invalidArgument.
     *
     * @param  Validator  $validator  The failed validation.
     *
     * @throws ValidationException Always.
     */
    #[\Override]
    protected function failedValidation(Validator $validator): never
    {
        throw new ValidationException($validator);
    }

    /**
     * Refuse every field of the query and the body that the rules do not declare, and a body that carries
     * fewer of its fields than the class's {@see MinimumFields} asks.
     *
     * @param  Validator  $validator  The validation, which gains an error for each such field.
     */
    #[\Override]
    protected function validateNoUnknownFields(Validator $validator): void
    {
        $declared = array_keys($this->rules());
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();
        foreach ($this->dotInputKeys([...$this->query->all(), ...$body]) as $field) {
            if (! $this->isKnownField($field, $declared)) {
                $validator->errors()->add(str_replace('\.', '.', $field), 'The operation takes no such field.');
            }
        }
        foreach ((new \ReflectionClass($this))->getAttributes(MinimumFields::class) as $attribute) {
            $attribute->newInstance()->check($validator, $body, $declared);
        }
        foreach ([$this->query->all(), $body] as $input) {
            $this->refuseBlanks($validator, array_diff_key($input, array_flip($this->ownValues())), '');
        }
    }

    /**
     * The fields whose whole value is the caller's own, checked by the operation and not here, so a blank
     * string in them is a value like any other: none, unless a request says so.
     *
     * @return list<string>
     */
    protected function ownValues(): array
    {
        return [];
    }

    /**
     * Give an error for each blank string in some input, by its dotted field name.
     *
     * @param  Validator  $validator  The validation.
     * @param  array<array-key, mixed>  $input  The input, or a part of it.
     * @param  string  $prefix  The dotted name of the part, with its trailing dot; empty at the top.
     */
    private function refuseBlanks(Validator $validator, array $input, string $prefix): void
    {
        foreach ($input as $key => $value) {
            $field = $prefix.$key;
            if (is_array($value)) {
                $this->refuseBlanks($validator, $value, $field.'.');
            } elseif (is_string($value) && trim($value) === '') {
                $validator->errors()->add($field, 'A blank value is not taken. Leave the field out, or send null where it takes none.');
            }
        }
    }
}
