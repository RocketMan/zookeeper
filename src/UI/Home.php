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

use ZK\Engine\Config;
use ZK\Engine\Formatter;
use ZK\Engine\RequestContext;
use ZK\Persistence\ChartStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\PlaylistEntry;
use ZK\Persistence\PlaylistStore;

class Home extends MenuItem {
    private const DEFAULT_COUNT = 12;

    private static $actions = [
        [ "", "emitHome" ],
        [ "recent", "recentSpins" ],
        [ "times", "getTimes" ],
    ];

    public function __construct(
        protected Formatter $formatter,
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
        protected Config $config,
        protected PlaylistStore $playlistDBO,
        protected ChartStore $chartDBO,
        protected LibraryStore $libraryDBO,
    ) {
        parent::__construct($requestContext, $templateFactory);
    }

    public function processLocal($action, $subaction) {
        return $this->dispatchAction($subaction, self::$actions);
    }

    public function recentSpins() {
        $plays = $this->playlistDBO->getPlaysBefore($this->requestContext->getRequest()->getRequestParam("before"), $this->requestContext->getRequest()->getRequestParam("count", self::DEFAULT_COUNT));
        $this->requestContext->getResponse()->setContent(json_encode($plays));
    }

    protected function makeDatePicker() {
        $dates = array_map(function($i) {
            return (new \DateTime())->modify("-$i days");
        }, range(0, 6));

        $this->addVar("dates", $dates);
    }

    protected function makeTimePicker($date=null) {
        $now = new \DateTime();
        if(!$date || $now->format("Y-m-d") == $date) {
            // today
            $hour = (int)$now->format("H");
            $initial = -1;
        } else
            $initial = $hour = 23;

        $hours = array_filter(range(1, $hour), function($i) {
            return $i % 3 === 0;
        });

        $hours[] = $initial;

        $this->addVar("times", array_reverse($hours));
    }

    public function getTimes() {
        $this->setTemplate('onnow.html');
        $this->makeTimePicker($this->requestContext->getRequest()->getRequestParam("date"));
        $this->requestContext->getResponse()->setContent(json_encode([ "times" => $this->render('time') ]));
    }

    public function emitHome() {
        $this->setTemplate("onnow.html");
        $this->emitWhatsOnNow();
        if(($config = $this->config->get('discogs')) &&
                ($config['apikey'] || $config['client_id']) &&
                $this->config->get('push_enabled', true))
            $this->emitRecentlyPlayed();
        else
            $this->emitTopPlays();
    }

    private function emitRecentlyPlayed() {
        $this->addVar('discogs', true);
        $this->makeDatePicker();
        $this->makeTimePicker();

        $plays = $this->playlistDBO->getPlaysBefore(null, self::DEFAULT_COUNT);
        $this->addVar('plays', $plays);
    }

    private function emitTopPlays($numweeks=1, $limit=10) {
       // Determine last chart date
       $weeks = $this->chartDBO->getChartDates(1);
       if($weeks && ($lastWeek = $weeks->fetch()))
          list($y,$m,$d) = explode("-", $lastWeek["week"]);
    
       if(! isset($y) || !$y)
          return;    // No charts!  bail.

       $topPlays = [];
       if(!$numweeks || $numweeks == 1)
          $this->chartDBO->getChart($topPlays, "", $lastWeek["week"], $limit);
       else {
          // Determine start chart date that will yield $numweeks worth of charts
          $startDate = date("Y-m-d", mktime(0,0,0,
                                          $m,
                                          $d-(($numweeks-1)*7),
                                          $y));
    
          $this->chartDBO->getChart($topPlays, $startDate, "", $limit);
       }
    
       $this->libraryDBO->markAlbumsReviewed($topPlays);
       if(sizeof($topPlays)) {
          $formatEndDate = date("l, j F Y", mktime(0,0,0,$m,$d,$y));
          for($i=0; $i < sizeof($topPlays); $i++) {
             $topPlays[$i]['index'] = $i + 1;

             // Setup artist correctly for collections & swap names if from library
             $artist = $topPlays[$i]['artist'];
             if (preg_match("/^COLL$/i", $artist))
                 $artist = "Various Artists";
             else if ($topPlays[$i]['tag'])
                 $artist = PlaylistEntry::swapNames($artist);
             $topPlays[$i]['artist'] = $artist;
          }

          $this->addVar('topplays', $topPlays);
          $this->addVar('numweeks', $numweeks);
          $this->addVar('limit', $limit);
          $this->addVar('enddate', $formatEndDate);
       }
    }
    
    private function emitWhatsOnNow() {
        $tz = date("T");
        $this->addVar('tz', $tz);
        $record = $this->playlistDBO->getWhatsOnNow();
        if($record && ($row = $record->fetch())) {
            $row['showtime'] = $this->formatter->makeShowTime($row);
            $this->addVar('onnow', $row);
        }

        if($this->config->get('push_enabled', true)) {
            $push = preg_replace("/^(http)/", "ws", $this->requestContext->getRequest()->getBaseUrl()) . "push/onair";
            $this->addVar('push', $push);
        }
    }
}
