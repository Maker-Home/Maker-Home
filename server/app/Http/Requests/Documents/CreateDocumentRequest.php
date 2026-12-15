<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Services\Documents\DocumentInMenuColumn;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use App\Support\Documents\PlainDocumentText;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Validator;

/**
 * The input of making a document (docs/design.md CNT-1, CNT-7): its title, its description, its body or, for a
 * link, its web address, who it is for and whether it is listed in the menu.
 */
#[Describes('What the document is called, one line.', field: 'title', checkedBeyondRules: true)]
#[Describes(DocumentFields::DESCRIPTION_WORDS.' It belongs to the document, so changing it writes no version.', field: 'description')]
#[Describes(DocumentText::MARKDOWN.' Exactly one of body and linkUrl is given.', field: 'body', checkedBeyondRules: true)]
#[Describes('The web address of a document that is a link, in place of body: http or https, with a host and no user name or password, read as a browser reads it, and kept and answered as the browser writes it in ASCII. The document is then a link in every version: never signed, holding no file. Nothing fetches it. Exactly one of body and linkUrl is given.', field: 'linkUrl')]
#[Describes('Who may read the document: a set of people, or null for everyone, signed in or not. It belongs to the document, so changing it writes no version.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan, role or certification in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
#[Describes('Whether the document is listed on the portal\'s Documents and links list, which the main menu opens, for the people who may read it. A document not listed is still read at its address. True where it is left out. False is refused until the server\'s update that keeps it on the document finishes.', field: 'inMenu', checkedBeyondRules: true)]
#[Example(['title' => 'Workshop rules', 'body' => "# Before you start\n\n- Sign in at the desk.", 'audience' => ['set' => 'goodStandingOrGrace']])]
#[IdTypedBy('audience.recordId', 'audience.key')]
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
        return [
            ...DocumentFields::textRules(),
            DocumentFields::DESCRIPTION => DocumentFields::descriptionRules(),
            'body' => ['sometimes', 'string', 'max:'.DocumentText::BODY_MAX, PlainDocumentText::body()],
            'linkUrl' => DocumentFields::linkAddressRules(),
            ...DocumentFields::propertyRules(true),
        ];
    }

    /**
     * The checks the rules cannot state: exactly one of the body and the address is sent; and a document not listed refused while the migration that keeps
     * whether it is listed is pending, since every document is listed after it and the choice would be lost.
     *
     * @param  DocumentInMenuColumn  $column  Whether a document keeps whether it is listed yet.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(DocumentInMenuColumn $column): array
    {
        return [
            ...DocumentFields::titleCheck($this),
            ...DocumentFields::givenOnceCheck($this, ['body' => 'the text', 'linkUrl' => 'a web address']),
            ...DocumentFields::propertyChecks($this, $column, false),
        ];
    }

    /**
     * The body is the admin's own text, so a blank one is taken: a document may be a title and its files. A blank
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
     * The text asked for, its body with every line ended by a line feed; or the link asked for.
     */
    public function writing(): DocumentWriting
    {
        return DocumentFields::writing($this);
    }

    /**
     * What it is, as it is kept: empty for none.
     */
    public function description(): string
    {
        return DocumentFields::description($this->validated(DocumentFields::DESCRIPTION));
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
