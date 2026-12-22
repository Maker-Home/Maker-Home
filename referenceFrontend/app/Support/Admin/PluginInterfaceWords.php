<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PluginInterface;
use App\ApiClient\PluginMethod;
use App\ApiClient\PluginObject;
use App\ApiClient\PluginObjectField;
use App\ApiClient\PluginObjectType;
use App\ApiClient\ServerPart;
use Illuminate\Support\HtmlString;

/**
 * The words and the markup the Plugin interfaces pages draw around what the server answers (docs/design.md
 * INT-19): the part of the server and the use of an object in plain words, a doc comment's paragraphs and
 * its first sentence, a signature whose typed objects each lead to the object's card on the page, and the
 * objects the page of one interface draws.
 */
final readonly class PluginInterfaceWords
{
    /** The first part of the id of an object's card. */
    public const string OBJECT_ANCHOR = 'object-';

    /** The first part of the id of an interface's card. */
    public const string INTERFACE_ANCHOR = 'interface-';

    /**
     * The part of the server, in plain words.
     *
     * @param  ServerPart  $part  The part.
     */
    public static function part(ServerPart $part): string
    {
        return match ($part) {
            ServerPart::Payments => 'Payments',
            ServerPart::Messages => 'Messages',
            ServerPart::Events => 'Events',
            ServerPart::Imports => 'Imports',
            ServerPart::Files => 'Files',
            ServerPart::Security => 'Security',
            ServerPart::Backups => 'Backups',
            ServerPart::Access => 'Access',
            ServerPart::Pricing => 'Pricing',
            ServerPart::Integrations => 'Integrations',
        };
    }

    /**
     * How an object is used, in a word.
     *
     * @param  PluginObjectType  $type  Its use.
     */
    public static function objectType(PluginObjectType $type): string
    {
        return match ($type) {
            PluginObjectType::Request => 'Request',
            PluginObjectType::Result => 'Result',
            PluginObjectType::Value => 'Value',
        };
    }

    /**
     * A doc comment's paragraphs, each its own.
     *
     * @param  string  $summary  The text, its paragraphs apart by a blank line.
     * @return list<string>
     */
    public static function paragraphs(string $summary): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/\n\s*\n/', $summary) ?: []), static fn (string $paragraph): bool => $paragraph !== ''));
    }

    /**
     * A doc comment's first sentence: up to the first full stop that ends a sentence of its first paragraph.
     *
     * @param  string  $summary  The text.
     */
    public static function firstSentence(string $summary): string
    {
        $first = self::paragraphs($summary)[0] ?? '';

        return preg_match('/^.+?[.!?](?=\s+[A-Z(]|$)/s', $first, $match) === 1 ? $match[0] : $first;
    }

    /**
     * A signature, escaped, with each typed object it names leading to that object's card.
     *
     * @param  string  $signature  The signature, as the server gives it.
     * @param  list<string>  $objects  The short names of the objects among its types.
     */
    public static function signature(string $signature, array $objects): HtmlString
    {
        $html = e($signature);
        if ($objects !== []) {
            $names = implode('|', array_map(static fn (string $name): string => preg_quote(e($name), '/'), $objects));
            $html = (string) preg_replace_callback('/(?<![\w\\\\])('.$names.')(?![\w])/', static fn (array $match): string => '<a href="#'.self::OBJECT_ANCHOR.$match[1].'">'.$match[1].'</a>', $html);
        }

        return new HtmlString('<code>'.$html.'</code>');
    }

    /**
     * The objects the page of one interface draws, in the order the server gives them: each its methods
     * take or answer, the interface itself where it is an object too, and each object those name in a
     * field's type or a named constructor's signature, and so on.
     *
     * @param  PluginInterface  $item  The interface.
     * @param  list<PluginObject>  $objects  Every object the server gives.
     * @return list<PluginObject>
     */
    public static function objectsOf(PluginInterface $item, array $objects): array
    {
        $byName = [];
        foreach ($objects as $object) {
            $byName[$object->name] = $object;
        }
        $wanted = [$item->name => true];
        foreach ($item->methods as $method) {
            foreach ([...$method->takes, ...$method->answers] as $name) {
                $wanted[$name] = true;
            }
        }
        $waiting = array_keys($wanted);
        while ($waiting !== []) {
            $object = $byName[array_shift($waiting)] ?? null;
            if ($object === null) {
                continue;
            }
            $texts = [...array_map(static fn (PluginObjectField $field): string => $field->type, $object->fields), ...array_map(static fn (PluginMethod $method): string => $method->signature, $object->constructors)];
            foreach (array_keys($byName) as $name) {
                if (! isset($wanted[$name]) && preg_grep('/(?<![\w\\\\])'.preg_quote($name, '/').'(?!\w)/', $texts) !== []) {
                    $wanted[$name] = true;
                    $waiting[] = $name;
                }
            }
        }

        return array_values(array_filter($objects, static fn (PluginObject $object): bool => isset($wanted[$object->name])));
    }
}
