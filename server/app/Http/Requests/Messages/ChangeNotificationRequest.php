<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\WordingVersion;
use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Notifications\TransportDestination;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The input of changing a notification (NTF-1, SLK-5): its long version, its short
 * version, either or both, and its destinations, sent whole. Only what is sent is changed, and
 * something must be.
 */
#[Example(['longVersion' => ['subject' => 'You are registered for {{session.title}}', 'body' => 'You are registered for {{session.title}} on {{session.startsAt}}.']])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('longVersion', 'notificationLongVersionInput')]
#[NamedInput('shortVersion', 'notificationShortVersionInput')]
#[NamedInput('destinations.*', 'transportDestinationInput')]
#[Describes('The long version, which email carries; only a notification with a channel that carries it takes one.', field: 'longVersion')]
#[Describes('The subject line, which is not blank.', field: 'longVersion.subject')]
#[Describes('The short version, which a chat message carries, to one person or to a destination; only a notification with a channel that carries it takes one.', field: 'shortVersion')]
#[Describes('The message transport that reaches the destination.', field: 'destinations.*.pluginId')]
#[Describes('The transport\'s own name or id for the destination.', field: 'destinations.*.destination')]
#[Describes('The body an email is made from.', field: 'longVersion.body')]
#[Describes('The body a chat message is made from.', field: 'shortVersion.body')]
#[Describes('The destinations its short version is posted to, sent whole, at most ten: each a place at a message transport.', field: 'destinations')]
final class ChangeNotificationRequest extends ApiRequest
{
    use ReadsWording;

    /** The most destinations a notification's short version is posted to, which this request's rule refuses past. */
    public const int MOST_DESTINATIONS = 10;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...self::versionRules(WordingVersion::Long),
            ...self::versionRules(WordingVersion::Short),
            'destinations' => ['sometimes', 'list', 'max:'.self::MOST_DESTINATIONS],
            'destinations.*' => ['array'],
            'destinations.*.pluginId' => ['required', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'destinations.*.destination' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The versions sent, the long first; empty when none was.
     *
     * @return list<Wording>
     */
    public function wordings(): array
    {
        return array_values(array_filter(array_map($this->versionSent(...), WordingVersion::cases())));
    }

    /**
     * The destinations sent; null when none were.
     *
     * @return ?list<TransportDestination>
     *
     * @throws \LogicException When a plugin id passed the rules and is not an id, which the rules prevent.
     */
    public function destinations(): ?array
    {
        $destinations = $this->validated('destinations');
        if (! is_array($destinations)) {
            return null;
        }
        $read = [];
        foreach ($destinations as $destination) {
            $destination = (array) $destination;
            $pluginId = PublicId::fromText((string) $destination['pluginId']);
            if ($pluginId instanceof Refusal) {
                throw new \LogicException('A destination\'s plugin id is checked by the rules.');
            }
            $read[] = new TransportDestination($pluginId, (string) $destination['destination']);
        }

        return $read;
    }
}
