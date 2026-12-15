<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\DocumentFields;
use App\Services\Documents\DocumentInMenuColumn;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Validator;

/**
 * The input of making a document from a certification (docs/design.md CNT-7): its title, its description, its body
 * and who it is for, as making any document takes them. It is not in the menu and is not signed, which only an admin who manages
 * documents, or agreements, sets.
 */
#[Describes('What the document is called, one line.', field: 'title', checkedBeyondRules: true)]
#[Describes(DocumentFields::DESCRIPTION_WORDS.' It belongs to the document, so changing it writes no version.', field: 'description')]
#[Describes(DocumentText::MARKDOWN, field: 'body')]
#[Describes('Who may read the document: a set of people, or null for everyone, signed in or not. Left out, it is for the holders of the certification, who read it while it is current, due for renewal, or expired and still renewable. It belongs to the document, so changing it writes no version.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan, role or certification in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
#[Example(['title' => 'Track saw procedure', 'body' => "# Before you start\n\n- Check the blade guard."])]
#[IdTypedBy('audience.recordId', 'audience.key')]
final class CreateCertificationDocumentRequest extends ApiRequest
{
    /**
     * The fields: the text, and who it is for, which may be left out.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $properties = DocumentFields::propertyRules(false);
        unset($properties['inMenu']);

        return [...DocumentFields::textRules(), DocumentFields::DESCRIPTION => DocumentFields::descriptionRules(), ...$properties];
    }

    /**
     * The checks the rules cannot state: a title sent is not empty, and an audience names a record exactly where
     * its set is one that names a record.
     *
     * @param  DocumentInMenuColumn  $column  Whether a document keeps whether it is listed yet.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(DocumentInMenuColumn $column): array
    {
        $checks = DocumentFields::propertyChecks($this, $column, false);
        // It is never in the menu, so the check of whether a document keeps that yet asks nothing here.
        unset($checks['inMenu']);

        return [...DocumentFields::titleCheck($this), ...$checks];
    }

    /**
     * The body is the writer's own text, so a blank one is taken: a document may be a title and its files. A blank
     * description is none.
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
     * What it is, as it is kept: empty for none.
     */
    public function description(): string
    {
        return DocumentFields::description($this->validated(DocumentFields::DESCRIPTION));
    }

    /**
     * Whether an audience was sent, null for everyone among them.
     */
    public function sendsAudience(): bool
    {
        return array_key_exists('audience', $this->validated());
    }

    /**
     * Who may read it, as sent; null for everyone, or where it was not sent.
     */
    public function audience(): ?PeopleSetChoice
    {
        return DocumentFields::audience($this);
    }
}
