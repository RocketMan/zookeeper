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

namespace ZK\Engine\Impl;

use ZK\Engine\Request;
use ZK\Engine\Response;
use ZK\Engine\Session;
use ZK\Engine\RequestContext;

class RequestContextImpl implements RequestContext {
    protected array $requests = [];
    protected array $responses = [];

    public function push(Request $request): static {
        $this->requests[] = $request;
        $this->responses[] = new ResponseImpl();
        return $this;
    }

    public function pop(): ?Response {
        if ($this->requests) {
            array_pop($this->requests);
            return array_pop($this->responses);
        }

        return null;
    }

    public function getRequest(): Request {
        $count = count($this->requests);
        if ($count)
            return $this->requests[$count - 1];

        throw new \LogicException("no active request");
    }

    public function getMainRequest(): Request {
        $count = count($this->requests);
        if ($count)
            return $this->requests[0];

        throw new \LogicException("no active request");
    }

    public function getSession(bool $subrequest = false): Session {
        return $subrequest
            ? $this->getRequest()->getSession()
            : $this->getMainRequest()->getSession();
    }

    public function getResponse(): Response {
        $count = count($this->responses);
        if ($count)
            return $this->responses[$count - 1];

        throw new \LogicException("no active request");
    }
}
