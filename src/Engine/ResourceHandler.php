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

abstract class ResourceHandler implements Dispatcher {
    public function __construct(
        protected RequestContext $requestContext,
    ) {}

    private function ifNoneMatchMatches(string $header, string $etag): bool {
        $header = trim($header);

        // wildcard matches any existing representation
        if ($header === '*') {
            return true;
        }

        // extract entity tags from a comma-separated list;
        // commas inside the quoted opaque tag are allowed
        if (!preg_match_all(
            '/(?:^|,)\s*(?:W\/)?"([^"]*)"\s*(?=,|$)/',
            $header,
            $matches
        )) {
            return false;
        }

        // If-None-Match uses weak comparison for GET and HEAD:
        // W/"abc" matches "abc".
        $opaqueTag = substr($etag, 1, -1);

        foreach ($matches[1] as $candidate) {
            if ($candidate === $opaqueTag) {
                return true;
            }
        }

        return false;
    }

    private function isNotModified(string $etag, int $mtime): bool {
        $noneMatch = $this->requestContext->getRequest()->getServerParam('HTTP_IF_NONE_MATCH');

        // If-None-Match takes precedence over If-Modified-Since.
        if ($noneMatch !== null) {
            return $this->ifNoneMatchMatches($noneMatch, $etag);
        }

        $modifiedSince = $this->requestContext->getRequest()->getServerParam(
            'HTTP_IF_MODIFIED_SINCE'
        );

        if ($modifiedSince === null) {
            return false;
        }

        $since = strtotime($modifiedSince);

        // ignore invalid HTTP dates
        return $since !== false && $mtime <= $since;
    }

    /**
     * get the request type (file extension)
     *
     * the default implementation returns the 'type' value set by the router
     *
     * @return string|null request type (without '.' prefix)
     */
    protected function getType(): ?string {
        return $this->requestContext->getRequest()->getAttribute('type');
    }

    /**
     * get the cache-control header
     *
     * @return string|null cache-control header or null if none (default)
     */
    protected function getCacheControl(): ?string {
        return null;
    }

    /**
     * validate the resource exists, is readable, and is within the
     * project.
     *
     * as well, this method provides etag and last-modified response headers
     * and related if-modified-since and if-none-match behaviour.
     *
     * if resource is invalid or unmodified, the method returns null,
     * in which case, the caller should stop processing.
     *
     * @return string|null target path or null if invalid or unmodified
     */
    protected function prepareRequest(): ?string {
        $request = $this->requestContext->getRequest();
        $baseDir = $request->getAttribute('basedir', '');
        $basePath = $request->getAttribute('basepath');

        $home = dirname(__DIR__, 2);
        $path = $home . $baseDir . $basePath;

        $type = $this->getType();
        if ($type !== null)
            $path .= ".{$type}";

        $target = realpath($path);

        // ensure file exists and is not outside project root
        $response = $this->requestContext->getResponse();
        if ($target === false ||
                !str_starts_with($target, $home . DIRECTORY_SEPARATOR) ||
                !is_file($target) ||
                !is_readable($target)) {
            $response->setStatusCode(404);
            return null;
        }

        $mtime = filemtime($target);
        $size = filesize($target);
        $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';

        $response->addHeader("ETag", $etag); // RFC 2616 requires ETag in 304 response
        $response->addHeader("Last-Modified", gmdate('D, d M Y H:i:s', $mtime) . " GMT");
        $cacheControl = $this->getCacheControl();
        if ($cacheControl !== null)
            $response->addHeader(...array_map('trim', explode(':', $cacheControl)));

        if ($this->isNotModified($etag, $mtime)) {
            $response->setStatusCode(304); // Not Modified
            return null;
        }

        return $target;
    }

    /**
     * handle the request
     */
    abstract public function processRequest(): void;
}
