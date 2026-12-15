<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * What marks a source's event an event of type Event, never a class (docs/design.md MIG-2): a title the setting
 * {@see ImportSettings::EVENT_TITLES} lists, compared as a title is ({@see ProgramNameMatch::normalized()}),
 * whatever the event's tags; a tag the setting {@see ImportSettings::EVENT_TAGS} lists, trimmed and
 * without regard to case; or no tag at all. Every other session is a class.
 */
final readonly class EventProgramMarks
{
    /**
     * @param  array<string, string>  $tags  The tags that mark an event of type Event, as the setting has them, by the tag as it is compared.
     * @param  array<string, true>  $titles  The titles that mark an event of type Event, as they are compared.
     */
    public function __construct(
        private array $tags,
        private array $titles,
    ) {}

    /**
     * The marks of one source, from the two settings' values.
     *
     * @param  array<array-key, mixed>  $tagSetting  The value of the tags' setting, by source.
     * @param  array<array-key, mixed>  $titleSetting  The value of the titles' setting, by source.
     * @param  string  $sourceName  The source's name.
     */
    public static function of(array $tagSetting, array $titleSetting, string $sourceName): self
    {
        $tags = [];
        $listed = $tagSetting[$sourceName] ?? [];
        foreach (is_array($listed) ? $listed : [] as $tag) {
            if (is_string($tag) && ImportSettings::tagCompared($tag) !== '') {
                $tags[ImportSettings::tagCompared($tag)] ??= trim($tag);
            }
        }
        $titles = [];
        $listed = $titleSetting[$sourceName] ?? [];
        foreach (is_array($listed) ? $listed : [] as $title) {
            if (is_string($title) && ProgramNameMatch::normalized($title) !== '') {
                $titles[ProgramNameMatch::normalized($title)] = true;
            }
        }

        return new self($tags, $titles);
    }

    /**
     * Whether a session is an event of type Event: its title is listed, it carries a listed tag, or it has no tag.
     *
     * @param  ?string  $title  The session's title; null for none.
     * @param  list<string>  $tags  The session's tags.
     */
    public function isGeneral(?string $title, array $tags): bool
    {
        return $this->byTitle($title) || $tags === [] || $this->tagsOf($tags) !== [];
    }

    /**
     * Whether a session's title is one the setting lists as marking an event of type Event.
     *
     * @param  ?string  $title  The session's title; null for none.
     */
    public function byTitle(?string $title): bool
    {
        return $title !== null && isset($this->titles[ProgramNameMatch::normalized($title)]);
    }

    /**
     * Of a session's tags, those that mark an event of type Event, as the setting has them, each once.
     *
     * @param  list<string>  $tags  The session's tags.
     * @return list<string>
     */
    public function tagsOf(array $tags): array
    {
        $carried = [];
        foreach ($tags as $tag) {
            $compared = ImportSettings::tagCompared($tag);
            if (isset($this->tags[$compared])) {
                $carried[$compared] = $this->tags[$compared];
            }
        }

        return array_values($carried);
    }
}
