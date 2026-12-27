<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OAuthConnector;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginInterface as EveryPlugin;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PluginStore;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Contracts\Capabilities\SettingOptions;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\TaxRule;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginInterfaceRole;
use App\Enums\Integrations\PluginObjectType;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\ServerPart;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Http\Resources\System\PluginInterface;
use App\Http\Resources\System\PluginInterfaceAbility;
use App\Http\Resources\System\PluginInterfaceSpecification;
use App\Http\Resources\System\PluginManifestField;
use App\Http\Resources\System\PluginMethod;
use App\Http\Resources\System\PluginObject;
use App\Http\Resources\System\PluginObjectConstant;
use App\Http\Resources\System\PluginObjectField;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\PluginManifest;

/**
 * The server's plugin interfaces, as `readPluginInterfaces` publishes them (INT-19): read
 * from the code with reflection, so that every sentence is a doc comment of the code's own. What every
 * plugin implements comes first, then each capability's interface in the order of the capabilities, then
 * those a plugin implements beside its capability, then what the core hands a plugin. Every typed object a
 * method takes or answers is followed through the fields of the plugin interfaces' own objects until no
 * new class is reached. Nothing of an installed plugin is read.
 *
 * The code does not change while a process runs, so the answer is made once, when the container first
 * makes this service.
 */
final readonly class PluginInterfaces
{
    /** The part of the server that calls each interface, one line each. */
    public const array PARTS = [
        EveryPlugin::class => ServerPart::Integrations,
        PaymentInterface::class => ServerPart::Payments,
        AccountingExporterInterface::class => ServerPart::Payments,
        MessageTransportInterface::class => ServerPart::Messages,
        SessionPublisherInterface::class => ServerPart::Events,
        ImportSourceInterface::class => ServerPart::Imports,
        StorageInterface::class => ServerPart::Files,
        ChallengeInterface::class => ServerPart::Security,
        BackupDestinationInterface::class => ServerPart::Backups,
        WebhookReceiver::class => ServerPart::Integrations,
        AccessRule::class => ServerPart::Access,
        PriceRule::class => ServerPart::Pricing,
        TaxRule::class => ServerPart::Pricing,
        OAuthConnector::class => ServerPart::Integrations,
        SettingOptions::class => ServerPart::Integrations,
        PluginContext::class => ServerPart::Integrations,
        PluginSettings::class => ServerPart::Integrations,
        PluginStore::class => ServerPart::Integrations,
        PluginCache::class => ServerPart::Integrations,
    ];

    /** The interfaces beside the capabilities', in the order they are listed, each with what it is to a plugin. */
    public const array BESIDE = [
        WebhookReceiver::class => PluginInterfaceRole::Receiver,
        AccessRule::class => PluginInterfaceRole::Rule,
        PriceRule::class => PluginInterfaceRole::Rule,
        TaxRule::class => PluginInterfaceRole::Rule,
        OAuthConnector::class => PluginInterfaceRole::Declared,
        SettingOptions::class => PluginInterfaceRole::Declared,
        PluginContext::class => PluginInterfaceRole::Context,
        PluginSettings::class => PluginInterfaceRole::Context,
        PluginStore::class => PluginInterfaceRole::Context,
        PluginCache::class => PluginInterfaceRole::Context,
    ];

    /** What adding a plugin looks like (INT-19), in order, one sentence each. */
    public const array STEPS = [
        'Read the interface of the capability the plugin is for, its methods and the objects they take and answer.',
        'Copy the capability\'s fake plugin into a new folder under server/plugins as a starting point.',
        'Fill in the manifest: the plugin\'s name, its settings, such as its keys, and the webhook it receives.',
        'Implement the interface against the outside system\'s test account.',
        'Run the capability\'s conformance suite until it passes, since passing it is what accepts a plugin; no file of the core is edited.',
        'A system admin enables the plugin and enters its keys.',
    ];

    /** How a plugin says it receives webhooks. */
    private const string RECEIVER_DECLARED_BY = 'the manifest\'s webhook';

    /** How a plugin says it answers the lists of options its settings of type `choice` are picked from. */
    private const string SETTING_OPTIONS_DECLARED_BY = 'a setting of type choice, or a choice map, in the manifest';

    /** Where the fakes and the conformance suites are, from the repository's root. */
    private const string TEST_SUPPORT = 'server/tests/Support/Integrations';

    /** Their namespace. */
    private const string TEST_SUPPORT_NAMESPACE = 'Tests\\Support\\Integrations';

    /** The namespace whose objects' fields are followed: the plugin interfaces' own. */
    private const string FOLLOWED = 'App\\Contracts\\';

    /** The most objects the interfaces reach, which the code fixes: building more throws, so the contract is never written past it. */
    public const int MOST_OBJECTS = 140;

    /** The answer, built once. */
    private PluginInterfaceSpecification $specification;

    /**
     * @param  string  $repositoryRoot  The repository's root, which holds `server/`: each file is given from it.
     */
    public function __construct(string $repositoryRoot)
    {
        $this->specification = self::build(rtrim($repositoryRoot, '/'));
    }

    /**
     * The plugin interfaces, their objects, the manifest's fields, the services a manifest may name and the
     * steps of adding a plugin.
     */
    public function read(): PluginInterfaceSpecification
    {
        return $this->specification;
    }

    /**
     * Read the whole answer from the code.
     *
     * @param  string  $root  The repository's root.
     *
     * @throws \LogicException When the interfaces reach more than {@see MOST_OBJECTS} objects.
     */
    private static function build(string $root): PluginInterfaceSpecification
    {
        /** @var list<array{class: class-string, role: PluginInterfaceRole, id: string, abilities: list<PluginAbility>}> $entries */
        $entries = [['class' => EveryPlugin::class, 'role' => PluginInterfaceRole::Common, 'id' => lcfirst(self::shortName(EveryPlugin::class)), 'abilities' => PluginOwnAbility::cases()]];
        foreach (Capability::cases() as $capability) {
            $contract = $capability->contract();
            if ($contract !== null) {
                $entries[] = ['class' => $contract, 'role' => PluginInterfaceRole::Capability, 'id' => $capability->value, 'abilities' => $capability->abilities()];
            }
        }
        foreach (self::BESIDE as $class => $role) {
            $entries[] = ['class' => $class, 'role' => $role, 'id' => lcfirst(self::shortName($class)), 'abilities' => $class === WebhookReceiver::class ? WebhookReceiverAbility::cases() : []];
        }
        $itemClasses = array_column($entries, 'class');
        /** @var array<class-string, array{takes: bool, answers: bool}> $reached */
        $reached = [];
        $items = [];
        foreach ($entries as $entry) {
            $items[] = self::item($root, $entry['class'], $entry['role'], $entry['id'], $entry['abilities'], $itemClasses, $reached);
        }
        // The context a plugin's constructor takes is read for its fields too, as an object.
        $reached[PluginContext::class] ??= ['takes' => false, 'answers' => false];

        $objects = self::objects($reached, $itemClasses);
        if (count($objects) > self::MOST_OBJECTS) {
            throw new \LogicException('The plugin interfaces reach '.count($objects).' objects, more than '.self::MOST_OBJECTS.': raise PluginInterfaces::MOST_OBJECTS with the contract.');
        }

        return new PluginInterfaceSpecification(
            $items,
            $objects,
            self::manifestFields(),
            PluginFolders::SERVICES,
            self::STEPS,
        );
    }

    /**
     * One interface, its methods and those its abilities add, noting the objects they reach.
     *
     * @param  string  $root  The repository's root.
     * @param  class-string  $class  The interface.
     * @param  PluginInterfaceRole  $role  What it is to a plugin.
     * @param  string  $id  Its id.
     * @param  list<PluginAbility>  $abilities  Its optional abilities.
     * @param  list<class-string>  $itemClasses  Every interface listed, which is never an object.
     * @param  array<class-string, array{takes: bool, answers: bool}>  $reached  The objects reached so far, added to.
     */
    private static function item(string $root, string $class, PluginInterfaceRole $role, string $id, array $abilities, array $itemClasses, array &$reached): PluginInterface
    {
        $reflection = new \ReflectionClass($class);
        $summary = self::summary($reflection->getDocComment());
        $methods = [];
        foreach (self::ownMethods($reflection) as $method) {
            $methods[] = self::method($method, null, $abilities, $itemClasses, $reached);
        }
        $abilityEntries = [];
        foreach ($abilities as $ability) {
            $interface = self::abilityInterface($ability);
            $abilityEntries[] = new PluginInterfaceAbility((string) $ability->value, self::summary((new \ReflectionEnumUnitCase($ability, $ability->name))->getDocComment()), $interface);
            if ($interface === null || in_array($interface, $itemClasses, true) || ! interface_exists($interface)) {
                continue;
            }
            foreach (self::ownMethods(new \ReflectionClass($interface)) as $method) {
                $methods[] = self::method($method, (string) $ability->value, $abilities, $itemClasses, $reached);
            }
        }
        $name = $reflection->getShortName();
        $file = (string) $reflection->getFileName();
        $job = (string) preg_replace('/Interface$/', '', $name);
        $fake = self::TEST_SUPPORT_NAMESPACE.'\\Fake'.$job.'Plugin';
        $conformance = self::TEST_SUPPORT_NAMESPACE.'\\Conformance\\'.$name.'Conformance';

        return new PluginInterface(
            $id,
            $name,
            $class,
            str_starts_with($file, $root.'/') ? substr($file, strlen($root) + 1) : $file,
            $role,
            self::version($reflection),
            self::PARTS[$class] ?? ServerPart::Integrations,
            $summary,
            self::references($summary),
            $methods,
            $abilityEntries,
            self::declaredBy($class, $role),
            $class !== EveryPlugin::class && is_file($root.'/'.self::TEST_SUPPORT.'/Fake'.$job.'Plugin.php') ? $fake : null,
            is_file($root.'/'.self::TEST_SUPPORT.'/Conformance/'.$name.'Conformance.php') ? $conformance : null,
        );
    }

    /**
     * The public methods a class or an interface declares itself, in the order it declares them, leaving out
     * PHP's own magic methods.
     *
     * @param  \ReflectionClass<object>  $reflection  The class.
     * @return list<\ReflectionMethod>
     */
    private static function ownMethods(\ReflectionClass $reflection): array
    {
        $methods = [];
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === $reflection->getName() && ! $method->isStatic() && ! str_starts_with($method->getName(), '__')) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    /**
     * One method: its signature, its doc comment, the objects it takes and answers, the refusal codes its doc
     * comment names and the ability it needs.
     *
     * @param  \ReflectionMethod  $method  The method.
     * @param  ?string  $ability  The key of the ability whose own PHP interface declares it; null for the interface's own.
     * @param  list<PluginAbility>  $abilities  The interface's abilities, one of which its doc comment may say it needs.
     * @param  list<class-string>  $itemClasses  Every interface listed, which is never an object.
     * @param  array<class-string, array{takes: bool, answers: bool}>  $reached  The objects reached so far, added to.
     */
    private static function method(\ReflectionMethod $method, ?string $ability, array $abilities, array $itemClasses, array &$reached): PluginMethod
    {
        $doc = (string) $method->getDocComment();
        $declaring = $method->getDeclaringClass();
        $tags = self::tags($doc);
        $takes = [];
        foreach ($method->getParameters() as $parameter) {
            $takes = [...$takes, ...self::classesOf($parameter->getType())];
        }
        $answers = self::classesOf($method->getReturnType());
        foreach ($tags as $tag) {
            if ($tag['name'] === 'param') {
                $takes = [...$takes, ...self::docClasses(self::docType($tag['body']), $declaring)];
            } elseif ($tag['name'] === 'return') {
                $answers = [...$answers, ...self::docClasses(self::docType($tag['body']), $declaring)];
            }
        }
        $takes = self::objectsAmong($takes, $itemClasses);
        $answers = self::objectsAmong($answers, $itemClasses);
        foreach ($takes as $class) {
            $reached[$class] = ['takes' => true, 'answers' => $reached[$class]['answers'] ?? false];
        }
        foreach ($answers as $class) {
            $reached[$class] = ['takes' => $reached[$class]['takes'] ?? false, 'answers' => true];
        }

        return new PluginMethod(
            $method->getName(),
            self::signature($method),
            self::summary($doc),
            array_map(self::shortName(...), $takes),
            array_map(self::shortName(...), $answers),
            self::refusals($doc),
            $ability ?? self::neededAbility($doc, $abilities),
        );
    }

    /**
     * The objects reached, each read once, by name: those the plugin interfaces' own objects hold are
     * followed in turn.
     *
     * @param  array<class-string, array{takes: bool, answers: bool}>  $reached  The objects the methods reached.
     * @param  list<class-string>  $itemClasses  Every interface listed, which is never followed.
     * @return list<PluginObject>
     */
    private static function objects(array $reached, array $itemClasses): array
    {
        $queue = array_keys($reached);
        $objects = [];
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($objects[$class])) {
                continue;
            }
            $flags = $reached[$class] ?? ['takes' => false, 'answers' => false];
            $type = $flags['takes'] ? PluginObjectType::Request : ($flags['answers'] ? PluginObjectType::Result : PluginObjectType::Value);
            [$objects[$class], $held] = self::object($class, $type);
            if (! str_starts_with($class, self::FOLLOWED)) {
                continue;
            }
            foreach (self::objectsAmong($held, $itemClasses) as $next) {
                if (! isset($objects[$next])) {
                    $queue[] = $next;
                }
            }
        }
        $list = array_values($objects);
        usort($list, static fn (PluginObject $a, PluginObject $b): int => strcmp($a->name, $b->name));

        return $list;
    }

    /**
     * One object, with the classes its fields hold.
     *
     * @param  class-string  $class  The object's class.
     * @param  PluginObjectType  $type  How it is used.
     * @return array{0: PluginObject, 1: list<class-string>}
     */
    private static function object(string $class, PluginObjectType $type): array
    {
        $reflection = new \ReflectionClass($class);
        $fields = [];
        $constants = [];
        $held = [];
        if (enum_exists($class)) {
            foreach ((new \ReflectionEnum($class))->getCases() as $case) {
                $value = $case instanceof \ReflectionEnumBackedCase ? (string) $case->getBackingValue() : $case->getName();
                $constants[] = new PluginObjectConstant($case->getName(), $value, self::summary($case->getDocComment()));
            }

            return [new PluginObject($reflection->getShortName(), $class, self::summary($reflection->getDocComment()), $type, [], $constants, []), []];
        }
        $constructor = $reflection->getConstructor();
        $parameterDocs = [];
        foreach (self::tags((string) $constructor?->getDocComment()) as $tag) {
            if ($tag['name'] === 'param') {
                $parsed = self::parameterTag($tag['body']);
                if ($parsed !== null) {
                    $parameterDocs[$parsed['name']] = $parsed;
                }
            }
        }
        $parameters = [];
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $parameter = $property->isPromoted() ? ($parameters[$property->getName()] ?? null) : null;
            $doc = $parameterDocs[$property->getName()] ?? self::propertyDoc((string) $property->getDocComment());
            $required = $parameter !== null ? ! $parameter->isOptional() : ! $property->hasDefaultValue();
            $fields[] = new PluginObjectField($property->getName(), self::fieldType($property->getType(), $doc['type']), $doc['text'], $required && ! ($property->getType()?->allowsNull() ?? true));
            $held = [...$held, ...self::classesOf($property->getType()), ...self::docClasses($doc['type'], $reflection)];
        }
        if ($constructor !== null && $constructor->isPublic()) {
            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->isPromoted()) {
                    continue;
                }
                $doc = $parameterDocs[$parameter->getName()] ?? ['type' => '', 'text' => ''];
                $fields[] = new PluginObjectField($parameter->getName(), self::fieldType($parameter->getType(), $doc['type']), $doc['text'], ! $parameter->isOptional() && ! ($parameter->getType()?->allowsNull() ?? true));
                $held = [...$held, ...self::classesOf($parameter->getType()), ...self::docClasses($doc['type'], $reflection)];
            }
        }
        $constructors = [];
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $returns = self::classesOf($method->getReturnType());
            if ($method->isStatic() && $method->getDeclaringClass()->getName() === $class && ($returns === [$class] || in_array(self::typeText($method->getReturnType()), ['self', 'static'], true))) {
                $constructors[] = self::signed($method);
                foreach ($method->getParameters() as $parameter) {
                    $held = [...$held, ...self::classesOf($parameter->getType())];
                }
            }
        }
        foreach ($reflection->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if ($constant->getDeclaringClass()->getName() === $class) {
                $constants[] = new PluginObjectConstant($constant->getName(), self::valueText($constant->getValue()), self::summary($constant->getDocComment()));
            }
        }

        return [new PluginObject($reflection->getShortName(), $class, self::summary($reflection->getDocComment()), $type, $fields, $constants, $constructors), array_values(array_unique($held))];
    }

    /**
     * A named constructor of an object: its signature and its doc comment.
     *
     * @param  \ReflectionMethod  $method  The static method that makes the object.
     */
    private static function signed(\ReflectionMethod $method): PluginMethod
    {
        $doc = (string) $method->getDocComment();

        return new PluginMethod($method->getName(), self::signature($method), self::summary($doc), [], [], self::refusals($doc), null);
    }

    /**
     * A method's parameters and return type as PHP writes them, each class by its short name.
     *
     * @param  \ReflectionMethod  $method  The method.
     */
    private static function signature(\ReflectionMethod $method): string
    {
        $parameters = [];
        foreach ($method->getParameters() as $parameter) {
            $parameters[] = self::typeText($parameter->getType()).($parameter->isVariadic() ? ' ...' : ' ').'$'.$parameter->getName().self::defaultText($parameter);
        }
        $return = $method->getReturnType();

        return '('.implode(', ', $parameters).')'.($return === null ? '' : ': '.self::typeText($return));
    }

    /**
     * What a property's own doc comment says of it: the type its `@var` gives, and its text, or the words
     * after the `@var` where it has none.
     *
     * @param  string  $doc  The property's doc comment.
     * @return array{type: string, text: string}
     */
    private static function propertyDoc(string $doc): array
    {
        $type = '';
        $text = self::summary($doc);
        foreach (self::tags($doc) as $tag) {
            if ($tag['name'] === 'var') {
                $type = self::docType($tag['body']);
                $rest = trim(substr(trim($tag['body']), strlen($type)));
                $text = $text !== '' ? $text : self::plainText((string) preg_replace('/^\$\w+\s*/', '', $rest));
            }
        }

        return ['type' => $type, 'text' => $text];
    }

    /**
     * The fields of a plugin's manifest, as the manifest's reader knows them.
     *
     * @return list<PluginManifestField>
     */
    private static function manifestFields(): array
    {
        $fields = [];
        foreach (PluginManifest::FIELDS as $name => $field) {
            $fields[] = new PluginManifestField($name, $field['summary'], $field['required']);
        }

        return $fields;
    }

    /**
     * The interface's version: its constant `VERSION`, or the one of its own whose name ends in `_VERSION`.
     *
     * @param  \ReflectionClass<object>  $reflection  The interface.
     */
    private static function version(\ReflectionClass $reflection): ?string
    {
        foreach ($reflection->getReflectionConstants() as $constant) {
            $name = $constant->getName();
            $value = $constant->getValue();
            if ($constant->getDeclaringClass()->getName() === $reflection->getName() && ($name === 'VERSION' || str_ends_with($name, '_VERSION')) && is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * How a plugin says it implements an interface beside its capability: the receiver by its manifest's
     * webhook, a rule by the ability any plugin may declare that brings it; null for the others.
     *
     * @param  class-string  $class  The interface.
     * @param  PluginInterfaceRole  $role  What it is to a plugin.
     */
    private static function declaredBy(string $class, PluginInterfaceRole $role): ?string
    {
        if ($role === PluginInterfaceRole::Receiver) {
            return self::RECEIVER_DECLARED_BY;
        }
        if ($class === SettingOptions::class) {
            return self::SETTING_OPTIONS_DECLARED_BY;
        }
        if ($role !== PluginInterfaceRole::Rule && $role !== PluginInterfaceRole::Declared) {
            return null;
        }
        foreach (PluginOwnAbility::cases() as $ability) {
            if ($ability->interface() === $class) {
                return 'the ability '.$ability->value;
            }
        }

        return null;
    }

    /**
     * The PHP interface an ability adds, where its enum says one.
     *
     * @param  PluginAbility  $ability  The ability.
     * @return ?class-string
     */
    private static function abilityInterface(PluginAbility $ability): ?string
    {
        $enum = new \ReflectionEnum($ability);
        if (! $enum->hasMethod('interface')) {
            return null;
        }
        $interface = $enum->getMethod('interface')->invoke($ability);

        return is_string($interface) && interface_exists($interface) ? $interface : null;
    }

    /**
     * The ability a method's doc comment says it needs: a sentence that begins "Only" and names the
     * ability a plugin declares, or a refusal it answers a plugin that does not declare it; null where it
     * says neither.
     *
     * @param  string  $doc  The method's doc comment.
     * @param  list<PluginAbility>  $abilities  The interface's abilities.
     */
    private static function neededAbility(string $doc, array $abilities): ?string
    {
        $flat = (string) preg_replace('/\s+/', ' ', (string) preg_replace('/^\s*(\/\*\*|\*\/|\*)/m', '', $doc));
        $patterns = [
            '/(?:^|[.!?] )Only\b[^.]*?\bdeclares \{@see \w+::(\w+)\}/',
            '/code `\w+` from a plugin that does not declare \{@see \w+::(\w+)\}/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $flat, $match) === 1) {
                foreach ($abilities as $ability) {
                    if ($ability->name === $match[1]) {
                        return (string) $ability->value;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The refusal codes a doc comment names, in backticks, each once.
     *
     * @param  string  $doc  The doc comment.
     * @return list<string>
     */
    private static function refusals(string $doc): array
    {
        preg_match_all('/`([A-Za-z]+)`/', $doc, $matches);
        $codes = [];
        foreach ($matches[1] as $word) {
            if (RefusalCode::tryFrom($word) !== null && ! in_array($word, $codes, true)) {
                $codes[] = $word;
            }
        }

        return $codes;
    }

    /**
     * The design references a text makes, each as written, each once.
     *
     * @param  string  $text  The text.
     * @return list<string>
     */
    private static function references(string $text): array
    {
        preg_match_all('/\b[A-Z]{2,4}-\d+\b|\bsection \d+(?:\.\d+)?/', $text, $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * Of some classes, those that are typed objects of the plugin interfaces: the server's own classes that are
     * not themselves listed as an interface, each once.
     *
     * @param  list<class-string>  $classes  The classes.
     * @param  list<class-string>  $itemClasses  Every interface listed.
     * @return list<class-string>
     */
    private static function objectsAmong(array $classes, array $itemClasses): array
    {
        $found = [];
        foreach ($classes as $class) {
            if (str_starts_with($class, 'App\\') && ! in_array($class, $itemClasses, true) && ! in_array($class, $found, true)) {
                $found[] = $class;
            }
        }

        return $found;
    }

    /**
     * The classes a declared type names.
     *
     * @param  ?\ReflectionType  $type  The type.
     * @return list<class-string>
     */
    private static function classesOf(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            if ($type->isBuiltin() || in_array($name, ['self', 'static'], true)) {
                return [];
            }
            /** @var class-string $class */
            $class = $name;

            return [$class];
        }
        $classes = [];
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $inner) {
                $classes = [...$classes, ...self::classesOf($inner)];
            }
        }

        return $classes;
    }

    /**
     * The classes a doc comment's type names, each resolved as PHP would from the file of the class it is in.
     *
     * @param  string  $type  The type, as the doc comment writes it.
     * @param  \ReflectionClass<object>  $in  The class whose doc comment it is.
     * @return list<class-string>
     */
    private static function docClasses(string $type, \ReflectionClass $in): array
    {
        if ($type === '') {
            return [];
        }
        preg_match_all('/\\\\?[A-Z][A-Za-z0-9_]*(?:\\\\[A-Za-z0-9_]+)*/', $type, $matches);
        $imports = self::imports($in);
        $classes = [];
        foreach ($matches[0] as $name) {
            if (str_starts_with($name, '\\')) {
                $full = substr($name, 1);
            } else {
                $first = explode('\\', $name)[0];
                $full = isset($imports[$first]) ? $imports[$first].substr($name, strlen($first)) : $in->getNamespaceName().'\\'.$name;
            }
            if (class_exists($full) || interface_exists($full) || enum_exists($full)) {
                $classes[] = $full;
            }
        }

        return $classes;
    }

    /**
     * The names a class's file imports, by the name it uses.
     *
     * @param  \ReflectionClass<object>  $in  The class.
     * @return array<string, string>
     */
    private static function imports(\ReflectionClass $in): array
    {
        $file = $in->getFileName();
        $text = $file === false ? '' : (string) file_get_contents($file);
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+(\w+))?;/m', $text, $matches, PREG_SET_ORDER);
        $imports = [];
        foreach ($matches as $match) {
            $alias = ($match[2] ?? '') !== '' ? $match[2] : substr((string) strrchr('\\'.$match[1], '\\'), 1);
            $imports[$alias] = $match[1];
        }

        return $imports;
    }

    /**
     * A declared type as PHP writes it, each class by its short name.
     *
     * @param  ?\ReflectionType  $type  The type; null for none.
     */
    private static function typeText(?\ReflectionType $type): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            $short = $type->isBuiltin() ? $name : self::shortName($name);

            return $type->allowsNull() && ! in_array($name, ['null', 'mixed'], true) ? '?'.$short : $short;
        }
        if ($type instanceof \ReflectionUnionType) {
            return implode('|', array_map(static fn (\ReflectionType $inner): string => $inner instanceof \ReflectionIntersectionType ? '('.self::typeText($inner).')' : self::typeText($inner), $type->getTypes()));
        }
        if ($type instanceof \ReflectionIntersectionType) {
            return implode('&', array_map(self::typeText(...), $type->getTypes()));
        }

        return 'mixed';
    }

    /**
     * A field's type: as declared, or, for a list, as its doc comment gives it.
     *
     * @param  ?\ReflectionType  $type  The declared type.
     * @param  string  $docType  The type its doc comment gives; empty for none.
     */
    private static function fieldType(?\ReflectionType $type, string $docType): string
    {
        $declared = self::typeText($type);

        return $docType !== '' && str_contains($declared, 'array') ? $docType : $declared;
    }

    /**
     * A parameter's default, as PHP writes it after the parameter: ` = null`; nothing where it has none.
     *
     * @param  \ReflectionParameter  $parameter  The parameter.
     */
    private static function defaultText(\ReflectionParameter $parameter): string
    {
        if (! $parameter->isDefaultValueAvailable()) {
            return '';
        }
        $constant = $parameter->getDefaultValueConstantName();
        if ($constant !== null) {
            return ' = '.(str_contains($constant, '::') ? self::shortName(explode('::', $constant)[0]).'::'.explode('::', $constant)[1] : $constant);
        }
        $value = $parameter->getDefaultValue();

        return ' = '.(is_object($value) ? 'new '.self::shortName($value::class) : self::valueText($value, true));
    }

    /**
     * A constant's or a default's value as text: a list as JSON, a word as it is, or quoted as PHP writes it.
     *
     * @param  scalar|array<array-key, mixed>|\UnitEnum|null  $value  The value.
     * @param  bool  $quoted  Whether text is written as PHP writes it, in quotes.
     */
    private static function valueText(mixed $value, bool $quoted = false): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            is_string($value) => $quoted ? var_export($value, true) : $value,
            default => $value === [] ? '[]' : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * A class's short name.
     *
     * @param  string  $class  The class's fully qualified name.
     */
    private static function shortName(string $class): string
    {
        $at = strrpos($class, '\\');

        return $at === false ? $class : substr($class, $at + 1);
    }

    /**
     * A doc comment's text before its tags, as plain text: its paragraphs kept, each one line, with
     * `{@see X}` written `X`.
     *
     * @param  string|false  $doc  The doc comment; false for none.
     */
    private static function summary(string|false $doc): string
    {
        if ($doc === false || $doc === '') {
            return '';
        }
        $lines = [];
        foreach (self::lines($doc) as $line) {
            if (str_starts_with(ltrim($line), '@')) {
                break;
            }
            $lines[] = $line;
        }
        $paragraphs = [];
        foreach (preg_split('/\n\s*\n/', trim(implode("\n", $lines))) ?: [] as $paragraph) {
            $text = self::plainText($paragraph);
            if ($text !== '') {
                $paragraphs[] = $text;
            }
        }

        return implode("\n\n", $paragraphs);
    }

    /**
     * A doc comment's tags, each by its name with the rest of its text, its lines joined.
     *
     * @param  string  $doc  The doc comment.
     * @return list<array{name: string, body: string}>
     */
    private static function tags(string $doc): array
    {
        $names = [];
        $bodies = [];
        foreach (self::lines($doc) as $line) {
            $line = trim($line);
            if (preg_match('/^@(\w+)\s*(.*)$/', $line, $match) === 1) {
                $names[] = $match[1];
                $bodies[] = $match[2];
            } elseif ($bodies !== [] && $line !== '') {
                $bodies[count($bodies) - 1] .= ' '.$line;
            }
        }

        return array_map(static fn (string $name, string $body): array => ['name' => $name, 'body' => $body], $names, $bodies);
    }

    /**
     * A doc comment's lines, without its opening, its close and the star that begins each.
     *
     * @param  string  $doc  The doc comment.
     * @return list<string>
     */
    private static function lines(string $doc): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $doc) ?: [] as $line) {
            $line = (string) preg_replace('#^\s*/\*\*\s?|\s*\*/\s*$#', '', $line);
            $lines[] = (string) preg_replace('/^\s*\*\s?/', '', $line);
        }

        return $lines;
    }

    /**
     * A parameter's tag read: its type, its name and what it says.
     *
     * @param  string  $body  The tag's text after `@param`.
     * @return ?array{type: string, name: string, text: string} Null where it names no parameter.
     */
    private static function parameterTag(string $body): ?array
    {
        $type = self::docType($body);
        $rest = trim(substr(trim($body), strlen($type)));
        if (preg_match('/^(?:\.\.\.)?\$(\w+)\s*(.*)$/s', $rest, $match) !== 1) {
            return null;
        }

        return ['type' => $type, 'name' => $match[1], 'text' => self::plainText($match[2])];
    }

    /**
     * The type that begins a tag's text, brackets and all.
     *
     * @param  string  $body  The tag's text.
     */
    private static function docType(string $body): string
    {
        $body = trim($body);
        $depth = 0;
        $length = strlen($body);
        for ($at = 0; $at < $length; $at++) {
            $character = $body[$at];
            if (str_contains('<{(', $character)) {
                $depth++;
            } elseif (str_contains('>})', $character)) {
                $depth--;
            } elseif ($depth <= 0 && ctype_space($character)) {
                return substr($body, 0, $at);
            }
        }

        return $body;
    }

    /**
     * Words of a doc comment as one line of plain text, with `{@see X}` written `X`.
     *
     * @param  string  $text  The words.
     */
    private static function plainText(string $text): string
    {
        $text = (string) preg_replace('/\{@(?:see|link)\s+([^}\s]+)[^}]*\}/', '$1', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
