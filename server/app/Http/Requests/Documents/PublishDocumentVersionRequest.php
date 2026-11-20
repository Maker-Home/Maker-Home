<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\Agreements\AgreementFields;
use App\Http\Requests\ApiRequest;
use App\Services\Documents\DocumentSigningColumns;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use Illuminate\Validation\Validator;

/**
 * The input of publishing a version of a document (docs/design.md CNT-4, CNT-7): its whole text, the title and
 * the body. The version it was written from is the document's version tag the call takes in If-Match (API-26). Who may read the document and
 * whether it is listed are changed by changeDocument, and are refused here as fields this operation does not
 * take. A version of a document that must be signed may require everyone to sign again, by a day after today.
 */
#[Describes('The whole text of the next version. A text that is the current version\'s again writes nothing, and the version the document stands at is answered.')]
#[Describes('What the document is called, one line; a document always has a title.', field: 'title', checkedBeyondRules: true)]
#[Describes('The document\'s text, whole, written with the marks that the body of createDocument defines and held to the same characters; it may be empty.', field: 'body')]
#[Describes('The day by which everyone who signed an earlier version must sign this one, to require everyone to sign again. From that day, in the organization\'s time zone, a signature of an earlier version no longer counts. It is after today in the organization\'s time zone, so that people have time to sign, it is taken only on a document that must be signed, and it is refused while the server\'s update has not finished. Null or left out where earlier signatures still count.', field: 'signAgainBy', checkedBeyondRules: true)]
#[Example(['title' => 'Workshop rules', 'body' => "# Before you start\n\n- Sign in at the desk.\n- Wear safety glasses."])]
final class PublishDocumentVersionRequest extends ApiRequest
{
    /**
     * The fields: the title and the body required, the day to sign again by optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...DocumentFields::textRules(),
            'signAgainBy' => ['sometimes', 'nullable', 'string', AgreementFields::DAY_FORMAT],
        ];
    }

    /**
     * The checks the rules cannot state: a title sent is not empty; and a day to sign again by is after today in
     * the organization's days, so that nobody is shut out the moment the version is published, and is refused
     * while the migration that keeps it has not run, since a version is never changed and the day would be lost
     * for good. Whether the document must be signed is asked under its lock, as the version is written.
     *
     * @param  MembershipDays  $days  Today.
     * @param  DocumentSigningColumns  $column  Whether a version keeps its day yet, asked only when a day is sent.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days, DocumentSigningColumns $column): array
    {
        return [
            ...DocumentFields::titleCheck($this),
            'signAgainBy' => function (Validator $validator) use ($days, $column): void {
                $day = $this->input('signAgainBy');
                if ($validator->errors()->has('signAgainBy') || ! is_string($day)) {
                    return;
                }
                if ($day <= $days->today()) {
                    $validator->errors()->add('signAgainBy', 'Choose a day after today, so that people have time to sign.');
                } elseif (! $column->isThere()) {
                    $validator->errors()->add('signAgainBy', 'You can\'t require everyone to sign again until the update finishes.');
                }
            },
        ];
    }

    /**
     * The body is the admin's own text, so a blank one is taken: a document may be a title and its files.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return DocumentFields::OWN_VALUES;
    }

    /**
     * The text asked for, its body with every line ended by a line feed.
     */
    public function writing(): DocumentWriting
    {
        return new DocumentWriting((string) $this->validated('title'), DocumentText::body((string) $this->validated('body')));
    }

    /**
     * The day by which everyone must sign the version again, `Y-m-d`; null for none.
     */
    public function signAgainBy(): ?string
    {
        $day = $this->validated('signAgainBy');

        return is_string($day) ? $day : null;
    }
}
