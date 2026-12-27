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

namespace ZK\API;

use ZK\Engine\Dispatcher;
use ZK\Engine\RequestContext;
use ZK\Engine\Zookeeper;

use DI\Container;
use Enm\JsonApi\Exception\JsonApiException;
use GuzzleHttp\Psr7\Uri;
use Psr\Log\LoggerInterface;

class ApiDispatcher implements Dispatcher {
    private const CORS_METHODS = "GET, HEAD, POST, PATCH, DELETE";
    private const CORS_MAX_AGE = 3600;

    public function __construct(
        protected Container $container,
        protected LazyApiConfig $config,
        protected LoggerInterface $logger,
        protected RequestContext $requestContext,
    ) {}

    protected function isPreflight() {
        $preflight = $this->requestContext->getRequest()->getMethod() == "OPTIONS";
        $response = $this->requestContext->getResponse();

        if ($preflight)
            $response->setStatusCode(204); // 204 No Content

        $origin = $this->requestContext->getRequest()->getServerParam('HTTP_ORIGIN');
        if ($origin) {
            foreach ($this->config->getAppConfig()->get('allowed_domains') as $domain) {
                if (preg_match("/" . preg_quote($domain) . "$/", $origin)) {
                    $response->addHeader("Access-Control-Allow-Origin", $origin);
                    $response->addHeader("Access-Control-Allow-Credentials", "true");
                    break;
                }
            }

            if ($preflight) {
                $response->addHeader("Access-Control-Allow-Methods", self::CORS_METHODS);
                $response->addHeader("Access-Control-Max-Age", self::CORS_MAX_AGE);
            }
        }

        return $preflight;
    }

    protected function serveRequest() {
        $apiServer = new ApiServer(new XADeserializer(), new XASerializer());

        $apiConfig = $this->config->getApiConfig();

        $apiConfig->iterate(fn($type, $handler) =>
            $apiServer->addHandler($type, $this->container->get($handler)));

        try {
            // Construct the uri prefix manually, as Request's api prefix
            // removal is broken for multilevel prefixes.
            $uri = $this->requestContext->getRequest()->getAttribute('path')
                    . '?' . $this->requestContext->getRequest()->getUri()->getQuery();

            $request = new ApiRequest(
                $this->requestContext->getRequest()->getMethod(),
                new Uri($uri),
                $apiServer->createRequestBody($this->requestContext->getRequest()->getBody()),
                null);

            $response = $apiServer->handleRequest($request);
        } catch(JsonApiException $e) {
            $response = $apiServer->handleException($e);
        } catch(\Throwable $e) {
            $errorId = strtoupper(substr(bin2hex(random_bytes(4)), 0, 5));

            $this->logger->error("[$errorId]: " . $e->getMessage());

            $response = $apiServer->handleException(
                new \Exception("Unable to process request [$errorId]")
            );

            $response->headers()->set("X-Request-Error-ID", $errorId);
        }

        $contextResponse = $this->requestContext->getResponse();
        $contextResponse->setStatusCode($response->status());
        $contextResponse->addHeader("X-Powered-By", Zookeeper::UA);
        $contextResponse->addHeaders($response->headers()->all());
        $contextResponse->setContent($apiServer->createResponseBody($response));
    }

    public function processRequest(): void {
        if (!$this->isPreflight())
            $this->serveRequest();
    }
}
