<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use Fight\Common\Adapter\Messaging\Command\Sync\Routing\CommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\InMemoryCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\ServiceAwareCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Event\SynchronousEventDispatcher;
use Psr\Container\ContainerInterface;
use Yiisoft\Definitions\Reference;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * Class SynchronousMessagingProvider
 */
final readonly class SynchronousMessagingProvider implements ServiceProviderInterface
{
    /**
     * Configures one synchronous bus and resolves registered handler services on dispatch
     *
     * @param array<string, string> $handlers Command class to handler service ID
     *
     * @return array<string, mixed>
     */
    public static function commandDefinitions(array $handlers = []): array
    {
        $router = Reference::to(InMemoryCommandRouter::class);
        if ($handlers !== []) {
            $router = static function (ContainerInterface $container) use ($handlers): CommandRouter {
                $router = new ServiceAwareCommandRouter($container);
                $router->registerHandlers($handlers);

                return $router;
            };
        }

        return [
            CommandBus::class            => Reference::to(SynchronousCommandBus::class),
            SynchronousCommandBus::class => RoutingCommandBus::class,
            CommandRouter::class         => $router
        ];
    }

    /**
     * Returns shared synchronous messaging definitions
     *
     * @return array<string, mixed>
     */
    public function getDefinitions(): array
    {
        $events = new SimpleEventDispatcher();

        return [
            ...self::commandDefinitions(),
            SynchronousEventDispatcher::class => $events,
            InMemoryCommandRouter::class      => InMemoryCommandRouter::class,
            SimpleEventDispatcher::class      => $events
        ];
    }

    /**
     * Returns no synchronous messaging extensions
     *
     * @return array<string, mixed>
     */
    public function getExtensions(): array
    {
        return [];
    }
}
