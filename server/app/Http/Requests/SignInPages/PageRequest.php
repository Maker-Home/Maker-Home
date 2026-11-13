<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The form request of a sign-in page (docs/design.md SEC-17, API-13): its `rules()` are the declaration
 * of what the page's form sends, and the one place it becomes typed values. A field it does not declare
 * is refused, as every form request refuses one, but for the forgery check's own `_token`. A refusal
 * sends the browser back to the form with what was wrong, in words for a person, and never says whether
 * an address is on file (SEC-16).
 */
abstract class PageRequest extends FormRequest
{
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
