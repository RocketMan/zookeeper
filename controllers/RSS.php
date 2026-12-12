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

use ZK\Engine\Engine;
use ZK\Engine\RequestContext;
use ZK\Persistence\ArtworkStore;
use ZK\Persistence\ChartStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\ReviewStore;
use ZK\Persistence\PlaylistEntry;

class RSS extends CommandTarget implements Controller {
    private static $actions = [
        [ "", "emitError" ],
        [ "reviews", "recentReviews" ],
        [ "charts", "recentCharts" ],
        [ "adds", "recentAdds" ],
    ];

    private $params = [];

    public function __construct(
        protected TemplateFactoryXML $templateFactory,
        protected RequestContext $requestContext,
        protected ArtworkStore $imageDBO,
        protected ChartStore $chartDBO,
        protected ReviewStore $reviewDBO,
    ) {}

    public function processRequest() {
        $request = $this->requestContext->getRequest();
        $response = $this->requestContext->getResponse();
        $feed = $request->getRequestParam('feed', '');

        // major browsers are deprecating xslt support from 2026;
        // provide browsers with html content in lieu of xml+xslt
        if ($request->getClientMediaType() == "text/html") {
            $this->params['feed'] = $feed;
            $this->params['uri'] = $request->getUri();
            $template = $this->templateFactory->load('feed-reader.html');

            $response->addHeader("Content-type", "text/html; charset=UTF-8");
            $response->setContent($template->render($this->params));
            return;
        }

        $template = $this->templateFactory->load('rss.xml');
        $this->params['feeds'] = [];

        $this->processLocal($feed, null);

        $response->addHeader("Content-type", "text/xml; charset=UTF-8");
        $response->setContent($template->render($this->params));
    }

    public function processLocal($action, $subaction) {
        $this->dispatchAction($action, self::$actions);
    }

    public function composeChartRSS($endDate, $limit="", $category="") {
        $chart = [];
        $this->chartDBO->getChart($chart, "", $endDate, $limit, $category);
        return $chart;
    }
    
    public function recentCharts() {
        $top = $this->requestContext->getRequest()->getRequestParam('top', 30);
        $weeks = $this->requestContext->getRequest()->getRequestParam('weeks', 10);

        $this->params['limit'] = $top;
        $this->params['dateSpec'] = $this->requestContext->getRequest()->isUsLocale() ? 'l, F j, Y' : 'l, j F Y';
        $this->params['MEDIA'] = LibraryStore::MEDIA;
        $this->params['entry'] = new PlaylistEntry();
        $weeks = $this->chartDBO->getChartDates($weeks)->asArray();
        $charts = array_map(function($week) use ($top) {
            return [
                'endDate' => $week['week'],
                'albums' => $this->composeChartRSS($week['week'], $top)
            ];
        }, $weeks);
        $this->params['charts'] = $charts;
        $this->params['feeds'][] = 'charts';
    }
    
    public function recentReviews() {
        $dateSpec = $this->requestContext->getRequest()->isUsLocale() ? 'F j, Y' : 'j F Y';
        $this->params['dateSpec'] = $dateSpec;
        $this->params['GENRES'] = LibraryStore::GENRES;
        $this->params['feeds'][] = 'reviews';

        $limit = $this->requestContext->getRequest()->getRequestParam('limit', 50);
        $results = $this->reviewDBO->getRecentReviews('', 0, $limit, 0, 1);
        // coalesce albums into one array for artwork injection
        // use foreach, as reference passing does not work with array_map
        $albums = [];
        foreach($results as &$review)
            $albums[] = &$review["album"];
        $this->imageDBO->injectAlbumArt($albums, $this->requestContext->getRequest()->getBaseUrl());
        foreach($results as &$row) {
            $row['body'] = $row['review'];
            $row['tracks'] = '';
            if(preg_match('/(.+?)(?=(\r?\n)[\p{P}\p{S}\s]*\d+[\p{P}\p{S}\d]*\s)/su',
                    $row['review'], $matches) && $matches[1]) {
                $row['tracks'] = trim(mb_substr($row['review'], mb_strlen($matches[1])));
                $row['body'] = $matches[1];
            }
        }

        $this->params['GENRES'] = LibraryStore::GENRES;
        $this->params['reviews'] = $results;
    }
    
    public function composeAddRSS($addDate, $cats) {
        $albums = [];
        $results = $this->chartDBO->getAdd($addDate);
        if($results) {
            while($row = $results->fetch()) {
                // Categories
                $acats = explode(",", $row["afile_category"]);
                $codes = implode("", array_map(function($cat) use ($cats) {
                    return $cat ? $cats[$cat - 1]["code"] : "";
                }, $acats));
    
                if($codes == "")
                    $codes = "G";

                $row['codes'] = $codes;
                $albums[] = $row;
            }
        }
        return $albums;
    }
    
    public function recentAdds() {
        $weeks = $this->requestContext->getRequest()->getRequestParam('weeks', 4);

        $this->params['dateSpec'] = $this->requestContext->getRequest()->isUsLocale() ? 'l, F j, Y' : 'l, j F Y';
        $this->params['MEDIA'] = LibraryStore::MEDIA;
        $weeks = $this->chartDBO->getAddDates($weeks)->asArray();
        $cats = $this->chartDBO->getCategories();
        $adds = array_map(function($week) use ($cats) {
            return [
                'addDate' => $week["adddate"],
                'albums' => $this->composeAddRSS($week["adddate"], $cats)
            ];
        }, $weeks);
        $this->params['adds'] = $adds;
        $this->params['feeds'][] = 'adds';
    }
    
    public function emitError() {
        $this->params['feeds'][] = 'invalid';
    }
}
