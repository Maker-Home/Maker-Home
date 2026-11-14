<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\WordingVersion;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of sending an admin a notification as a test (docs/design.md NTF-1, D201): the version, which
 * goes by the first of the notification's channels that carries it and reaches the admin.
 */
#[Describes('The version sent: the long one, which email carries, or the short one, which a chat message carries.', field: 'version')]
final class SendNotificationTestRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['version' => ['required', Rule::enum(WordingVersion::class)]];
    }

    /**
     * The version.
     */
    public function version(): WordingVersion
    {
        return WordingVersion::from((string) $this->validated('version'));
    }
}
