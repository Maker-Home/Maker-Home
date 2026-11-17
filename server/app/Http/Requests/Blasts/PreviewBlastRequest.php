<?php

declare(strict_types=1);

namespace App\Http\Requests\Blasts;

use App\Http\Requests\ApiRequest;
use App\Support\Blasts\BlastLongVersion;
use App\Support\Contract\Describes;
use App\Support\Contract\NamedInput;

/**
 * The input of previewing a blast (docs/design.md MSG-4, D201): versions not yet saved, to preview in place
 * of the saved ones; with neither, the blast as it is saved.
 */
#[NamedInput('longVersion', 'blastLongVersionInput')]
#[NamedInput('shortVersion', 'blastShortVersionInput')]
#[Describes('A long version not yet saved, to preview in place of the saved one.', field: 'longVersion')]
#[Describes('The subject line, one line that is not blank.', field: 'longVersion.subject')]
#[Describes('The body, plain text.', field: 'longVersion.body')]
#[Describes('A short version not yet saved, to preview in place of the saved one.', field: 'shortVersion')]
#[Describes('The body, plain text.', field: 'shortVersion.body')]
final class PreviewBlastRequest extends ApiRequest
{
    use BlastFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $rules = self::blastRules();

        return [
            'longVersion' => ['sometimes', 'array', 'min:1'],
            'longVersion.subject' => $rules['longVersion.subject'],
            'longVersion.body' => $rules['longVersion.body'],
            'shortVersion' => ['sometimes', 'array', 'min:1'],
            'shortVersion.body' => $rules['shortVersion.body'],
        ];
    }

    /**
     * The long version sent; null to preview the saved one.
     */
    public function longVersion(): ?BlastLongVersion
    {
        return $this->longVersionSent();
    }

    /**
     * The short version sent; null to preview the saved one.
     */
    public function shortBody(): ?string
    {
        return $this->shortBodySent();
    }
}
