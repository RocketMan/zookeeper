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

namespace ZK\UI;

use ZK\Controllers\CommandTarget;
use ZK\Engine\RequestContext;

abstract class MenuItem extends CommandTarget {
    protected array $subactions = [];
    protected $title;
    protected $template;
    protected $templateVars = [];
    protected $extra;
    protected $tertiary;

    public function getTitle() { return $this->title; }
    public function getTemplate() { return $this->template; }
    public function getTemplateVars() { return $this->templateVars; }
    public function getExtra() { return $this->extra; }
    public function getTertiary() { return $this->tertiary; }

    public function __construct(
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
    ) {}

    private function detachReference(mixed &$property): void {
        $value = $property;
        $property = &$value;
        unset($value);
    }

    public function __clone() {
        $this->detachReference($this->title);
        $this->detachReference($this->template);
        $this->detachReference($this->templateVars);
        $this->detachReference($this->extra);
        $this->detachReference($this->tertiary);
    }

    protected function setTemplate($template) {
        $this->template = $template;
    }

    protected function addVar($key, $value) {
        $this->templateVars[$key] = $value;
    }

    public function withContextFrom(self $obj): static {
        $copy = clone $this;

        $copy->title = &$obj->title;
        $copy->template = &$obj->template;
        $copy->templateVars = &$obj->templateVars;
        $copy->extra = &$obj->extra;
        $copy->tertiary = &$obj->tertiary;

        return $copy;
    }

    public function withSubactions(array $subactions): static {
        $copy = clone $this;
        $copy->subactions = $subactions;
        return $copy;
    }

    public function getSubactions($action): array { return $this->subactions; }

    public function composeSubmenu($action, $subaction) {
        $result = [];
        $active = false;
        $subactions = $this->getSubactions($action);
        foreach($subactions as $item) {
            $entry = new MenuEntry($item);
            if($entry->label && $this->requestContext->getSession()->isAuth($entry->access)) {
                $subactionLen = strlen($entry->action);
                $selected = $subactionLen ?
                    substr($subaction, 0, $subactionLen) == $entry->action :
                    $subaction == $entry->action;
                $active |= $selected;
                $result[] = [ 'subaction' => $entry->action,
                              'label' => $entry->label,
                              'selected' => $selected ];
            }
        }

        if(!$active && count($result))
            $result[0]['selected'] = true;

        return $result;
    }

    public function dispatchSubaction($action, $subaction, $extra=0) {
        if(substr($subaction, -1) == "_") {
            $this->requestContext->getResponse()->setContent(json_encode($this->composeSubmenu($action, substr($subaction, 0, -1))));
            return;
        }

        $this->extra = $extra;

        // Dispatch the selected subaction
        $subactions = $this->getSubactions($action);
        $processed = 0;
        $deferred = null;
        foreach($subactions as $item) {
            $entry = new MenuEntry($item);
            $subactionLen = strlen($entry->action);
            $selected = $subactionLen ?
                substr($subaction, 0, $subactionLen) == $entry->action :
                $subaction == $entry->action;
            if($selected && $this->requestContext->getSession()->isAuth($entry->access)) {
                if($subaction == $entry->action) {
                    $this->{$entry->implementation}();
                    $processed = 1;
                    break;
                }

                // stem matched; this will become the default, provided
                // no other entry matches exactly
                $deferred = $entry;
            }
        }
    
        // If no subaction was dispatched, default to the first one
        if(!$processed) {
            $entry = $deferred ?? new MenuEntry($subactions[0]);
            $this->{$entry->implementation}();
        }
    }

    public function render($block = null) {
        $template = $this->templateFactory->load($this->getTemplate());
        return $block ?
            $template->renderBlock($block, $this->getTemplateVars()) :
            $template->render($this->getTemplateVars());
    }
}
