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

interface RequestContext {
    /**
     * get the current request
     *
     * the Request is immutable
     *
     * @return Request the request
     */
    public function getRequest(): Request;

    /**
     * get the top-level request
     *
     * the Request is immutable
     *
     * @return Request the main request
     */
    public function getMainRequest(): Request;

    /**
     * get the session
     *
     * this method can retrieve either the global session (default)
     * or one unique to the current subrequest.
     *
     * generally, the global session should be used unless you have
     * created a unique session environment in the subrequest.
     *
     * @param bool $subrequest true to get current request session, false for the global session (optional; default false)
     * @return Session the session
     */
    public function getSession(bool $subrequest = false): Session;

    /**
     * get the response for the current request
     *
     * the response object is mutable
     *
     * @return Response the response
     */
    public function getResponse(): Response;
}
