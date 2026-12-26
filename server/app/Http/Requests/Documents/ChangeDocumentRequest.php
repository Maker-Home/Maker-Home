<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Services\Documents\DocumentInMenuColumn;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\MinimumFields;
use App\Support\Documents\DocumentChange;
use Illuminate\Validation\Validator;

/**
 * The input of changing a document's properties (CNT-7): its description, who may read it and
 * whether it is listed in the menu, only those sent changed, and a change that sends neither is refused. The text is
 * published as a version by publishDocumentVersion, so a title or a body here is refused as a field this
 * operation does not take. While the migration that keeps the properties on the document is pending, each
 * field sent is refused, since nothing could keep it.
 */
#[Example(['description' => 'What every member agrees to before using the shops.', 'audience' => null, 'inMenu' => true])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. They belong to the document, so changing them writes no version.')]
#[Describes(DocumentFields::DESCRIPTION_WORDS.' It belongs to the document, so changing it writes no version.', field: 'description')]
#[Describes('Who may read the document: a set of people, or null for everyone. It belongs to the document, so changing it writes no version. Refused until the server\'s update that keeps it on the document finishes.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan, role or certification in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
#[Describes('Whether the document is listed on the portal\'s Resources list, which the main menu opens, for the people who may read it. A document not listed is still read at its address. Refused until the server\'s update that keeps it on the document finishes.', field: 'inMenu', checkedBeyondRules: true)]
#[IdTypedBy('audience.recordId', 'audience.key')]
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
        return [DocumentFields::DESCRIPTION => DocumentFields::descriptionRules(), ...DocumentFields::propertyRules(false)];
    }

    /**
     * The checks the rules cannot state, and each field sent refused while the migration that keeps the
     * properties on the document is pending.
     *
     * @param  DocumentInMenuColumn  $column  Whether a document keeps its properties yet.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(DocumentInMenuColumn $column): array
    {
        return DocumentFields::propertyChecks($this, $column, true);
    }

    /**
     * A blank description is a value, which clears it.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return [DocumentFields::DESCRIPTION];
    }

    /**
     * The change asked for.
     */
    public function change(): DocumentChange
    {
        $setsAudience = array_key_exists('audience', $this->validated());
        $inMenu = $this->validated('inMenu');

        $description = $this->validated(DocumentFields::DESCRIPTION);

        return new DocumentChange(
            description: $description === null ? null : DocumentFields::description($description),
            setsAudience: $setsAudience,
            audience: $setsAudience ? DocumentFields::audience($this) : null,
            inMenu: is_bool($inMenu) ? $inMenu : null,
        );
    }
}
