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

use axy\sourcemap\SourceMap;
use JSMin\JSMin;

class AssetMinifier extends ResourceHandler {
    protected string $type;

    public function __construct(
        RequestContext $requestContext,
    ) {
        parent::__construct($requestContext);

        $this->type = $requestContext->getRequest()->getAttribute('type');
    }

    protected function getType(): ?string {
        // javascript source and map files reference underlying js asset
        switch ($this->type) {
        case "map":
        case "src.js":
            $type = "js";
            break;
        default:
            $type = $this->type;
            break;
        }

        return $type;
    }

    protected function getHeaders(): array {
        return [
            "Cache-Control" => "public, max-age=31536000, immutable",
        ];
    }

    public function processRequest(): void {
        $target = $this->prepareRequest();
        if ($target === null)
            return;

        switch ($this->type) {
        case "css":
            $this->minifyCSS($target);
            break;
        case "js":
            $this->minifyJS($target);
            break;
        case "map":
            $this->emitMap($target);
            break;
        case "src.js":
        case "xslt":
            $this->emitSource($target);
            break;
        }
    }

    // function for compressing the CSS as tightly as possible
    // Adapted from: https://gist.github.com/Xeoncross/2407286
    private function compressCSS(string $text): string {
        // Remove CSS comments
        $buffer = preg_replace('!/\*[^*]*\*+([^/][^*]*\*+)*/!', '', $text);

        // Remove tabs, spaces, newlines, etc.
        $buffer = str_replace(
            ["\r\n", "\r", "\n", "\t", '  ', '    ', '    '], '', $buffer);
        return $buffer;
    }

    protected function minifyCSS(string $target): void {
        $this->requestContext->getResponse()->addHeader("Content-Type", "text/css");

        // for HEAD requests, there is nothing more to do
        if ($this->requestContext->getRequest()->getMethod() == "HEAD")
            return;

        $this->requestContext->getResponse()->setContent(
            $this->compressCSS(file_get_contents($target))
        );
    }

    protected function minifyJS(string $target): void {
        $response = $this->requestContext->getResponse();
        $response->addHeader("Content-Type", "application/javascript");

        // only announce source maps on files which are not already minified
        $minified = str_ends_with($target, ".min.js");
        if (!$minified) {
            $uri = $this->requestContext->getRequest()->getUri()->getPath();
            $i = strrpos($uri, ".");
            $base = ($i !== false) ? substr($uri, 0, $i) : $uri;
            $response->addHeader("SourceMap", "{$base}.map");
        }

        // for HEAD requests, there is nothing more to do
        if ($this->requestContext->getRequest()->getMethod() == "HEAD")
            return;

        // if file is already minified, return it as-is
        if ($minified) {
            $response->setContent(file_get_contents($target));
            return;
        }

        $response->setContent(JSMin::minify(file_get_contents($target)));
    }

    /**
     * find JavaScript identifiers and their line/column positions
     *
     * comments, whitespace, and string/template literals are skipped
     *
     * @param string $text JavaScript text to parse
     * @return array token-line-column tuples (positions are zero-based)
     */
    private function jsIdentifiers(string $text): array {
        $tokens = [];
        $length = strlen($text);
        $i = 0;
        $line = 0;
        $col = 0;

        while ($i < $length) {
            $c = $text[$i];
            $next = ($i + 1 < $length) ? $text[$i + 1] : '';

            // line comment
            if ($c === '/' && $next === '/') {
                while ($i < $length && $text[$i] !== "\n") {
                    $i++;
                    $col++;
                }

                continue;
            }

            // block comment
            if ($c === '/' && $next === '*') {
                $i += 2;
                $col += 2;

                while ($i < $length) {
                    if ($text[$i] === '*' &&
                        $i + 1 < $length &&
                        $text[$i + 1] === '/') {
                        $i += 2;
                        $col += 2;
                        break;
                    }

                    if ($text[$i] === "\n") {
                        $line++;
                        $col = 0;
                    } else {
                        $col++;
                    }

                    $i++;
                }

                continue;
            }

            // quoted strings and template literals
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;

                $i++;
                $col++;

                while ($i < $length) {
                    $c = $text[$i];

                    if ($c === '\\') {
                        $i++;
                        $col++;

                        if ($i < $length) {
                            if ($text[$i] === "\n") {
                                $line++;
                                $col = 0;
                            } else {
                                $col++;
                            }
                            $i++;
                        }

                        continue;
                    }

                    if ($c === $quote) {
                        $i++;
                        $col++;
                        break;
                    }

                    if ($c === "\n") {
                        $line++;
                        $col = 0;
                    } else {
                        $col++;
                    }

                    $i++;
                }

                continue;
            }

            // JavaScript identifier: $, _, letters, and Unicode-free
            // ASCII alphanumeric characters.
            if (preg_match('/[a-z_$]/i', $c)) {
                $start = $i;
                $startLine = $line;
                $startCol = $col;

                while ($i < $length &&
                        preg_match('/[a-z0-9_$]/i', $text[$i])) {
                    $i++;
                    $col++;
                }

                $tokens[] = [
                    'token' => substr($text, $start, $i - $start),
                    'line' => $startLine,
                    'column' => $startCol,
                ];

                continue;
            }

            if ($c === "\n") {
                $line++;
                $col = 0;
            } else {
                $col++;
            }

            $i++;
        }

        return $tokens;
    }

    protected function emitMap(string $target): void {
        $response = $this->requestContext->getResponse();
        $response->addHeader("Content-Type", "application/json");

        // for HEAD requests, there is nothing more to do
        if ($this->requestContext->getRequest()->getMethod() == "HEAD")
            return;

        // get (possibly decorated) resource basename
        $uri = $this->requestContext->getRequest()->getUri()->getPath();
        $i = strrpos($uri, ".");
        $base = ($i !== false) ? substr($uri, 0, $i) : $uri;

        $source = file_get_contents($target);

        // generate the destination (minified) contents...
        // this must be the same algorithm used in minifyJS
        $minified = JSMIN::minify($source);

        $sourceTokens = $this->jsIdentifiers($source);
        $generatedTokens = $this->jsIdentifiers($minified);

        $map = new SourceMap();
        $map->file = "{$base}.js";
        $sourceIndex = 0;
        $sourceCount = count($sourceTokens);

        foreach ($generatedTokens as $generated) {
            $token = $generated['token'];

            // find the next occurrence of this identifier in the source
            while ($sourceIndex < $sourceCount &&
                    $sourceTokens[$sourceIndex]['token'] !== $token) {
                $sourceIndex++;
            }

            if ($sourceIndex >= $sourceCount) {
                // should never get here...
                // it means we reached eof on the source
                // without finding the token
                break;
            }

            $original = $sourceTokens[$sourceIndex++];

            $map->addPosition([
                'generated' => [
                    'line' => $generated['line'],
                    'column' => $generated['column'],
                ],
                'source' => [
                    'fileName' => "{$base}.src.js",
                    'line' => $original['line'],
                    'column' => $original['column'],
                ],
            ]);
        }

        // generate the source map JSON
        ob_start();
        $map->save('php://output', 0);
        $response->setContent(ob_get_contents());
        ob_end_clean();
    }

    protected function emitSource(string $target): void {
        $response = $this->requestContext->getResponse();
        $response->addHeader("Content-Type", $this->type === "xslt"
            ? "application/xslt+xml"
            : "application/javascript"
        );

        // for HEAD requests, there is nothing more to do
        if ($this->requestContext->getRequest()->getMethod() == "HEAD")
            return;

        $response->setContent(file_get_contents($target));
    }
}
