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

namespace ZK\UI;

use ZK\Engine\Config;
use ZK\Engine\RequestContext;
use ZK\Persistence\ArtworkStore;
use ZK\Persistence\ChartStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\PlaylistStore;
use ZK\Persistence\ReviewStore;

use ZK\UI\UICommon as UI;

class Search extends MenuItem {
    const HASHTAG_PALETTE_SIZE = 5;  // css colours palette-0..palette-(n-1)

    private static $legacySearchActions = [
        [ "", "searchForm" ],
        [ "byAlbumKey", "searchByAlbumKey" ],
    ];

    private static $typeFromLegacy = [
        "byAlbum" => "albums",
        "byArtist" => "artist",
        "byTrack" => "tracks",
        "byLabel" => "labels",
        "byLabelKey" => "albumsByPubkey",
        "byHashtag" => "hashtags"
    ];

    public $searchText;

    public $searchType;

    public function __construct(
        protected Config $config,
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
        protected LibraryStore $libraryDBO,
        protected ArtworkStore $imageDBO,
        protected ChartStore $chartDBO,
        protected PlaylistStore $playlistDBO,
        protected ReviewStore $reviewDBO,
    ) {
        parent::__construct($requestContext, $templateFactory);
    }

    public function processLocal($action, $subaction) {
        $text = $this->requestContext->getRequest()->getRequestParam('n');
        if($text !== null)
            $this->searchText = stripslashes($text);

        $this->searchType = $this->requestContext->getRequest()->getRequestParam('s', '');
        $this->dispatchAction($this->searchType, self::$legacySearchActions);
    }

    public function searchByAlbumKey($key = null) {
        $tag = $key ?? $this->searchText;

        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);

        $this->setTemplate("album/view.html");

        if(!count($albums)) {
            $this->addVar("album", null);
            return;
        }

        $this->addVar("album", $albums[0]);
        $this->addVar("GENRES", LibraryStore::GENRES);
        $this->addVar("MEDIA", LibraryStore::MEDIA);
        $this->addVar("DATE_FORMAT_FULL", $this->requestContext->getRequest()->isUsLocale() ? 'M d, Y' : 'd M Y');
        $this->addVar("DATE_FORMAT_SHORT", $this->requestContext->getRequest()->isUsLocale() ? 'M j' : 'j M');

        // album art
        $image = $this->imageDBO->getAlbumArt($tag);
        if($image && ($uuid = $image["image_uuid"])) {
            $this->addVar("image_url", $this->imageDBO->getCachePath($uuid));
            $this->addVar("info_url", $image["info_url"]);
        }

        // report missing
        if($loggedIn = $this->requestContext->getSession()->isAuth("u")) {
            $urls = $this->config->get('urls');
            if(array_key_exists('report_missing', $urls)) {
                $url = str_replace('%USERNAME%', UI::URLify($this->requestContext->getSession()->getDN()), $urls['report_missing']);
                $url = str_replace('%ALBUMTAG%', $tag, $url);
                $this->addVar("report_missing_url", $url);
            }
        }

        // currents
        $rows = $this->chartDBO->getAlbumByTag($tag);
        $accepted = [];
        foreach($rows as &$row) {
            // suppress overlapping charting periods
            // n^2 complexity, but n will generally be 0,
            // as multiple charting periods are rare
            foreach($accepted as $accept) {
                if($row["adddate"] >= $accept["adddate"] && $row["adddate"] <= $accept["pulldate"] ||
                        $row["pulldate"] >= $accept["adddate"] && $row["pulldate"] <= $accept["pulldate"] ||
                        $row["adddate"] <= $accept["adddate"] && $row["pulldate"] >= $accept["pulldate"]) {
                    continue 2;
                }
            }
            $plays = $this->chartDBO->getAlbumPlays($tag, $row["adddate"], $row["pulldate"], 8)->asArray();
            $row['spins'] = $plays;
            $accepted[] = $row;
        }
        $this->addVar("currents", $accepted);
        $this->addVar("CATMAP", $this->chartDBO->getCategories());

        // recent airplay
        $plays = $this->playlistDBO->getLastPlays($tag, 6);
        $this->addVar("recent", $plays);

        // reviews
        $reviews = $this->reviewDBO->getReviews($tag, 1, "", $loggedIn);
        $this->addVar("reviews", $reviews);

        // hashtags
        $hashtags = array_reduce(array_reverse($reviews), function($carry, $review) {
            return !$review['private'] && preg_match_all('/#\pL\w*/u', $review['review'], $matches) ?
                array_merge($carry, $matches[0]) : $carry;
        }, []);
        $normalized = array_unique(array_map('strtolower', $hashtags));
        $hashtags = array_intersect_key($hashtags, $normalized);
        $index = array_map(function($tag) {
            return hexdec(hash('crc32', $tag)) % self::HASHTAG_PALETTE_SIZE;
        }, $normalized);
        $this->addVar("hashtags", array_map(function($hash, $index) {
            return [ 'name' => $hash, 'index' => $index ];
        }, $hashtags, $index));

        // tracks
        $tracks = $this->libraryDBO->search($albums[0]['iscoll'] ? LibraryStore::COLL_KEY : LibraryStore::TRACK_KEY, 0, 200, $tag);

        $isAuth = $this->requestContext->getSession()->isAuth('u');
        $internalLinks = $this->config->get('internal_links');
        $enableExternalLinks = $this->config->get('external_links_enabled');
        foreach($tracks as &$track) {
            if($track["duration"])
                $track["duration"] = preg_replace("/^0(0:0?)?/", "", $track["duration"]);

            $url = $track["url"];

            // if external links are enabled, suppress internal URLs for
            // non-authenticated users; otherwise, suppress all but internal
            // URLs for authenticated users
            if($url && ($enableExternalLinks ?
                    $internalLinks && preg_match($internalLinks, $url) && !$isAuth :
                    !$internalLinks || !preg_match($internalLinks, $url) || !$isAuth))
                $url = '';

            $track["url"] = $url;
        }
        $this->addVar("tracks", $tracks);
    }

    public function searchForm() {
        $this->setTemplate("search.library.html");
        $this->addVar('search', $this);
        $this->addVar('type', self::$typeFromLegacy[$this->searchType] ?? "all");
        $this->addVar('welcome', empty($this->searchType));
    }
}
