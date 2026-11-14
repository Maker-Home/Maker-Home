<?php

declare(strict_types=1);

namespace App\Http\Requests\PrintedCodes;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a printed code (docs/design.md ACC-4): what to call it.
 */
#[Describes('What the code is called, so it can be told from the person\'s others and revoked by itself: where it is stuck, or what it is printed on.', field: 'label')]
#[Example(['label' => 'Sample tag'])]
final class MakePrintedCodeRequest extends ApiRequest
{
    /**
     * The label.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['label' => ['required', 'string', 'min:1', 'max:100']];
    }

    /**
     * What the admin calls it.
     */
    public function label(): string
    {
        return (string) $this->validated('label');
    }
}
