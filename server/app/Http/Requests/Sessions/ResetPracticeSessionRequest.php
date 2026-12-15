<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of Start over on the practice session (docs/design.md EVT-48): whether the session is set for the
 * teacher card's guided tour, with every control the tour lights on the card at once, or put back as it starts.
 */
#[Describes('Whether the practice session is set for the guided tour of the teacher card, with every control the tour lights on the card at once; otherwise it is put back as it starts, with nothing pressed.', field: 'forTour')]
#[InputDefault('forTour', false)]
#[Example(['forTour' => true])]
final class ResetPracticeSessionRequest extends ApiRequest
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
            'forTour' => ['sometimes', 'boolean:strict'],
        ];
    }
}
