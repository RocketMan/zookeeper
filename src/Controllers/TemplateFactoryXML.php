<?php
/**
 * Zookeeper Online
 *
 * @author Jim Mason <jmason@ibinx.com>
 * @copyright Copyright (C) 1997-2025 Jim Mason <jmason@ibinx.com>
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

namespace ZK\Controllers;

use ZK\Engine\RequestContext;
use ZK\Engine\TemplateFactory;
use ZK\Engine\TemplateFactoryContext;
use ZK\Engine\Zookeeper;

class TemplateFactoryXML extends TemplateFactory {
    /**
     * @param string $default default escaper (optional; default 'xml')
     */
    public function __construct(
        RequestContext $requestContext,
        TemplateFactoryContext $context,
        string $default = 'xml',
    ) {
        parent::__construct(__DIR__ . '/templates', $context);

        // setup an xml escaper
        $escaper = $this->twig->getExtension(\Twig\Extension\EscaperExtension::class);
        $escaper->setEscaper('xml', function($env, $str) {
            // remove characters prohibited by XML 1.0
            $str = preg_replace(
                '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{FFFE}\x{FFFF}]/u',
                '',
                $str ?? ''
            );

            // escape XML special characters
            return strtr($str, [
                '&'  => '&amp;',
                '"'  => '&quot;',
                "'"  => '&apos;',
                '<'  => '&lt;',
                '>'  => '&gt;',
                '`'  => '&#x60;',
            ]);
        });
        $escaper->setDefaultStrategy($default);

        $this->app->baseUrl = $requestContext->getRequest()->getBaseUrl();
        $this->app->UA = Zookeeper::UA;
    }
}
