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

use League\CommonMark\GithubFlavoredMarkdownConverter;

class MarkdownHandler extends ResourceHandler {
    const STYLESHEET = "css/zoostyle.css";

    public function __construct(
        private GithubFlavoredMarkdownConverter $markdownConverter,
        RequestContext $requestContext,
    ) {
        parent::__construct($requestContext);
    }

    public function processRequest(): void {
        $target = $this->prepareRequest();
        if ($target === null)
            return;

        $response = $this->requestContext->getResponse();
        $response->addHeader("Content-Type", "text/html; charset=UTF-8");

        // for HEAD requests, there is nothing more to do
        if ($this->requestContext->getRequest()->getMethod() == "HEAD")
            return;

        $stylesheet = $this->requestContext->getRequest()->getAppBasePath()
                        . Decorator::decorateAsset(self::STYLESHEET);

        $title = basename($this->requestContext->getRequest()->getUri());
        $body = <<<ENDDOC
<!DOCTYPE html>
<html lang="en">
  <head>
    <link rel="stylesheet" href="$stylesheet">
    <title>$title</title>
  </head>
  <body>
    <div class='box'>
{$this->markdownConverter->convert(file_get_contents($target))}
    </div>
  </body>
</html>
ENDDOC;

        $response->setContent($body);
    }
}
