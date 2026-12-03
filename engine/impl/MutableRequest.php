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

/**
 * Mutable counterpart to Request, intended for use by components responsible
 * for preparing the request before application dispatch.
 *
 * Mutations must be completed and the request frozen before dispatch begins.
 * Once frozen, attempts to modify the request throw LogicException.
 *
 * Ordinary application components should depend on Request instead.
 */
interface MutableRequest extends Request {
    /**
     * set request metadata
     *
     * @param string $key attribute name
     * @param mixed $value attribute value
     */
    public function setAttribute(string $key, mixed $value): void;

    /**
     * freeze Request against further changes
     *
     * any attempt to modify Request following freeze raises an exception
     */
    public function freeze(): void;
}
