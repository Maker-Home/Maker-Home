<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Programs\ProgramChange;

/**
 * The input of changing the text of a program (docs/design.md EVT-1, EVT-11, POR-12): its description,
 * checked as a change of the program checks it, and nothing else of the program.
 */
#[Describes('What every session of the program shares, whole, in place of what it said. '.DocumentText::DESCRIPTION_MARKDOWN.' What to bring and wear and the materials are written here. Empty, or spaces alone, takes the description away.', field: 'description')]
#[Example(['description' => "Learn to sew a tote bag from start to finish.\nWear closed-toe shoes. Every material is provided."])]
final class ChangeProgramTextRequest extends ApiRequest
{
    /**
     * The one field, which is sent, empty or not.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'description' => ['present', 'string', 'max:'.ProgramFields::DESCRIPTION_MAX, PlainDocumentText::body()],
        ];
    }

    /**
     * The description is the caller's own words, so an empty one is a value: it takes the description away.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return ['description'];
    }

    /**
     * The change asked for: the description alone, an empty one, or one of spaces alone, kept as none.
     */
    public function change(): ProgramChange
    {
        $description = (string) $this->validated('description');

        return new ProgramChange(
            name: null,
            description: trim($description) === '' ? '' : DocumentText::body($description),
            pricingLevels: null,
            lengthSecondsSent: false,
            lengthSeconds: null,
            seatsSent: false,
            seats: null,
            ageLines: null,
        );
    }
}
