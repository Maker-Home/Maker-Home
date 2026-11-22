<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

/**
 * One shared place an announcement may be posted to, or kept in as a persistent place, as the form's tick
 * carries it (docs/design.md MSG-12): the message transport's id and the place's id, which postAnnouncement takes, and the names
 * the server gave them when the form was drawn, which only the confirm reads. The tick's value is the
 * four as one JSON text, so a place's id is carried whatever characters it holds.
 */
final readonly class AnnouncementPlace
{
    /**
     * @param  string  $pluginId  The message transport's id.
     * @param  string  $place  The place's id, as the transport lists it.
     * @param  string  $name  The place's name, as the transport lists it.
     * @param  string  $transport  The message transport's name.
     */
    public function __construct(
        public string $pluginId,
        public string $place,
        public string $name,
        public string $transport,
    ) {}

    /**
     * The tick's value.
     */
    public function value(): string
    {
        return (string) json_encode(['pluginId' => $this->pluginId, 'place' => $this->place, 'name' => $this->name, 'transport' => $this->transport], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A tick's value read back.
     *
     * @param  string  $value  The value the form sent.
     * @return ?self Null where it is not a value a tick carries.
     */
    public static function fromValue(string $value): ?self
    {
        $read = json_decode($value, true);
        if (! is_array($read)) {
            return null;
        }
        $fields = [];
        foreach (['pluginId', 'place', 'name', 'transport'] as $field) {
            $one = $read[$field] ?? null;
            if (! is_string($one) || $one === '') {
                return null;
            }
            $fields[] = $one;
        }

        return new self(...$fields);
    }

    /**
     * Whether it is the same place as another: the same transport and the same place's id.
     *
     * @param  self  $other  The other.
     */
    public function isSameAs(self $other): bool
    {
        return $this->pluginId === $other->pluginId && $this->place === $other->place;
    }
}
