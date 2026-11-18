<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Documents\DocumentChange;
use App\Support\Documents\DocumentText;
use Illuminate\Validation\Validator;

/**
 * The input of changing a document (docs/design.md CNT-1, CNT-4): only the fields sent are changed, and a
 * change that sends none is refused. The document as it is after the change is kept as a new version. A
 * change that names the version it was made from is made only while the document still stands at it.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed; the document after the change is kept as its next version.')]
#[Describes('What the document is called, one line; a document always has a title.', field: 'title', checkedBeyondRules: true)]
#[Describes('The document\'s text, whole, written with the marks that the body of createDocument defines and held to the same characters; it may be empty.', field: 'body')]
#[Describes('The number of the version the change was made from: the version the document stood at when the caller read it. Where the document has moved past it since, the change is refused with documentChangedSince and nothing is changed. Left out, the change is made to the document as it stands.', field: 'fromVersion')]
#[Describes('Who the document is shown to from now: a set of people, or null for everyone.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan or the role in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
final class ChangeDocumentRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...DocumentFields::rules(false), 'fromVersion' => ['sometimes', 'integer:strict', 'min:1']];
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
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return DocumentFields::after($this);
    }

    /**
     * The change asked for.
     */
    public function change(): DocumentChange
    {
        $title = $this->validated('title');
        $body = $this->validated('body');
        $setsAudience = array_key_exists('audience', $this->validated());
        $fromVersion = $this->validated('fromVersion');

        return new DocumentChange(
            title: is_string($title) ? $title : null,
            body: is_string($body) ? DocumentText::body($body) : null,
            setsAudience: $setsAudience,
            audience: $setsAudience ? DocumentFields::audience($this) : null,
            fromVersion: is_int($fromVersion) ? $fromVersion : null,
        );
    }
}
