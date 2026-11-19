<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Services\Documents\DocumentInMenuColumn;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Validator;

/**
 * The input of making a document (docs/design.md CNT-1, CNT-7): its title, its body, who it is for and whether
 * it is listed in the menu.
 */
#[Describes('What the document is called, one line.', field: 'title', checkedBeyondRules: true)]
#[Describes(DocumentText::MARKS, field: 'body')]
#[Describes('Who may read the document: a set of people, or null for everyone, who read it at its public address. It belongs to the document, so changing it writes no version.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan or the role in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
#[Describes('Whether the document is listed on the portal\'s Documents list, which the main menu opens, for the people who may read it. A document not listed is still read at its address. True where it is left out. False is refused until the server\'s update that keeps it on the document finishes.', field: 'inMenu', checkedBeyondRules: true)]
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
        return [...DocumentFields::textRules(), ...DocumentFields::propertyRules(true)];
    }

    /**
     * The checks the rules cannot state, and a document not listed refused while the migration that keeps
     * whether it is listed is pending, since every document is listed after it and the choice would be lost.
     *
     * @param  DocumentInMenuColumn  $column  Whether a document keeps whether it is listed yet.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(DocumentInMenuColumn $column): array
    {
        return [...DocumentFields::titleCheck($this), ...DocumentFields::propertyChecks($this, $column, false)];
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
     * Who may read it; null for everyone.
     */
    public function audience(): ?PeopleSetChoice
    {
        return DocumentFields::audience($this);
    }

    /**
     * Whether it is listed in the menu: true where it was not sent.
     */
    public function inMenu(): bool
    {
        return DocumentFields::inMenu($this);
    }
}
