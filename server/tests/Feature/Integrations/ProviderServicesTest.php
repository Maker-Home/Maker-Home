<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Mail\MailManager;
use Psr\Log\LoggerInterface;
use Tests\Support\Integrations\Services\ServicesGiven;
use Tests\Support\Integrations\Services\ServiceTaker;

/**
 * What a provider is given of the core (docs/design.md SEC-25, INT-6): each service on the list, as the
 * registry hands it to a provider that names it, offers no public way to the container, through which
 * every other service, setting and secret would be in reach.
 */
final class ProviderServicesTest extends IntegrationsTestCase
{
    /** The public methods by which an object hands out, or runs code with, the container it holds. */
    private const array CONTAINER_WAYS = ['getApplication', 'setApplication', 'getContainer', 'setContainer', 'extend'];

    public function test_no_service_a_provider_is_given_has_a_public_way_to_the_container(): void
    {
        $given = new ServicesGiven;
        $this->app->instance(ServicesGiven::class, $given);
        $provider = $this->enable($this->placeProvider(['class' => ServiceTaker::class, 'services' => ProviderFolders::SERVICES, 'webhook' => null]));

        $this->assertInstanceOf(InstalledProvider::class, $provider);
        $this->assertSame(ProviderState::InUse, $provider->state);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ProviderRegistry::class)->selfTest($provider));
        $this->assertSame(ProviderFolders::SERVICES, array_keys($given->services), 'The provider was given every service on the list.');
        foreach ($given->services as $service => $object) {
            $this->assertSame([], $this->containerWays($object), "{$service} is given as ".$object::class.', which reaches the container.');
        }
    }

    public function test_the_check_finds_the_way_to_the_container_in_the_mail_manager_and_the_log_manager(): void
    {
        $this->assertContains('getApplication', $this->containerWays($this->app->make(MailManager::class)));
        $this->assertContains('extend', $this->containerWays($this->app->make(LoggerInterface::class)), 'The log the container gives is not what a provider is given.');
    }

    /**
     * The public ways an object offers to the container: a method by one of those names, and a method or a
     * property declared to give a container.
     *
     * @param  object  $object  The object.
     * @return list<string> The names of the methods and properties.
     */
    private function containerWays(object $object): array
    {
        $ways = [];
        $class = new \ReflectionObject($object);
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (in_array($method->getName(), self::CONTAINER_WAYS, true) || $this->givesContainer($method->getReturnType())) {
                $ways[] = $method->getName();
            }
        }
        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($this->givesContainer($property->getType())) {
                $ways[] = $property->getName();
            }
        }

        return $ways;
    }

    /**
     * Whether a declared type is, or may be, a container.
     *
     * @param  ?\ReflectionType  $type  The type.
     */
    private function givesContainer(?\ReflectionType $type): bool
    {
        $named = $type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType ? $type->getTypes() : [$type];
        foreach ($named as $one) {
            if ($one instanceof \ReflectionNamedType && ! $one->isBuiltin() && is_a($one->getName(), Container::class, true)) {
                return true;
            }
        }

        return false;
    }
}
