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

class RequestContextImpl implements RequestContext {
    protected array $requests = [];

    public function push(Request $request): static {
        $this->requests[] = $request;
        return $this;
    }

    public function pop(): ?Request {
        return $this->requests ? array_pop($this->requests) : null;
    }

    public function getRequest(): ?Request {
        return $this->requests[count($this->requests) - 1] ?? null;
    }

    public function getSession(): Session {
        $request = $this->getRequest();
        if ($request)
            return $request->getSession();

        throw new \LogicException("getSession failed: no active request");
    }
}
