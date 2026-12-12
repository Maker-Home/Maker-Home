<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\MailerFactory;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Mail\MailManager;
use Psr\Log\LoggerInterface;
use Tests\Support\Integrations\Services\ServicesGiven;
use Tests\Support\Integrations\Services\ServiceTaker;

/**
 * What a plugin is given of the core (docs/design.md SEC-25, INT-6): each service on the list, as the
 * registry hands it to a plugin that names it, offers no public way to the container, through which
 * every other service, setting and secret would be in reach, and neither does what its public getters
 * hand out, one level down, nor the mailer a plugin builds.
 */
final class PluginServicesTest extends IntegrationsTestCase
{
    /**
     * The public methods by which an object hands out, or runs code with, the container it holds: an
     * event dispatcher's way of making a listener from a class name makes any service and calls it.
     */
    private const array CONTAINER_WAYS = ['getApplication', 'setApplication', 'getContainer', 'setContainer', 'extend', 'makeListener', 'createClassListener'];

    public function test_no_service_a_plugin_is_given_has_a_public_way_to_the_container(): void
    {
        $given = new ServicesGiven;
        $this->swap(ServicesGiven::class, $given);
        // A message transport that carries text and receives replies, the one type of plugin given both takers of replies.
        $plugin = $this->enable($this->placePlugin(['class' => ServiceTaker::class, 'abilities' => ['carriesEmail', 'carriesText', 'receivesReplies'], 'services' => PluginFolders::SERVICES, 'webhook' => null]));

        $this->assertInstanceOf(InstalledPlugin::class, $plugin);
        $this->assertSame(PluginState::InUse, $plugin->state);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(PluginRegistry::class)->selfTest($plugin));
        $this->assertSame(PluginFolders::SERVICES, array_keys($given->services), 'The plugin was given every service on the list.');
        foreach ($given->services as $service => $object) {
            $this->assertSame([], $this->containerWays($object), "{$service} is given as ".$object::class.', which reaches the container.');
            foreach ($this->gotten($object) as $getter => $gotten) {
                $this->assertSame([], $this->containerWays($gotten), "{$service} hands out ".$gotten::class." by {$getter}(), which reaches the container.");
            }
        }
        $mailers = $given->services[MailerFactory::class] ?? null;
        $this->assertInstanceOf(MailerFactory::class, $mailers);
        $sender = $mailers->create(['transport' => 'array']);
        $this->assertSame([], $this->containerWays($sender), 'The mailer a plugin builds is given as '.$sender::class.', which reaches the container.');
        foreach ($this->gotten($sender) as $getter => $gotten) {
            $this->assertSame([], $this->containerWays($gotten), 'The mailer a plugin builds hands out '.$gotten::class." by {$getter}(), which reaches the container.");
        }
    }

    public function test_the_check_finds_the_way_to_the_container_in_the_mail_manager_the_log_manager_and_what_their_neighbours_hand_out(): void
    {
        $this->assertContains('getApplication', $this->containerWays($this->app->make(MailManager::class)));
        $this->assertContains('extend', $this->containerWays($this->app->make(LoggerInterface::class)), 'The log the container gives is not what a plugin is given.');
        $gottenFromHttp = $this->gotten($this->app->make(Factory::class));
        $this->assertArrayHasKey('getDispatcher', $gottenFromHttp, 'The container\'s HTTP client hands out its event dispatcher.');
        $this->assertContains('makeListener', $this->containerWays($gottenFromHttp['getDispatcher']));
        $gottenFromMailer = $this->gotten($this->app->make(MailManager::class)->build(['transport' => 'array']));
        $this->assertArrayHasKey('getViewFactory', $gottenFromMailer, 'Laravel\'s mailer hands out its view factory.');
        $this->assertContains('getContainer', $this->containerWays($gottenFromMailer['getViewFactory']));
    }

    /**
     * The objects an object's public getters hand out: each public method named `get...` that needs no
     * argument, called, where it answers an object.
     *
     * @param  object  $object  The object.
     * @return array<string, object> What each getter answered, by the getter's name.
     */
    private function gotten(object $object): array
    {
        $gotten = [];
        foreach ((new \ReflectionObject($object))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || ! str_starts_with($method->getName(), 'get') || $method->getNumberOfRequiredParameters() > 0) {
                continue;
            }
            $answer = $method->invoke($object);
            if (is_object($answer)) {
                $gotten[$method->getName()] = $answer;
            }
        }

        return $gotten;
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
