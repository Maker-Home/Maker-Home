<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use Illuminate\Validation\Validator;

/**
 * The input of publishing a version of a document (docs/design.md CNT-4, CNT-7): its whole text, the title and
 * the body, and the version it was written from where the caller names one. Who may read the document and
 * whether it is listed are changed by changeDocument, and are refused here as fields this operation does not
 * take.
 */
#[Describes('The whole text of the next version. A text that is the current version\'s again writes nothing, and the version the document stands at is answered.')]
#[Describes('What the document is called, one line; a document always has a title.', field: 'title', checkedBeyondRules: true)]
#[Describes('The document\'s text, whole, written with the marks that the body of createDocument defines and held to the same characters; it may be empty.', field: 'body')]
#[Describes('The number of the version the text was written from: the version the document stood at when the caller read it. Where the document has moved past it since, the version is refused with documentChangedSince and nothing is written. Left out, the version follows the one the document stands at.', field: 'fromVersion')]
#[Example(['title' => 'Workshop rules', 'body' => "# Before you start\n\n- Sign in at the desk.\n- Wear safety glasses.", 'fromVersion' => 1])]
final class PublishDocumentVersionRequest extends ApiRequest
{
    /**
     * The fields: the title and the body required, the version it was written from optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...DocumentFields::textRules(), 'fromVersion' => ['sometimes', 'integer:strict', 'min:1']];
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return DocumentFields::titleCheck($this);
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
     * The number of the version it was written from; null where none was named.
     */
    public function fromVersion(): ?int
    {
        $fromVersion = $this->validated('fromVersion');

        return is_int($fromVersion) ? $fromVersion : null;
    }
}
