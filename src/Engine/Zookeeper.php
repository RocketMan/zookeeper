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
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

use ZK\Engine\Impl\DefaultConfig;
use ZK\Engine\Impl\LoggerFactory;
use ZK\Engine\Impl\RequestContextImpl;
use ZK\Engine\Impl\RequestImpl;
use ZK\Engine\Impl\ResponseImpl;
use ZK\Persistence\Impl\PDO;
use ZK\Persistence\Impl\PDOFactory;

class Zookeeper {
    const VERSION = "3.3.2";

    const UA = "Zookeeper/2.0; (+https://zookeeper.ibinx.com/)";

    private Config $engineConfig;
    private Container $container;
    private RequestContextImpl $requestContext;

    public function __construct() {
        $config = new DefaultConfig();

        $this->engineConfig = $config->withConfigFrom('engine_config');
        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_map(
            fn($impl) => \DI\autowire($impl),
            $this->engineConfig->get('engine', []),
        ));

        $this->requestContext = new RequestContextImpl();

        $builder->addDefinitions([
            Config::class => $config,
            LoggerInterface::class => \DI\factory(fn(LoggerFactory $fact) => $fact->create()),
            PDO::class => \DI\factory(fn(PDOFactory $fact) => $fact->create()),
            RequestContext::class => $this->requestContext,
            Zookeeper::class => $this,
        ]);

        $this->container = $builder->build();
    }

    public function processRequest(ServerRequestInterface $request): Response {
        $request = $this->container->make(RequestImpl::class, [
            'delegate' => $request,
        ]);

        $router = $this->container->get(
            $this->engineConfig->get('router.class')
        );

        $pushed = false;
        $response = null;

        try {
            [ $request, $route ] = $router->route(
                $request,
                $this->engineConfig->get('router.routes', [])
            );

            $pushed = $this->requestContext->push($request);

            $dispatcher = $this->container->get($route);
            if ($dispatcher instanceof Dispatcher)
                $dispatcher->processRequest();
            else
                throw new \Exception("Invalid route '$route'");
        } catch(RouteException $e) {
            // requested resource does not match any of our routes
            $response = (new ResponseImpl())->setStatusCode(404);

            if (php_sapi_name() === 'cli')
                fwrite(STDERR, $e->getMessage() . PHP_EOL);
        } finally {
            if ($pushed)
                $response = $this->requestContext->pop();
        }

        return $response;
    }
}
