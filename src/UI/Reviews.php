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
use ZK\Engine\Zookeeper;
use ZK\Persistence\ArtworkStore;
use ZK\Persistence\DJStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\ReviewStore;
use ZK\Persistence\UserStore;

use ZK\UI\UICommon as UI;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Psr\Log\LoggerInterface;

use JSMin\JSMin;

class Reviews extends MenuItem {
    const PLAIN_TEXT_WRAP_LEN = 75;

    const SLACK_BASE = "https://slack.com/api/";

    private static $actions = [
        [ "viewRecent", "viewRecentDispatch" ],
        [ "viewRecentReview", "viewReview" ],
        [ "searchReviewView", "viewReview" ],
        [ "searchReviewEdit", "editReview" ],
    ];

    private $subaction;

    /**
     * LibraryStore::GENRES exclusive collection prefix, if any
     */
    private static function getGenres(): array {
        return array_map(function($genre) {
            return array_reverse(explode(" - ", $genre))[0];
        }, LibraryStore::GENRES);
    }

    public function __construct(
        protected Config $config,
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
        protected Home $home,
        protected Search $search,
        protected ReviewStore $reviewDBO,
        protected DJStore $djDBO,
        protected UserStore $userDBO,
        protected LibraryStore $libraryDBO,
        protected LoggerInterface $logger,
        protected ArtworkStore $imageDBO,
    ) {
        parent::__construct($requestContext, $templateFactory);
    }

    public function processLocal($action, $subaction) {
        $this->subaction = $subaction;
        $this->dispatchAction($action, self::$actions);
    }

    public function viewRecentDispatch() {
        $this->dispatchSubaction('', $this->subaction);
    }

    public function emitViewDJMain() {
        $viewAll = $this->subaction == "viewDJAll";
        $isAuthorized = $this->requestContext->getSession()->isAuth('u');

        // Run the query
        $records = $this->reviewDBO->getActiveReviewers($viewAll, $isAuthorized);
        $dj = [];
        while($records && ($row = $records->fetch())) {
            $row["sort"] = preg_match("/^(the|dj)\s+(.+)/i", $row[1], $matches) ? $matches[2] : $row[1];
            // sort symbols beyond Z with the numerics and other special chars
            $row["cur"] = UI::deLatin1ify(mb_strtoupper(mb_substr($row["sort"], 0, 1)));
            if($row["cur"] > "Z") {
                $row["sort"] = "@".$row["sort"];
                $row["cur"] = "@";
            }

            $dj[] = $row;
        }

        if(count($dj))
            usort($dj, function($a, $b) {
                return strcasecmp($a["sort"], $b["sort"]);
            });

        $this->setTemplate("selectdj.html");
        $this->addVar("djs", $dj);
    }

    public function reviewsByDJ() {
        $seq = $this->requestContext->getRequest()->getRequestParam("seq", "");
        $viewuser = $this->requestContext->getRequest()->getRequestParam("viewuser");
        if($seq == "selUser" && $viewuser) {
            $airname = null;
            if(is_numeric($viewuser)) {
                $results = $this->djDBO->getAirnames(0, $viewuser);
                if($results) {
                    $row = $results->fetch();
                    $airname = $row['airname'];
                }
            } else {
                $row = $this->userDBO->getUser($viewuser);
                if($row)
                    $airname = $row['realname'];
            }

            if($airname) {
                $this->addVar("airname", $airname);
                $this->addVar("key", $viewuser);
                $this->tertiary = $airname;
                $this->setTemplate("review/search.html");
                return;
            }
        }

        $this->emitViewDJMain();
    }

    public function viewTrending() {
        $this->addVar("trending", $this->getTrendingData());
        $this->setTemplate("review/trending.html");
    }

    public function getTrendingData() {
        $limit = 50;
        $scale = $limit / 5;
        $trending = $this->reviewDBO->getTrending($limit);
        $data = array_map(function($entry) use(&$limit, $scale) {
            return [
                'text' => $entry['hashtag'],
                'weight' => $entry['freq'] * $scale + floor($limit-- / 10),
                'link' => '?action=search&s=byHashtag&n=' . urlencode($entry['hashtag'])
            ];
        }, $trending);

        return $data;
    }

    public function viewReviewShelf() {
        $albums = $this->reviewDBO->getReviewShelf();
        $this->libraryDBO->markAlbumsPlayable($albums);
        $this->addVar('GENRES', self::getGenres());
        $this->addVar('albums', $albums);
        $this->setTemplate("review/shelf.html");
    }

    public function updateReviewShelf() {
        $op = $this->requestContext->getRequest()->getRequestParam("op", false);
        $tag = $this->requestContext->getRequest()->getRequestParam("tag", false);
        if(!$op || !$tag) {
            http_response_code(400); // bad request
            return;
        }

        switch($op) {
        case 'claim':
            $this->reviewDBO->updateReviewShelf($tag, $this->requestContext->getSession()->getUser());
            break;
        case 'release':
            // fall through...
        case 'dtm':
            $this->reviewDBO->updateReviewShelf($tag, null);
            break;
        }

        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);
        $this->libraryDBO->markAlbumsPlayable($albums);
        $album = $albums[0];

        if($album['bin']) {
            $user = $this->libraryDBO->search(LibraryStore::PASSWD_NAME, 0, 1, $album['bin']);
            if(count($user))
                $album['realname'] = $user[0]['realname'];
        }

        $this->claimReview($tag, $op);

        $this->addVar('GENRES', self::getGenres());
        $this->addVar('album', $album);
        $this->setTemplate("review/shelf.html");
        $html = $this->render('album');

        $this->requestContext->getResponse()->getContent(json_encode(['html' => $html]));
    }

    public function viewRecentReviews() {
        $isAuthorized = $this->requestContext->getSession()->isAuth('u');
        $author = $isAuthorized && $this->requestContext->getRequest()->getQueryParam('dj', '') == 'Me' ? $this->requestContext->getSession()->getUser() : '';

        $this->setTemplate("review/recent.html");
        $this->extra = "<span class='sub'><b>Reviews Feed:</b></span> <a type='application/rss+xml' href='zkrss.php?feed=reviews&amp;fmt=1'><img src='img/rss.png' alt='rss'></a>";
        $this->addVar("GENRES", self::getGenres());

        $results = $this->reviewDBO->getRecentReviews($author, 0, 200, $isAuthorized, 1);

        // coalesce albums into one array for artwork injection
        // use foreach, as reference passing does not work with array_map
        $albums = [];
        foreach($results as &$review)
            $albums[] = &$review["album"];
        $this->imageDBO->injectAlbumArt($albums);
        foreach($results as &$row) {
            $row['body'] = $row['review'];
            $row['tracks'] = '';
            if(preg_match('/(.+?)(?=(\r?\n)[\p{P}\p{S}\s]*\d+[\p{P}\p{S}\d]*\s)/su',
                    $row['review'], $matches) && $matches[1]) {
                $row['tracks'] = trim(mb_substr($row['review'], mb_strlen($matches[1])));
                $row['body'] = $matches[1];
            }

            // hashtags
            if(!$row['private'] &&
                    preg_match_all('/#\pL\w*/u', $row['review'], $matches)) {
                $hashtags = $matches[0];
                $normalized = array_unique(array_map('strtolower', $hashtags));
                $hashtags = array_intersect_key($hashtags, $normalized);
                $index = array_map(function($tag) {
                    return hexdec(hash('crc32', $tag)) % Search::HASHTAG_PALETTE_SIZE;
                }, $normalized);

                $row['hashtags'] = array_map(function($hash, $index) {
                    return [ 'name' => $hash, 'index' => $index ];
                }, $hashtags, $index);
            }
        }

        $this->addVar("reviews", $results);
    }

    public function viewReview() {
        $this->search->withContextFrom($this)->searchByAlbumKey($this->requestContext->getRequest()->getRequestParam("tag", 0));
    }
    
    private function claimReview($tag, $op) {
        // nothing to do if Slack is not configured
        $config = $this->config->get('slack');
        if($op == 'dtm' ||
                !$config || !($token = $config['token']) ||
                !($channel = $config['review_channel'])) {
            return;
        }

        // find the album
        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);
        if(!count($albums))
            return;

        $artist = $albums[0]["iscoll"] ? "Various Artists" : $albums[0]["artist"];
        $album = $albums[0]["album"];

        $user = $this->libraryDBO->search(LibraryStore::PASSWD_NAME, 0, 1, $this->requestContext->getSession()->getUser());
        if(!count($user))
            return;

        $reviewer = $user[0]["realname"];
        $unclaim = $op == 'release';
        $action = $unclaim ? "has returned" : "is reviewing";
        $verb = $unclaim ? "returned" : "claimed";

        $base = $this->requestContext->getRequest()->getBaseUrl();
        $title = $this->config->get('station_title');

        // compose the message
        $body = [
            'type' => 'section',
            'text' => [
                'type' => 'mrkdwn',
                'text' => ":headphones: $reviewer $action <$base?s=byAlbumKey&amp;n=$tag&amp;action=search|$artist / $album>"
            ],
        ];

        $client = new Client([
            'base_uri' => self::SLACK_BASE,
            RequestOptions::HEADERS => [
                'User-Agent' => Zookeeper::UA,
                'Authorization' => 'Bearer ' . $token
            ]
        ]);

        try {
            $options = [
                'channel' => $channel,
                'text' => "$reviewer $verb $artist / $album",
                'blocks' => [
                    $body,
                ],
            ];

            $method = 'chat.postMessage';

            $response = $client->post($method, [
                RequestOptions::JSON => $options
            ]);

            // Slack returns success/failure in 'ok' property
            $body = $response->getBody()->getContents();
            $json = json_decode($body);
            if(!$json->ok)
                $this->logger->error($body);
        } catch(\Exception $e) {
            $this->logger->error($e->getMessage());
        }
    }

    private function postReview($tag) {
        // nothing to do if Slack is not configured
        $config = $this->config->get('slack');
        if(!$config || !($token = $config['token']) ||
                !($channel = $config['review_channel'])) {
            return;
        }

        // find the album
        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);
        if(!count($albums))
            return;

        // get the album art, if any
        $imageApi = $this->imageDBO;
        $image = $imageApi->getAlbumArt($tag);
        $albumArt = $image && ($uuid = $image["image_uuid"]) ?
                        $imageApi->getCachePath($uuid) : null;

        // find the review
        $user = $this->requestContext->getSession()->getUser();
        $reviewApi = $this->reviewDBO;
        $reviews = $reviewApi->getReviews($tag, true, $user, true);
        if(!count($reviews))
            return;

        $artist = $albums[0]["iscoll"] ? "Various Artists" : $albums[0]["artist"];
        $album = $albums[0]["album"];

        $reviewer = $reviews[0]["realname"];
        $created = $reviews[0]["created"];
        $review = $reviews[0]["review"];
        $exportid = $reviews[0]["exportid"];

        // append reviewer airname, if any
        if($reviews[0]["airname"] && strncasecmp($reviewer, $reviews[0]["airname"], strlen($reviews[0]["airname"])))
            $reviewer .= " (" . $reviews[0]["airname"] . ")";

        // truncate the review at the track breakout
        if(preg_match('/(.+?)(?=(\r?\n)[\p{P}\p{S}\s]*\d+[\p{P}\p{S}\d]*\s)/su', $review, $matches) && $matches[1])
            $review = $matches[1];

        $base = $this->requestContext->getRequest()->getBaseUrl();
        $title = $this->config->get('station_title');

        // compose the message
        $header = [
            'type' => 'section',
            'text' => [
                'type' => 'mrkdwn',
                'text' => ":headphones: *$artist / $album*\n\n$reviewer\nReviewed " . substr($created, 0, 10),
            ],
        ];

        if($albumArt) {
            $header['accessory'] = [
                'type' => 'image',
                'image_url' => $base . $albumArt,
                'alt_text' => 'album art',
            ];
        }

        $body = [
            'type' => 'section',
            'text' => [
                'type' => 'plain_text',
                'text' => $review,
            ],
        ];

        $footer = [
            'type' => 'section',
            'text' => [
                'type' => 'mrkdwn',
                'text' => "<$base?s=byAlbumKey&amp;n=$tag&amp;action=search|View full review in $title>.",
            ],
        ];

        $client = new Client([
            'base_uri' => self::SLACK_BASE,
            RequestOptions::HEADERS => [
                'User-Agent' => Zookeeper::UA,
                'Authorization' => 'Bearer ' . $token
            ]
        ]);

        try {
            $options = [
                'channel' => $channel,
                'text' => "$artist / $album",
                'blocks' => [
                    $header,
                    $body,
                    $footer,
                ],
            ];

            if($exportid) {
                $options['ts'] = $exportid;
                $method = 'chat.update';
            } else
                $method = 'chat.postMessage';

            $response = $client->post($method, [
                RequestOptions::JSON => $options
            ]);

            // Slack returns success/failure in 'ok' property
            $body = $response->getBody()->getContents();
            $json = json_decode($body);
            if($json->ok) {
                if(!$exportid) {
                    $exportid = $json->ts;
                    $reviewApi->setExportId($tag, $user, $exportid);
                }
            } else
                $this->logger->error($body);
        } catch(\Exception $e) {
            $this->logger->error($e->getMessage());
        }
    }

    private function unpostReview($exportId) {
        // nothing to do if not exported or Slack is not configured
        $config = $this->config->get('slack');
        if(!$exportId || !$config || !($token = $config['token']) ||
                !($channel = $config['review_channel'])) {
            return;
        }

        $client = new Client([
            'base_uri' => self::SLACK_BASE,
            RequestOptions::HEADERS => [
                'User-Agent' => Zookeeper::UA,
                'Authorization' => 'Bearer ' . $token
            ]
        ]);

        try {
            $response = $client->post('chat.delete', [
                RequestOptions::JSON => [
                    'channel' => $channel,
                    'ts' => $exportId
                ]
            ]);

            // Slack returns success/failure in 'ok' property
            $body = $response->getBody()->getContents();
            $json = json_decode($body);
            if(!$json->ok)
                $this->logger->error($body);
        } catch(\Exception $e) {
            $this->logger->error($e->getMessage());
        }
    }

    private function eMailReview($tag) {
        $instance_nobody = $this->config->get('email.nobody');
        $address = $this->config->get('email.reviewlist');

        if(!isset($address)) {
            return;
        }

        $records = $this->reviewDBO->getReviews($tag, false, $this->requestContext->getSession()->getUser(), true);
        if(sizeof($records) && ($row = $records[0])) {
            $name = $row["realname"];
    
            // JM 2018-03-16 for now, force all from nobody
            $email = $instance_nobody;
       
            $from = "$name <$email>";
    
            $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);
            $artist = strcmp(substr($albums[0]["artist"], 0, 8), "[coll]: ")?
                          UI::deLatin1ify($albums[0]["artist"]):"Various Artists";
            $album = UI::deLatin1ify($albums[0]["album"]);
    
            $subject = "Review: $artist / $album";
    
            // Setup the headers
            $headers = "From: $from\r\n";
    
            // Emit the review
            $body = "$artist / $album\r\n";
    
            if(isset($albums[0]["name"])) {
                $labeln = str_replace(" Records", "", $albums[0]["name"]);
                $labeln = str_replace(" Recordings", "", $labeln);
                $body .= "Label: " . UI::deLatin1ify($labeln) . "\r\n";
            } else
                $body .= "Label: (Unknown)\r\n";
    
            $body .= "\n$name\nReviewed " . substr($row["created"], 0, 10) . "\r\n\r\n";
    
            $review = $row["review"];
    
            $body .= wordwrap($review, self::PLAIN_TEXT_WRAP_LEN, "\r\n", true);
    
            // Emit the postamble
            $body .= "\r\n\r\n--\r\nPost your music reviews online!\r\n";
            $body .= $this->config->get('station')." Zookeeper Online:  ".$this->requestContext->getRequest()->getBaseUrl()."\r\n";
    
            // send the mail
            $stat = mail($address, $subject, $body, $headers);
        }
    }
    
    public function editReview() {
        if(!$this->requestContext->getSession()->isAuth("u")) {
            $this->home->withContextFrom($this)->emitHome();
            return;
        }

        $airname = mb_substr(trim($this->requestContext->getRequest()->getRequestParam("airname", '')), 0, DJStore::MAX_AIRNAME_LENGTH);

        $user = $this->libraryDBO->search(LibraryStore::PASSWD_NAME, 0, 1, $this->requestContext->getSession()->getUser());
        $self = "(" . $user[0]["realname"] . ")";
        $errorMessage = "";
        $private = $this->requestContext->getRequest()->getRequestParam("private");
        if ($this->requestContext->getRequest()->getPostParam("validate", false)) {
            $button = $this->requestContext->getRequest()->getRequestParam("button");
            $review = mb_substr(trim($this->requestContext->getRequest()->getRequestParam("review")), 0, ReviewStore::MAX_REVIEW_LENGTH);

            if ($button != "edit-delete" && mb_strlen($review) == 0) {
                $errorMessage = $button == "post-review"
                    ? "<h4 class='error'>Review may not be empty.  If you do not wish to submit a review, select Cancel.</h4>\n"
                    : "<h4 class='error'>Review may not be empty.  To delete your review, select Delete.</h4>\n";
                $button = "";
            }

            // lookup the airname
            $aid = null;
            if(!$errorMessage && $airname && strcasecmp($airname, $self)) {
                $djapi = $this->djDBO;
                $aid = $djapi->getAirname($airname, $this->requestContext->getSession()->getUser());
                if(!$aid) {
                    // airname does not exist; try to create it
                    $success = $djapi->insertAirname(mb_substr($airname, 0, DJStore::MAX_AIRNAME_LENGTH), $this->requestContext->getSession()->getUser());
                    if($success > 0) {
                        // success!
                        $aid = $djapi->lastInsertId();
                    } else {
                        $errorMessage = "<p><b><font class='error'>Airname '$airname' is invalid or already exists.</font></b></p>";
                        $airname = "";
                        $aid = false;
                        $button = "";
                    }
                }
            }

            switch ($button) {
            case "post-review":
                $this->reviewDBO->deleteReview($this->requestContext->getRequest()->getRequestParam("tag"), $this->requestContext->getSession()->getUser());
                $success = $this->reviewDBO->insertReview($this->requestContext->getRequest()->getRequestParam("tag"), $private, $aid, $review, $this->requestContext->getSession()->getUser());
                if($success >= 1) {
                    if($this->requestContext->getRequest()->getRequestParam("noise", false))
                        $this->postReview($this->requestContext->getRequest()->getRequestParam("tag"));
                    $this->search->withContextFrom($this)->searchByAlbumKey($this->requestContext->getRequest()->getRequestParam("tag"));
                    return;
                }
                $errorMessage = "<h4 class='error'>Review not posted.  Try again later.</h4>\n";
                break;
            case "edit-save":
                $review = mb_substr(trim($this->requestContext->getRequest()->getRequestParam("review")), 0, ReviewStore::MAX_REVIEW_LENGTH);
                $success = $this->reviewDBO->updateReview($this->requestContext->getRequest()->getRequestParam("tag"), $private, $aid, $review, $this->requestContext->getSession()->getUser());
                if($success >= 0) {
                    if($this->requestContext->getRequest()->getRequestParam("noise", false))
                        $this->postReview($this->requestContext->getRequest()->getRequestParam("tag"));
                    $this->search->withContextFrom($this)->searchByAlbumKey($this->requestContext->getRequest()->getRequestParam("tag"));
                    return;
                }
                $errorMessage = "<h4 class='error'>Review not updated.  Try again later.</h4>\n";
                break;
            case "edit-delete":
                $reviews = $this->reviewDBO->getReviews($this->requestContext->getRequest()->getRequestParam("tag"), false, $this->requestContext->getSession()->getUser(), true);
                $success = $this->reviewDBO->deleteReview($this->requestContext->getRequest()->getRequestParam("tag"), $this->requestContext->getSession()->getUser());
                if($success >= 1) {
                    if(count($reviews))
                        $this->unpostReview($reviews[0]['exportid']);

                    $this->search->withContextFrom($this)->searchByAlbumKey($this->requestContext->getRequest()->getRequestParam("tag"));
                    return;
                }
                $errorMessage = "<h4 class='error'>Delete failed.  Try again later.</h4>\n";
                break;
            }
        }

        $private = 0;
        $results = $this->reviewDBO->getReviews($this->requestContext->getRequest()->getRequestParam("tag"), 1, $this->requestContext->getSession()->getUser(), 1);
        if(sizeof($results)) {
            $saveAirname = $airname;
            extract($results[0]);
            if($saveAirname)
                $airname = $saveAirname;
        }
        
        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $this->requestContext->getRequest()->getRequestParam("tag"));

        $airnames = [];
        $records = $this->djDBO->getAirnames($this->requestContext->getSession()->getUser());
        while ($row = $records->fetch())
           $airnames[] = $row['airname'];
        $airnames[] = $self;

        $slack = $this->config->get('slack');
        $export = $slack && $slack['token'] && $slack['review_channel'];

        $this->setTemplate("review/edit.html");
        $this->addVar("id", $id ?? 0);
        $this->addVar("album", $albums[0]);
        $this->addVar("errorMessage", $errorMessage);
        $this->addVar("airnames", $airnames);
        $this->addVar("airname", $airname);
        $this->addVar("self", $self);
        $this->addVar("review", $review ?? '');
        $this->addVar("private", $private ?? 0);
        $this->addVar("exported", !$export || isset($exportid));
        $this->addVar("MAX_AIRNAME_LENGTH", DJStore::MAX_AIRNAME_LENGTH);
        $this->addVar("MAX_REVIEW_LENGTH", ReviewStore::MAX_REVIEW_LENGTH);
    }
}
