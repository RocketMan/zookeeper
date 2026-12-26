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

use DI\FactoryInterface;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriInterface;

use ZK\Engine\Config;
use ZK\Engine\Request;
use ZK\Engine\Session;
use ZK\Persistence\Impl\SessionImpl;

class RequestImpl implements Request {
    protected ?string $accept;
    protected ?string $locale;
    protected array $attributes;
    protected array $queryParams = [];
    protected array $postParams;
    private Session $session;

    public function __construct(
        protected Config $config,
        protected FactoryInterface $factory,
        protected ServerRequestInterface $delegate,
    ) {
        // alternative to $_GET that does not munge dots in parameter names
        $params = explode("&", $this->getUri()->getQuery());
        foreach ($params as $param) {
            $nameValue = explode("=", $param);
            $name = urldecode($nameValue[0]);
            $value = count($nameValue) > 1 ? urldecode($nameValue[1]) : '';
            $this->queryParams[$name] = $value;
        }

        $body = $delegate->getParsedBody(); // array|object|null
        $this->postParams = is_array($body) ? $body : [];

        $this->attributes = $delegate->getAttributes();
    }

    public function isCli(): bool {
        return php_sapi_name() == "cli";
    }

    public function getRemoteAddr(): ?string {
        return $this->getServerParam('REMOTE_ADDR');
    }

    public function getMethod(): string {
        return $this->delegate->getMethod();
    }

    public function getUri(): UriInterface {
        return $this->isCli() ? new Uri('/') : $this->delegate->getUri();
    }

    public function getClientScheme(): string {
        return $this->delegate->getUri()->getScheme();
    }

    public function getBaseUrl(): string  {
        if ($this->isCli())
            return '';

        // basepath is set by the router
        $basepath = $this->getAttribute('basepath', '/');
        $path = rtrim($this->getAppBasePath(), '/') . $basepath;

        // api gets path only
        if ($this->hasAttribute('version'))
            return $path;

        $uri = $this->delegate->getUri();

        $port = $uri->getPort();
        $port = (!$port || $port == 443 || $port == 80) ? '' : ':' . $port;

        // compose the URL
        return $this->getClientScheme() . "://" .
               $uri->getHost() . $port .
               $path;
    }

    public function getAppBasePath(): string {
        // mountpath is set by the router
        return $this->getAttribute('mountpath', '/');
    }

    public function getRequestTarget(): string {
        $uri = $this->getUri();
        $query = $uri->getQuery();

        return $uri->getPath() . ($query !== '' ? "?$query" : '');
    }

    public function getQueryParam(string $key, ?string $default = null): ?string {
        return $this->queryParams[$key] ?? $default;
    }

    public function getPostParam(string $key, ?string $default = null): ?string {
        return $this->postParams[$key] ?? $default;
    }

    public function hasRequestParam(string $key): bool {
        return array_key_exists($key, $this->postParams)
            || array_key_exists($key, $this->queryParams);
    }

    public function getRequestParam(string $key, ?string $default = null): ?string {
        return array_key_exists($key, $this->postParams)
                ? $this->postParams[$key]
                : $this->getQueryParam($key, $default);
    }

    public function getRoutingParam(string $key): string {
        return array_key_exists($key, $this->attributes)
                ? $this->attributes[$key]
                : $this->getRequestParam($key, '');
    }

    public function getCookie(string $key, ?string $default = null): ?string {
        $cookies = $this->delegate->getCookieParams();
        return is_array($cookies) && array_key_exists($key, $cookies)
                ? $cookies[$key]
                : $default;
    }

    public function getQueryParams(): array {
        return $this->queryParams;
    }

    public function getPostParams(): array {
        return $this->postParams;
    }

    public function getBody(): StreamInterface {
        return $this->delegate->getBody();
    }

    public function getUploadedFile(string $key): ?UploadedFileInterface {
         return $this->delegate->getUploadedFiles()[$key] ?? null;
    }

    public function getServerParam(string $key, ?string $default = null): ?string {
        $serverParams = $this->delegate->getServerParams();
        return $serverParams[$key] ?? $default;
    }

    public function getServerParams(): array {
        return $this->delegate->getServerParams();
    }

    public function addrInSubnet(string $addr, string $subnet): bool {
        $subnet = rtrim($subnet, '.');
        $segCount = substr_count($subnet, '.');
        if(strpos($subnet, '/') === false)
            $subnet .= str_repeat('.0', 3 - $segCount) . '/' . ++$segCount * 8;
        $parts = explode('/', $subnet);
        $netmask = ~(pow(2, 32 - $parts[1]) - 1);
        return (ip2long($addr) & $netmask) == (ip2long($parts[0]) & $netmask);
    }

    public function checkLocal(): bool {
        $local_subnet = $this->config->get('local_subnet');
        return !$local_subnet ||
                    $this->addrInSubnet($this->getRemoteAddr(), $local_subnet);
    }

    protected function weightedValuesFromHttp(string $header): array {
        $values = array_map(function($value) {
            $parts = array_map('trim', explode(';', $value));
            $token = array_shift($parts);
            $weight = 1.0;

            foreach ($parts as $parameter) {
                if (preg_match('/^q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/i', $parameter, $match)) {
                    $weight = (float)$match[1];
                    break;
                }
            }

            return [ $token, $weight ];
        }, explode(',', $header));

        usort($values, fn($a, $b) => $b[1] <=> $a[1]);

        return $values;
    }

    public function acceptMediaTypeFromHttp(string $header): ?string {
        $types = $this->weightedValuesFromHttp($header);

        return isset($types[0]) && $types[0][1] > 0
            ? strtolower($types[0][0])
            : null;
    }

    public function getClientMediaType(): string {
        return $this->accept ??= $this->acceptMediaTypeFromHttp($this->getServerParam('HTTP_ACCEPT', '*/*'));
    }

    public function acceptLocaleFromHttp(string $header): ?string {
        $locales = $this->weightedValuesFromHttp($header);

        // Accept-Language encodes locales with a hyphen (RFC 4646),
        // whilst PHP Locale functions return an underscore
        return isset($locales[0]) && $locales[0][1] > 0
            ? str_replace('-', '_', $locales[0][0])
            : null;
    }

    public function getClientLocale(): string {
        return $this->locale ??= $this->acceptLocaleFromHttp($this->getServerParam('HTTP_ACCEPT_LANGUAGE', 'en-US'));
    }

    public function isUsLocale(): bool {
        return !strcasecmp($this->getClientLocale(), 'en_US');
    }

    public function withAttribute(string $key, mixed $value): static {
        return $this->withAttributes([ $key => $value ]);
    }

    public function withAttributes(array $attributes): static {
        $new = clone $this;
        unset($new->session);
        $new->attributes = array_replace($new->attributes, $attributes);

        return $new;
    }

    public function hasAttribute(string $key): bool {
        return array_key_exists($key, $this->attributes);
    }

    public function getAttribute(string $key, mixed $default = null): mixed {
        return $this->attributes[$key] ?? $default;
    }

    public function getSession(): Session {
        return $this->session ??= $this->factory->make(SessionImpl::class, [
            'request' => $this,
        ]);
    }
}
