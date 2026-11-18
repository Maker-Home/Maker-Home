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
 * The input of making a document (docs/design.md CNT-1): its title, its body and who it is for.
 */
#[Describes('What the document is called, one line.', field: 'title', checkedBeyondRules: true)]
#[Describes(DocumentText::MARKS, field: 'body')]
#[Describes('Who the document is shown to: a set of people, or null for everyone, who read it at its public address.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan or the role in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
#[Example(['title' => 'Workshop rules', 'body' => "# Before you start\n\n- Sign in at the desk.", 'audience' => ['set' => 'goodStandingOrGrace']])]
final class CreateDocumentRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return DocumentFields::rules(true);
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
     * The document asked for, its body with every line ended by a line feed.
     */
    public function writing(): DocumentWriting
    {
        return new DocumentWriting((string) $this->validated('title'), DocumentText::body((string) $this->validated('body')), DocumentFields::audience($this));
    }
}
