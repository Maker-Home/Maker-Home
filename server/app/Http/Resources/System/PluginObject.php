<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\Integrations\PluginObjectType;
use App\Support\Contract\Example;

/**
 * A typed object of the plugin interfaces (INT-19): a request a method takes, a result it
 * answers, or a value one of those holds, with its fields, its constants and the named constructors that
 * make it. An enum's cases are its constants.
 */
#[Example(['name' => 'PaymentChargeRequest', 'className' => 'App\\Contracts\\Plugins\\Payments\\PaymentChargeRequest', 'summary' => 'What a charge asks of the payment company.', 'type' => 'request'])]
final readonly class PluginObject
{
    /**
     * @param  string  $name  The class's short name, as a method's signature names it.
     * @param  string  $className  The class's fully qualified name.
     * @param  string  $summary  Its doc comment, as plain text, its paragraphs kept.
     * @param  PluginObjectType  $type  How it is used.
     * @param  list<PluginObjectField>  $fields  Its public properties and its constructor's parameters.
     * @param  list<PluginObjectConstant>  $constants  Its public constants, or an enum's cases.
     * @param  list<PluginMethod>  $constructors  Its named constructors: the public static methods that make it, each with its signature and its doc comment; empty where it is made with `new`.
     */
    public function __construct(
        public string $name,
        public string $className,
        public string $summary,
        public PluginObjectType $type,
        public array $fields,
        public array $constants,
        public array $constructors,
    ) {}
}
