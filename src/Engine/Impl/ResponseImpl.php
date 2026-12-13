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

use ZK\Engine\Response;

class ResponseImpl implements Response {
    protected string $content = '';
    protected int $statusCode = 200;
    protected array $headers = [];
    protected array $cookies = [];

    public function setContent(string $content): static {
        $this->content = $content;
        return $this;
    }

    public function getContent(): string {
        return $this->content;
    }

    public function setStatusCode(int $statusCode): static {
        $this->statusCode = $statusCode;
        return $this;
    }

    public function getStatusCode(): int {
        return $this->statusCode;
    }

    public function addHeaders(array $headers): static {
        $this->headers = array_merge(
            $this->headers,
            array_change_key_case($headers, CASE_LOWER)
        );
        return $this;
    }

    public function addHeader(string $name, string $value): static {
        $this->headers[strtolower($name)] = $value;
        return $this;
    }

    public function getHeaders(): array {
        return $this->headers;
    }

    public function setCookie(string $name, string $value, mixed $options = 0): static {
        $this->cookies[$name] = [ $value, $options ];
        return $this;
    }

    public function deleteCookie(string $name): static {
        return $this->setCookie($name, '', time() - 3600);
    }

    public function getCookies(): array {
        return array_map(fn($tuple) => $tuple[0], $this->cookies);
    }

    /**
     * generate an HTTP redirect
     *
     * @param string $url target URL
     * @param array query string key-value pairs (optional)
     * @param int|null redirect code (optional; default 307)
     */
    public function doHttpRedirect(string $url, array $params = [], ?int $code = null): void {
        $qs = http_build_query($params);
        if (strlen($qs))
            $url .= '?' . $qs;
        $this->addHeader("Location", $url);
        $this->setStatusCode($code ?? 307);
    }

    public function send(): void {
        http_response_code($this->statusCode);

        foreach ($this->headers as $name => $value)
            header("$name: $value", false);

        foreach ($this->cookies as $name => $tuple)
            setcookie($name, $tuple[0], $tuple[1]);

        if ($this->content) {
            ob_start("ob_gzhandler");
            echo $this->content;
            ob_end_flush();
        }
    }
}
