<?php
/**
 * Zookeeper Online
 *
 * @author Jim Mason <jmason@ibinx.com>
 * @copyright Copyright (C) 1997-2026 Jim Mason <jmason@ibinx.com>
 * @link https://zookeeper.ibinx.com/
 * @license GPL-3.0
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License,
 * version 3, along with this program.  If not, see
 * http://www.gnu.org/licenses/
 *
 */

namespace ZK\Engine;

use DI\Container;
use DI\ContainerBuilder;
use DI\FactoryInterface;
use Psr\Container\ContainerInterface;

use ZK\Controllers\Controller;

class AppDispatcher implements Dispatcher, ContainerInterface, FactoryInterface {
    private Container $container;
    private string $default;

    public function __construct(
        Config $config,
        Container $bootstrapContainer,
        private Request $request,
    ) {
        $controllerConfig = $config->withConfigFrom('controller_config', 'controllers');

        $customControllers = $config->get('custom_controllers');
        if ($customControllers)
            $controllerConfig = $controllerConfig->merge($customControllers);

        $this->default = $controllerConfig->default();

        $builder = new ContainerBuilder();
        $builder->wrapContainer($bootstrapContainer);
        $builder->addDefinitions(array_map(
            fn($impl) => \DI\autowire($impl),
            $controllerConfig->asArray()
        ));

        $builder->addDefinitions([
            ContainerInterface::class => $this,
            FactoryInterface::class => $this,
        ]);

        $this->container = $builder->build();
    }

    /**
     * get the singleton for a specified class
     *
     * @param string $className name of target class
     * @return target class
     */
    public function get(string $className) {
        return $this->container->get($className);
    }

    /**
     * determine whether container can return an entry for the specified class
     *
     * @param string $className name of target class
     * @return bool true if entry can be returned, false otherwise
     */
    public function has(string $className): bool {
        return $this->container->has($className);
    }

    /**
     * return a new instance of the specified class
     *
     * @param string $className class to instantiate
     * @param array<String, String> names and values of ctor parameters (optional)
     * @return new instance of specified class
     */
    public function make(string $className, array $params = []): mixed {
        return $this->container->make($className, $params);
    }

    /**
     * dispatch request to the specified controller
     */
    public function processRequest(): void {
        $controller = $this->request->getRoutingParam('target');
        $controller = empty($controller) ||
                        !$this->container->has($controller)
                ? $this->default
                : $controller;

        $impl = $this->container->get($controller);
        if ($impl instanceof Controller) {
            $impl->processRequest();
            return;
        }

        throw new \Exception("Invalid target '$controller'");
    }
}
