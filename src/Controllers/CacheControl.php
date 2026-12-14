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

namespace ZK\Controllers;

use DI\FactoryInterface;

use ZK\Engine\Config;
use ZK\Engine\RequestContext;
use ZK\Engine\Response;
use ZK\Engine\TemplateFactory;
use ZK\UI\TemplateFactoryUI;

class CacheControl implements Controller {
    protected const TEMPLATE_ROOTS = [
        'UI/templates' => 'templateFactoryUI',
        'Controllers/templates' => 'templateFactoryXML',
    ];
    protected const VALID_EXTENSIONS = ['html', 'xml'];

    protected $dirs = 0;
    protected $files = 0;
    protected $verbose = false;
    protected $base = '';
    protected $stale = 0;
    protected $fresh = 0;
    protected $uncached = 0;
    protected $content = '';

    /**
     * recursively remove contents of specified directory
     *
     * @param $dir path to target directory
     * @param $self true to remove $dir itself (optional, default false)
     *
     * increments $this->dirs and $this->files counters with
     * number of removed directories and files, respectively.
     */
    protected function rmdir($dir, $self = false) {
        if(!is_dir($dir))
            return;

        foreach(new \DirectoryIterator($dir) as $file) {
            if($file->isFile() && unlink($file->getPathname()))
                $this->files++;
            else if($file->isDir() && !$file->isDot())
                $this->rmdir($file->getPathname(), true);
        }

        if($self && \rmdir($dir))
            $this->dirs++;
    }

    /**
     * recursively visit templates in the specified directory
     *
     * @param $dir path to target template directory
     * @param $visitor function to invoke for each visited template
     * @param $offset start of template name in file path (optional)
     */
    protected function visitTemplateDir($dir, $visitor, $offset = null) {
        if(!is_dir($dir) || !($visitor instanceof \Closure))
            return;

        $offset ??= strlen($dir) + 1;

        foreach(new \DirectoryIterator($dir) as $file) {
            if($file->isFile() &&
                    in_array($file->getExtension(), self::VALID_EXTENSIONS)) {
                $template = substr($file->getPathname(), $offset);
                $visitor($template);
            } else if($file->isDir() && !$file->isDot())
                $this->visitTemplateDir($file->getPathname(), $visitor, $offset);
        }
    }

    /**
     * warm up the cache for the specified template directory
     *
     * @param $dir target template directory
     * @param $factory TemplateFactory for target templates
     */
    protected function warmCache($dir, $factory) {
        $this->content .= "warming $dir:\n";
        $path = $this->base . $dir;
        $this->rmdir($path . "/.cache");
        $this->dirs = $this->files = 0;
        $this->visitTemplateDir($path . "/default", function($template) use($factory) {
            if($this->verbose)
                $this->content .= "  INFO loading $template\n";
            $factory->load($template);
            $this->files++;
        });
        $this->content .= "  {$this->files} templates loaded\n";
    }

    /**
     * check the cache for the specified template directory
     *
     * @param $dir target template directory
     */
    protected function checkCache($dir) {
        $this->content .= "checking $dir:\n";
        $this->stale = $this->fresh = $this->uncached = 0;
        $path = $this->base . $dir;
        $factory = $this->container->make(TemplateFactory::class, [
            'templateRoot' => $path,
        ]);
        $this->visitTemplateDir($path . "/default", function($template) use($factory) {
            $stale = $factory->isCacheStale($template);
            if($stale) {
                $this->stale++;
                if($this->verbose)
                    $this->content .= "  STALE $template\n";
            } else
                $stale === null ? $this->uncached++ : $this->fresh++;
        });
        $this->content .= "  {$this->stale} stale, {$this->fresh} fresh, {$this->uncached} uncached templates\n";
    }

    public function __construct(
        protected Config $config,
        protected FactoryInterface $container,
        protected RequestContext $requestContext,
        protected TemplateFactoryXML $templateFactoryXML,
        protected TemplateFactoryUI $templateFactoryUI,
    ) {}

    public function processRequest() {
        if(!$this->requestContext->getRequest()->isCli()) {
            $this->requestContext->getResponse()->setStatusCode(400);
            return;
        }

        try {
            if(!$this->config->get('template_cache_enabled')) {
                $this->content .= "Template cache is disabled.  No change.\n";
                return;
            }

            $this->verbose = $this->requestContext->getRequest()->getRequestParam("verbose", false);
            $this->base = dirname(__DIR__) . '/';

            switch($this->requestContext->getRequest()->getRequestParam("action", "")) {
            case "clean":
            case "clear":
                foreach(self::TEMPLATE_ROOTS as $root => $factory)
                    $this->rmdir($this->base . $root . "/.cache");
                $this->content .= "removed {$this->files} files in {$this->dirs} directories\n";
                break;
            case "check":
                foreach(self::TEMPLATE_ROOTS as $root => $factory)
                    $this->checkCache($root);
                break;
            case "warmup":
                foreach(self::TEMPLATE_ROOTS as $root => $factory)
                    $this->warmCache($root, $this->$factory);
                break;
            default:
                $this->content .= "Usage: zk cache:{check|clear|warmup} [verbose=1]\n";
                break;
            }
        } finally {
            $this->requestContext->getResponse()->setContent($this->content);
        }
    }
}
