<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

/**
 * One destination an announcement may be posted to, or kept in as a pinned destination, as the form's tick
 * carries it (docs/design.md MSG-12): the message transport's id and the destination's id, which postAnnouncement takes, and the names
 * the server gave them when the form was drawn, which only the confirm reads. The tick's value is the
 * four as one JSON text, so a destination's id is carried whatever characters it holds.
 */
final readonly class AnnouncementDestination
{
    /**
     * @param  string  $pluginId  The message transport's id.
     * @param  string  $destination  The destination's id, as the transport lists it.
     * @param  string  $name  The destination's name, as the transport lists it.
     * @param  string  $transport  The message transport's name.
     */
    public function __construct(
        public string $pluginId,
        public string $destination,
        public string $name,
        public string $transport,
    ) {}

    /**
     * The tick's value.
     */
    public function value(): string
    {
        return (string) json_encode(['pluginId' => $this->pluginId, 'destination' => $this->destination, 'name' => $this->name, 'transport' => $this->transport], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        foreach (['pluginId', 'destination', 'name', 'transport'] as $field) {
            $one = $read[$field] ?? null;
            if (! is_string($one) || $one === '') {
                return null;
            }
            $fields[] = $one;
        }

        return new self(...$fields);
    }

    /**
     * Whether it is the same destination as another: the same transport and the same destination's id.
     *
     * @param  self  $other  The other.
     */
    public function isSameAs(self $other): bool
    {
        return $this->pluginId === $other->pluginId && $this->destination === $other->destination;
    }
}
