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
 * fewer fields than its {@see MinimumFields} says is refused. Whether the caller
 * may make the call is the API layer's question, asked before the input is looked at, so `authorize()`
 * always answers yes here. A refusal leaves as the malformed envelope, naming each field at fault.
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
     * Refuse the input, for the exception mapping to answer as malformed.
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
    }
}
