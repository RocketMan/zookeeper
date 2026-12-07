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

class RouteException extends \Exception {}

class Router {
    public function route(Request $request, array $routes): array {
        $path = $request->getUri()->getPath();

        if ($path !== '/') {
            $basePath = dirname(
                $request->getServerParam(
                    'SCRIPT_NAME',
                    '/index.php'
                )
            );

            if ($basePath !== '/') {
                $request = $request->withAttribute(
                    'mountpath',
                    substr($path, 0, strlen($basePath) + 1)
                );
                $path = substr($path, strlen($basePath));
            }
        }

        foreach ($routes as $route) {
            if (!preg_match($route['pattern'], $path, $matches))
                continue;

            foreach ($matches as $name => $value)
                if (is_string($name))
                    $request = $request->withAttribute($name, $value);

            foreach ($route['attributes'] ?? [] as $name => $value)
                $request = $request->withAttribute($name, $value);

            return [
                $request,
                $route['dispatcher'],
            ];
        }

        throw new RouteException("No route matched URI '$path'");
    }
}
