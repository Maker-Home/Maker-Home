<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Support\Api\FailedResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The form request of a sign-in page (docs/design.md SEC-17, API-13): its `rules()` are the declaration
 * of what the page's form sends, and the one place it becomes typed values. A field it does not declare
 * is refused, as every form request refuses one, but for the forgery check's own `_token`. A refusal
 * sends the browser back to the form with what was wrong, in words for a person, and never says whether
 * an address is on file (SEC-16). Only the address typed is shown again: nothing else a form sent is
 * kept in the browser's session for it, so a password typed is never written there (SEC-20, LOG-3).
 */
abstract class PageRequest extends FormRequest
{
    /** The fields a form shows again after a refusal; none of them is a password. */
    private const array SHOWN_AGAIN = ['address'];

    /**
     * The declaration of the form: Laravel's validation rules, by field.
     *
     * @return array<string, list<string>>
     */
    abstract public function rules(): array;

    /**
     * Yes: a sign-in page is open to every browser, and says itself who may do what.
     */
    final public function authorize(): bool
    {
        return true;
    }

    /**
     * What a person is told for each field that is wrong.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function messages(): array
    {
        return [
            'required' => 'This is needed.',
            'string' => 'This is needed.',
            'email' => 'Give an email address.',
            'max' => 'This is too long.',
            'same' => 'The two passwords are not the same.',
            'prohibited' => 'This form does not take that.',
        ];
    }

    /**
     * Send the browser back to the form with what was wrong, keeping only the fields it shows again, and
     * mark the call as a failure, which the page's limit counts against its source.
     *
     * @param  Validator  $validator  The failed validation.
     *
     * @throws HttpResponseException Always: the answer that sends the browser back.
     */
    #[\Override]
    protected function failedValidation(Validator $validator): never
    {
        FailedResponse::mark($this);

        throw new HttpResponseException($this->redirector->to($this->getRedirectUrl())
            ->withInput($this->only(self::SHOWN_AGAIN))
            ->withErrors($validator->errors(), $this->errorBag));
    }

    /**
     * A field's value, as text.
     *
     * @param  string  $field  The field, which the rules declare as a string.
     */
    protected function text(string $field): string
    {
        $value = $this->validated($field);

        return is_string($value) ? $value : '';
    }
}
