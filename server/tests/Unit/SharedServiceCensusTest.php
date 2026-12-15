<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Access\ScanActivitySource;
use App\Services\Access\ToolSessionActivitySource;
use App\Services\Billing\ReversedTermHold;
use App\Services\Integrations\GuardedAccessRule;
use App\Services\Integrations\GuardedAccountingExporterPlugin;
use App\Services\Integrations\GuardedBackupDestinationPlugin;
use App\Services\Integrations\GuardedChallengePlugin;
use App\Services\Integrations\GuardedImportSourcePlugin;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\GuardedOAuthConnector;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\GuardedSessionPublisherPlugin;
use App\Services\Integrations\GuardedSettingOptions;
use App\Services\Integrations\GuardedStoragePlugin;
use App\Services\Integrations\GuardedWebhookReceiver;
use App\Services\Integrations\LaravelMailSender;
use App\Services\Integrations\PaymentPluginWords;
use App\Services\Ledger\InvoiceActivitySource;
use App\Services\Ledger\PaymentActivitySource;
use App\Services\Notifications\MessageActivitySource;
use App\Services\People\PersonPhotoFileReader;
use App\Services\Search\TypesenseSearchEngine;
use App\Services\SecondFactorPages\AgainFlows;
use App\Services\SecondFactorPages\AuthenticatorSetUpFlows;
use App\Services\SecondFactorPages\PasskeySetUpFlows;
use App\Services\SecondFactorPages\StepFlows;
use App\Services\SignInPages\KeyAttemptLimits;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\SignInAddressRequests;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInLinkLimits;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Every stateless service class is bound once, as a singleton, in its part's service provider, so the
 * container builds it once a process and never anew wherever another class takes it
 * (docs/codingStandards.md, Dependencies, plugins and hooks).
 *
 * A service, here, is a `final readonly` class under `app/Services` or `app/Support` that the container
 * builds from services alone: one the container has a binding for, or one whose constructor takes only
 * classes the container shares or other such services, beside values that keep their defaults, or no
 * constructor and a method to call. A collaborator is served when the container shares it, or gives it to
 * that class alone by a binding of its own. A class that takes the request or a value with no default is
 * not one. A service under `app/Services` that takes a collaborator built anew at each use is left out, so
 * that collaborator is never kept past its own life, and is named below with the reason. Each other
 * service is shared, unless it is named below with the reason it is built anew.
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs before every
 * change is landed.
 */
#[Group('rules')]
final class SharedServiceCensusTest extends TestCase
{
    /** The flows of the sign-in pages and their counts by target, each made anew wherever it is asked for. */
    private const string FLOW = 'a flow keeps no state and is never registered as a singleton';

    /**
     * The services built anew wherever they are taken, each with its reason.
     *
     * @var array<class-string, string>
     */
    private const array BUILT_ANEW = [
        SignInFlows::class => self::FLOW,
        Reauthenticating::class => self::FLOW,
        SignInLinkLimits::class => self::FLOW,
        KeyAttemptLimits::class => self::FLOW,
        AgainFlows::class => self::FLOW,
        StepFlows::class => self::FLOW,
        AuthenticatorSetUpFlows::class => self::FLOW,
        PasskeySetUpFlows::class => self::FLOW,
    ];

    /** A plugin's guard and its words, each made for one installed plugin. */
    private const string FOR_ONE_PLUGIN = 'it is made for one installed plugin';

    /** A source of a person's activity, which its part adds with a closure of its own. */
    private const string ACTIVITY_SOURCE = 'its part makes it with a closure of its own wherever the activity is read';

    /**
     * The services under `app/Services` that take a collaborator the container builds anew at each use, so
     * that binding them would keep that collaborator past its life, each with the reason.
     *
     * @var array<class-string, string>
     */
    private const array LEFT_OUT = [
        ScanActivitySource::class => self::ACTIVITY_SOURCE,
        ToolSessionActivitySource::class => self::ACTIVITY_SOURCE,
        ReversedTermHold::class => 'it is made for one reason a renewal is held',
        GuardedAccessRule::class => self::FOR_ONE_PLUGIN,
        GuardedAccountingExporterPlugin::class => self::FOR_ONE_PLUGIN,
        GuardedBackupDestinationPlugin::class => self::FOR_ONE_PLUGIN,
        GuardedChallengePlugin::class => self::FOR_ONE_PLUGIN,
        GuardedSessionPublisherPlugin::class => self::FOR_ONE_PLUGIN,
        GuardedImportSourcePlugin::class => self::FOR_ONE_PLUGIN,
        GuardedMessageTransportPlugin::class => self::FOR_ONE_PLUGIN,
        GuardedOAuthConnector::class => self::FOR_ONE_PLUGIN,
        GuardedSettingOptions::class => self::FOR_ONE_PLUGIN,
        GuardedPaymentPlugin::class => self::FOR_ONE_PLUGIN,
        GuardedStoragePlugin::class => self::FOR_ONE_PLUGIN,
        GuardedWebhookReceiver::class => self::FOR_ONE_PLUGIN,
        LaravelMailSender::class => 'it takes Laravel\'s mailer, which the framework binds anew at each use',
        PaymentPluginWords::class => self::FOR_ONE_PLUGIN,
        InvoiceActivitySource::class => self::ACTIVITY_SOURCE,
        PaymentActivitySource::class => self::ACTIVITY_SOURCE,
        MessageActivitySource::class => self::ACTIVITY_SOURCE,
        PersonPhotoFileReader::class => 'it is the photo files of a person, which its service provider makes and shares',
        TypesenseSearchEngine::class => 'it is made by its plugin, with the configuration the plugin reads',
        SignInAddressRequests::class => 'it takes the counts of the sign-in links, which a flow\'s are, made anew wherever they are asked for',
    ];

    public function test_every_stateless_service_is_shared_or_named_with_its_reason(): void
    {
        [$services] = $this->census();
        $wrong = [];
        foreach ($services as $class) {
            if (! $this->app->isShared($class)) {
                $wrong[] = "{$class} is built anew wherever it is taken: bind it as a singleton in its part's service provider, or name it here with its reason";
            }
        }
        foreach (array_keys(self::BUILT_ANEW) as $class) {
            if ($this->app->isShared($class)) {
                $wrong[] = "{$class} is named as built anew and is shared";
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_every_service_left_out_for_a_collaborator_built_anew_is_named_with_its_reason(): void
    {
        [, $leftOut] = $this->census();
        $wrong = [];
        foreach ($leftOut as $class => $collaborator) {
            if (str_starts_with($class, 'App\\Services\\') && ! array_key_exists($class, self::LEFT_OUT)) {
                $wrong[] = "{$class} takes {$collaborator}, which the container builds anew at each use: share that, or name the class here with its reason";
            }
        }
        foreach (array_keys(self::LEFT_OUT) as $class) {
            if (! array_key_exists($class, $leftOut)) {
                $wrong[] = "{$class} is named as left out and is not";
            }
        }

        $this->assertSame([], $wrong);
    }

    /**
     * The services of the census, as the class comment defines them, less those named as built anew, and
     * those left out for a collaborator the container builds anew.
     *
     * A class is first kept when each of its own parameters could be served, then left out while it takes a
     * class that is neither served nor kept, until nothing more is left out, so two services that take each
     * other through a lazy binding are both kept.
     *
     * @return array{0: list<string>, 1: array<string, string>} The services, and each class left out with the
     *                                                          collaborator that left it out.
     */
    private function census(): array
    {
        $needs = [];
        foreach ($this->classes() as $class) {
            $taken = $this->taken($class);
            if ($taken !== null && ! array_key_exists($class, self::BUILT_ANEW)) {
                $needs[$class] = $taken;
            }
        }
        $leftOut = [];
        do {
            $dropped = false;
            foreach ($needs as $class => $taken) {
                foreach ($taken as $type) {
                    if (! array_key_exists($type, $needs) && ! $this->served($class, $type)) {
                        unset($needs[$class]);
                        $leftOut[$class] = $type;
                        $dropped = true;

                        break;
                    }
                }
            }
        } while ($dropped);
        ksort($leftOut);

        return [array_keys($needs), $leftOut];
    }

    /**
     * Whether the container gives one class a collaborator it keeps: one given to that class alone by a
     * binding of its own, or one shared, read through the container's aliases, a deferred one once it is
     * asked for. The container keeps the bindings for one class out
     * of sight, so they are read from inside it.
     *
     * @param  string  $class  The class that takes it.
     * @param  string  $type  The type of the collaborator.
     */
    private function served(string $class, string $type): bool
    {
        /** @var array<string, array<string, mixed>> $contextual */
        $contextual = (fn (): array => $this->contextual)->call($this->app);
        if (isset($contextual[$class][$type]) || isset($contextual[$class][$this->app->getAlias($type)])) {
            return true;
        }
        if ($this->app->isDeferredService($type) || $this->app->isDeferredService($this->app->getAlias($type))) {
            $this->app->make($type);
        }

        return $this->app->isShared($this->app->getAlias($type));
    }

    /**
     * The classes the constructor of one class takes, where it may be a service at all; null where it may not.
     *
     * @param  class-string  $class  A `final readonly` class of the census's folders.
     * @return ?list<string> The types of the parameters that have no default, or an empty list for a
     *                       class the container has a binding for, whose binding says how it is made.
     */
    private function taken(string $class): ?array
    {
        if ($this->app->bound($class)) {
            return [];
        }
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            $methods = array_filter($reflection->getMethods(\ReflectionMethod::IS_PUBLIC), static fn (\ReflectionMethod $method): bool => ! $method->isStatic());

            return $methods === [] ? null : [];
        }
        $taken = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                continue;
            }
            $type = $parameter->getType();
            if (! $type instanceof \ReflectionNamedType || $type->isBuiltin() || $type->allowsNull() || $type->getName() === Request::class) {
                return null;
            }
            $taken[] = $type->getName();
        }

        return $taken === [] ? null : $taken;
    }

    /**
     * Every `final readonly` class under `app/Services` and `app/Support`, read from the file named after it.
     *
     * @return list<class-string>
     */
    private function classes(): array
    {
        $classes = [];
        foreach (['Services', 'Support'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path($folder), \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/^final readonly class '.$file->getBasename('.php').'\b/m', $source) === 1 && preg_match('/^namespace ([\w\\\\]+);/m', $source, $space) === 1) {
                    /** @var class-string $class */
                    $class = $space[1].'\\'.$file->getBasename('.php');
                    $classes[] = $class;
                }
            }
        }
        sort($classes);

        return $classes;
    }
}
