<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Sessions\CompletionStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Certifications\CertificationFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of marking a person who came to a session (docs/design.md EVT-10, CERT-3), the mark set whole:
 * completed, with the certifications they earned where the session's program grants several, all that it
 * grants where none is named; or Did not complete, with a note for whoever teaches them next, and nothing
 * earned.
 */
#[Describes('completed: they finished the session, and are granted what they earned. incomplete: they came and did not finish, and are granted nothing.', field: 'status')]
#[Describes('The certifications the person earned, each one the session\'s program grants; left out for all that it grants. Sent only with completed.', field: 'certificationIds', checkedBeyondRules: true)]
#[Describes('A certification the session\'s program grants.', field: 'certificationIds.*')]
#[Describes('Why they did not complete it, and what is left to do, for whoever teaches them next. Required with incomplete, and sent with nothing else.', field: 'note', checkedBeyondRules: true)]
#[Example(['status' => 'completed', 'certificationIds' => ['Kq7mZx2NvR9tLb4WpY8sHd']])]
final class SetRegistrationCompletionRequest extends ApiRequest
{
    /** The most certifications one marking names. */
    public const int MOST = 25;

    /** The most characters a note may have. */
    public const int LONGEST_NOTE = 1000;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::enum(CompletionStatus::class)],
            'certificationIds' => ['sometimes', 'list', 'max:'.self::MOST],
            'certificationIds.*' => ['string', CertificationFields::ID_PATTERN, 'distinct'],
            'note' => ['sometimes', 'string', 'min:1', 'max:'.self::LONGEST_NOTE],
        ];
    }

    /**
     * The checks the rules cannot state: a note with incomplete and never with completed, and certifications
     * never with incomplete.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'note' => function (Validator $validator): void {
                $status = $this->input('status');
                if ($status === CompletionStatus::Incomplete->value && ! $this->filled('note')) {
                    $validator->errors()->add('note', 'Write a note: why they did not complete the class, and what is left to do.');
                }
                if ($status === CompletionStatus::Completed->value && $this->has('note')) {
                    $validator->errors()->add('note', 'A note goes only with Did not complete.');
                }
            },
            'certificationIds' => function (Validator $validator): void {
                if ($this->input('status') === CompletionStatus::Incomplete->value && $this->has('certificationIds')) {
                    $validator->errors()->add('certificationIds', 'A person who did not complete the class earns no certification.');
                }
            },
        ];
    }

    /**
     * How the person is marked.
     */
    public function status(): CompletionStatus
    {
        $value = $this->validated('status');

        return CompletionStatus::from(is_string($value) ? $value : '');
    }

    /**
     * The public ids of the certifications named, in their order; null where the field was not sent.
     *
     * @return ?list<string>
     */
    public function certificationIds(): ?array
    {
        if (! $this->has('certificationIds')) {
            return null;
        }

        return array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', (array) $this->validated('certificationIds')));
    }

    /**
     * The note, sent with incomplete; empty where it was not sent.
     */
    public function note(): string
    {
        $value = $this->validated('note');

        return is_string($value) ? $value : '';
    }
}
