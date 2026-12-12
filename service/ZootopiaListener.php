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

namespace ZK\Service;

use ZK\Persistence\PlaylistEntry;
use ZK\Persistence\PlaylistStore;
use ZK\Engine\Zookeeper;

use Clue\React\Mq\Queue;
use Psr\Log\LoggerInterface;
use React\Http\Browser;
use React\Promise;
use React\Promise\PromiseInterface;

class ControlFlowRejection extends \Exception {}

/**
 * ZootopiaListener creates playlists from a Zootopia event stream
 *
 * To use, in the `config.php` configuration file, include the stanza:
 *
 *    'hosted_services' => [
 *        [
 *            'class' => ZK\Service\ZootopiaListener::class,
 *            'ws_endpoint' => 'wss://example/kzsu/socket.io/endpoint',
 *            'apikey' => 'apikey',
 *            'base_url' => 'base url',
 *            'title' => 'show title',  // or array of show titles
 *            'airname' => 'airname',   // or array of airnames
 *            'recent' => true|false,   // include in recent airplay (optional; default false)
 *             'tz' => 'tzName',
 *            'caption' => 'caption',
 *        ],
 *        ...more hosted services...
 *    ],
 *
 * where:
 *    'class' specifies this class or a derivative;
 *    'ws_endpoint' is the socket.io event stream to subscribe to;
 *    'apikey' is the Zookeeper API key;
 *    'base_url' base URL of the Zookeeper server (must be slash-terminated);
 *    'airname' airname for playlists;
 *    'title' title for playlists;
 *    'tz' specifies the timezone of the ws_endpoint, if different to
 *         the Zookeeper server, or null if they are the same;
 *    'caption' comment to lead the playlist, or null if none;
 *    'use_upstream_coverart' (optional boolean; default false).
 *
 * If an array of titles and/or airnames are given, one will be selected
 * at random for each new show that is created.  Airnames pair to titles
 * one-to-one; if there are not enough airnames, they are recycled.
 *
 * See INSTALLATION.md for details on installing and configuring push
 * notifications.
 */
class ZootopiaListener implements Service {
    protected $queue;
    protected $wsEndpoint;
    protected $zk;
    protected $lastPing;
    protected $onAir;
    protected $lastOn;
    protected $lastEvent;

    private const TIDY_START = 5; // number of minutes to round show start/end

    private const SYNTHETIC_LENGTH = 60; // show length in minutes when end time is unknown or invalid

    private const JSON_POST = [ 'Content-Type' => 'application/json' ];

    protected const SERVICE_TIMEOUT = 5.0; // service timeout (in seconds)
    protected const UA = "ZootopiaListener/" . Zookeeper::VERSION;

    /**
     * test zootopia artist name against zookeeper artist
     *
     * this does PlaylistEntry::swapNames on the zookeeper artist name to
     * restore it to original form for the comparison, but in addition,
     * it also matches zookeeper albums keyed with 'and', as is often
     * the case, against zootopia artist entries that use '&'.
     *
     * @param $albumArtist zookeeper artist name
     * @param $trackArtist zootopia artist name
     * @return true if match, false otherwise
     */
    protected static function testArtist($albumArtist, $trackArtist) {
        return !strcasecmp($swap = PlaylistEntry::swapNames($albumArtist), $trackArtist) ||
            strpos($trackArtist, '&') !== false &&
            ($i = stripos($swap, ' and ')) !== false &&
            !strcasecmp(substr_replace($swap, '&', $i + 1, 3), $trackArtist);
    }

    protected static function reject(string $message): PromiseInterface {
        return Promise\reject(new ControlFlowRejection($message));
    }

    /**
     * test candidate show title against zootopia show title(s)
     *
     * @param $title candidate to test
     * @return true if match, false otherwise
     */
    protected function testTitle($title) {
        return is_array($this->config["title"]) ?
            ($matches = preg_grep("/" . preg_quote($title) . "/i",
                    $this->config["title"])) && count($matches) :
            preg_match("/" . preg_quote($this->config["title"]) . "/i",
                    $title);
    }

    public function __construct(
        protected \React\EventLoop\LoopInterface $loop,
        protected LoggerInterface $logger,
        protected Browser $browser,
        protected Subscriber $subscriber,
        protected NowAiringServer $nas,
        protected array $config,
    ) {}

    protected function reconnect() {
        $this->subscriber->__invoke($this->wsEndpoint)->then([$this, 'proxy'], function ($e) {
            $firstLine = trim(strtok($e->getMessage(), "\n"));
            $this->logger->error("Could not connect: $firstLine, retrying");

            // try again in 60 seconds
            $this->loop->addTimer(60, function () {
                $this->reconnect();
            });
        });
    }

    public function start() {
        // ensure each event runs to completion before starting another
        $this->queue = new Queue(1, null, function($event) {
            return $this->processEvent($event);
        });

        $this->wsEndpoint = $this->config[Service::WS_ENDPOINT];
        $this->zk = $this->browser->
            withBase($this->config["base_url"])->
            withTimeout(self::SERVICE_TIMEOUT)->
            withHeader('User-Agent', self::UA)->
            withHeader('Accept', 'application/json')->
            withHeader('X-APIKEY', $this->config["apikey"]);
        $this->reconnect();
    }

    /**
     * return a promise to create a new show
     *
     * @param string $date string date in yyyy-MM-dd format
     * @param string $time string time range in hhmm-hhmm format
     * @return PromiseInterface;
     */
    protected function createShow(string $date, string $time): PromiseInterface {
        // create new show
        $title = $this->config["title"];
        $airname = $this->config["airname"];
        if(is_array($title)) {
            $index = rand(0, count($title) - 1);
            $title = $title[$index];
            if(is_array($airname))
                $airname = $airname[$index % count($airname)];
        }
        $show = "$title with $airname $date $time";

        return $this->zk->post("api/v1/playlist",
            self::JSON_POST,
            json_encode([
                'data' => [
                    'type' => 'show',
                    'attributes' => [
                        'name' => $title,
                        'date' => $date,
                        'time' => $time,
                        'airname' => $airname,
                    ]
                ]
            ])
        )->then(function($response) use($time, $show) {
            $this->logger->info("created $show");
            $this->lastOn = $response->getHeader('Location')[0];
            $this->onAir = true;

            // add caption
            if(isset($this->config["caption"])) {
                return $this->zk->post("{$this->lastOn}/events",
                    self::JSON_POST,
                    json_encode([
                        'data' => [
                            'type' => 'event',
                            'attributes' => [
                                'type' => 'comment',
                                'comment' => $this->config["caption"],
                                'created' => explode('-', $time)[0],
                            ]
                        ]
                    ])
                )->then(null, function($e) use($show) {
                    $this->logger->error("could not insert caption for $show");
                    // continue with remaining fulfilled callbacks
                });
            }
        });
    }

    public function addTrack($event) {
        $event["zootopia"] = in_array($event["type"] ?? null, ["schedule", "zootopia"]) &&
                preg_match("/zootopia/i", $event["name"]);

        if(!$this->onAir && !$event["zootopia"])
            return;

        if ($this->lastEvent == $event)
            return;
        $this->lastEvent = $event;

        $this->queue->__invoke($event)->then(null, function(\Throwable $e) {
            $this->logger->error($e->getMessage());
        });
    }

    /**
     * return a promise to process one websocket event
     *
     * @param array $event target event
     * @return PromiseInterface resolves when processing complete
     */
    protected function processEvent(array $event): PromiseInterface {
        $trackName = null;
        $lastSpin = null;

        // get 'on now'
        return $this->nas->getOnNow()->then(function($onNow) use($event, &$lastSpin) {
            $count = sizeof($onNow);
            $now = new \DateTime();

            switch($count) {
            case 0:
                if(!$event["zootopia"]) {
                    $this->onAir = false;
                    return self::reject("Zootopia signed off");
                }

                // No show is currently on-air; create a new show
                $date = $now->format("Y-m-d");
                $min = intval($now->format("i")) % self::TIDY_START;
                if($min)
                    $now->modify("-$min minutes");
                $time = $now->format("Hi");

                $tz = $this->config["tz"];
                if(!empty($event["show_end"])) {
                    $end = \DateTime::createFromFormat(PlaylistStore::TIME_FORMAT_SQL,
                            $event["show_end"], $tz ? new \DateTimeZone($tz) : null);
                    if($tz)
                        $end->setTimezone(new \DateTimeZone(date_default_timezone_get()));

                    $showLen = $end->getTimestamp() - $now->getTimestamp();
                }

                if(empty($event["show_end"]) || $showLen > PlaylistStore::MAX_SHOW_LEN * 60 || $showLen < 0) {
                    // generate synthetic show end time
                    $end = clone $now;
                    $end->modify("+" . self::SYNTHETIC_LENGTH . " minutes");
                    $min = intval($end->format("i"));
                    if($min)
                        $end->modify("-$min minutes");

                    $showLen = $end->getTimestamp() - $now->getTimestamp();
                }

                if($showLen < PlaylistStore::MIN_SHOW_LEN * 60)
                    return self::reject("show too short");

                $time .= "-" . $end->format("Hi");

                if($this->lastOn) {
                    return $this->zk->get("{$this->lastOn}?" .
                        http_build_query([
                            "fields[show]" => "name,date,time"
                        ])
                    )->then(function($response) use($time, $end) {
                        $page = $response->getBody()->getContents();
                        $json = json_decode($page);
                        $attrs = $json->data->attributes;

                        $lastOn = explode('-', $attrs->time);
                        $start = \DateTime::createFromFormat(PlaylistStore::TIME_FORMAT,
                                $attrs->date . " " . $lastOn[0]);
                        $showLen = $end->getTimestamp() - $start->getTimestamp();
                        if($lastOn[1] == explode('-', $time)[0] &&
                                $showLen <= PlaylistStore::MAX_SHOW_LEN * 60) {
                            // extend existing show
                            $time = $lastOn[0] . '-' . $end->format("Hi");

                            return $this->zk->patch($this->lastOn,
                                self::JSON_POST,
                                json_encode([
                                    'data' => [
                                        'type' => 'show',
                                        'id' => $json->data->id,
                                        'attributes' => [
                                            'time' => $time
                                        ]
                                    ]
                                ])
                            )->then(function() use($attrs, $time) {
                                $this->logger->info("extended {$attrs->name} {$attrs->date} $time");
                                $this->onAir = true;
                            });
                        } else {
                            // previous show cannot be extended
                            return self::reject("extension failed");
                        }
                    })->then(null, function($e) use($date, $time) {
                        // could not extend; create in the normal way
                        $this->logger->info("previous show cannot be extended; creating new show");
                        $this->lastOn = null;
                        return $this->createShow($date, $time);
                    });
                }

                return $this->createShow($date, $time);
            case 1:
                if(!$this->testTitle($onNow[0]->attributes->name)) {
                    $this->lastOn = null;
                    $this->onAir = false;
                    return self::reject("DJ On Air");
                }

                if($event["zootopia"]) {
                    // We are already on-air; use the existing show.
                    $this->lastOn = $onNow[0]->links->self;
                    if (isset($onNow[0]->attributes->events))
                        $lastSpin = end($onNow[0]->attributes->events);
                    $this->onAir = true;
                    break;
                }

                // Automation has concluded; end our show now.
                // fall through...
            default:
                // Another show is also on-air
                $zootopia = null;
                foreach($onNow as $data) {
                    if($this->testTitle($data->attributes->name)) {
                        $zootopia = $data;
                        break;
                    }
                }

                if(!$zootopia) {
                    // Multiple shows are on, but none of them ours.
                    $this->lastOn = null;
                    $this->onAir = false;
                    return self::reject("DJ On Air");
                }

                // End our show now
                $min = intval($now->format("i")) % self::TIDY_START;
                if($min)
                    $now->modify("-$min minutes");
                $time = explode('-', $zootopia->attributes->time);
                $start = \DateTime::createFromFormat(PlaylistStore::TIME_FORMAT,
                            $zootopia->attributes->date . " " . $time[0]);
                $showLen = $now->getTimestamp() - $start->getTimestamp();
                // delete if new end time is at or before the start time, or
                // if the resulting truncated show is less than the minimum
                $delete = $showLen < PlaylistStore::MIN_SHOW_LEN * 60;
                $id = $zootopia->id;
                if($delete) {
                    return $this->zk->delete("api/v1/playlist/$id")->then(function() {
                        $this->logger->info("another show detected, deleting our show");
                        $this->lastOn = null;
                        $this->onAir = false;
                        return self::reject("DJ On Air");
                    });
                } else {
                    $time[1] = $now->format("Hi");
                    return $this->zk->patch("api/v1/playlist/$id",
                        self::JSON_POST,
                        json_encode([
                            'data' => [
                                'type' => 'show',
                                'id' => $id,
                                'attributes' => [
                                    'time' => implode('-', $time)
                                ]
                            ]
                        ])
                    )->then(function() use($count) {
                        $this->logger->info("another show detected, ending our show");
                        if($count > 1)
                            $this->lastOn = null;
                        $this->onAir = false;
                        return self::reject("DJ On Air");
                    });
                }
                break;
            }
        })->then(function() use($event, &$trackName, &$lastSpin) {
            if (!$event["track_title"])
                return self::reject("No track");

            $trackName = trim(preg_match("/^(.+)( \(\d+\))$/", $event["track_title"], $matches) ? $matches[1] : $event["track_title"]);

            // Filter duplicate
            if ($lastSpin
                    && $lastSpin->type == 'spin'
                    && $lastSpin->artist == $event['track_artist']
                    && $lastSpin->track == $trackName)
                return self::reject("duplicate track");

            // lookup album by track name
            return $this->zk->get("api/v1/album?" .
                http_build_query([
                    "filter[track]" => $trackName,
                    "page[size]" => 200
                ])
            )->then(function($response) use($event) {
                // filter by artist
                $page = $response->getBody()->getContents();
                $json = json_decode($page);
                $album = null;
                foreach($json->data as $data) {
                    if($data->attributes->coll) {
                        foreach($data->attributes->tracks as $track) {
                            if(self::testArtist($track->artist, $event["track_artist"])) {
                                $album = $data;
                                $album->attributes->artist = $track->artist;
                                break 2;
                            }
                        }
                    } else if(self::testArtist($data->attributes->artist, $event["track_artist"])) {
                        $album = $data;
                        break;
                    }
                }

                if (($this->config["use_upstream_coverart"] ?? false)
                        && $album && empty($album->attributes->albumart)
                        && ($event['image_url'] ?? '')) {
                    return $this->zk->patch("api/v1/album/{$album->id}",
                        self::JSON_POST,
                        json_encode([
                            'data' => [
                                'type' => 'album',
                                'id' => $album->id,
                                'attributes' => [
                                    'albumart' => $event['image_url']
                                ]
                            ]
                        ])
                    )->then(function() use($album) {
                        return $album;
                    }, function($e) use($album) {
                        $this->logger->error("patch album failed: " . $e->getMessage());

                        // continue with the remaining fulfilled callbacks
                        return $album;
                    });
                }

                return $album;
            }, function($e) {
                $this->logger->error("get tracks failed: " . $e->getMessage());

                // continue with remaining fulfilled callbacks
                return null;
            });
        })->then(function($album) use($event, &$trackName) {
            // add track
            if($album) {
                return $this->zk->post("{$this->lastOn}/events",
                    self::JSON_POST,
                    json_encode([
                        'data' => [
                            'type' => 'event',
                            'attributes' => [
                                'type' => 'spin',
                                'artist' => $album->attributes->artist,
                                'album' => $album->attributes->album,
                                'track' => $trackName,
                                'label' => isset($album->relationships->label) ?
                                    $album->relationships->label->meta->name :
                                    "(Unknown)"
                            ],
                            'relationships' => [
                                'album' => [
                                    'data' => [
                                        'type' => 'album',
                                        'id' => $album->id
                                    ]
                                ]
                            ]
                        ]
                    ])
                );
            } else {
                return $this->zk->post("{$this->lastOn}/events",
                    self::JSON_POST,
                    json_encode([
                        'data' => [
                            'type' => 'event',
                            'attributes' => [
                                'type' => 'spin',
                                'artist' => $event["track_artist"],
                                'album' => "",
                                'track' => $trackName,
                                'label' => ""
                            ]
                        ]
                    ])
                );
            }
        })->catch(function(ControlFlowRejection $e) {
            // expected control flow
        })->catch(function(\Throwable $e) {
            $this->logger->error($e->getMessage());
        });
    }

    public function proxy(\Ratchet\Client\WebSocket $conn) {
        // The WebSocket server may not have its keepalive correctly
        // configured, in which case it will quietly stop sending data
        // after a certain period of inactivity.
        //
        // The socket.io pings on top of WebSockets *should* keep the
        // underlying connection alive, but experientially, this seems
        // not always to be the case.
        //
        // To ensure the connection has not quietly gone away, we
        // examine the socket.io ping times:  If a ping has not been
        // received within 60 seconds, we'll restart the connection.

        $timer = $this->loop->addPeriodicTimer(60, function() use($conn) {
            if($this->lastPing && time() - $this->lastPing > 60) {
                // no socket.io ping in 60 seconds
                $conn->close(1006, 'Underlying connection timed out');
            }
        });

        $conn->on('message', function($msg) use($conn) {
            if(preg_match("/^(\d+)(.+)?$/", $msg, $matches)) {
                switch($matches[1]) {
                case 0:
                    // init
                    $conn->send('40');
                    break;
                case 2:
                    // ping
                    $conn->send('3');
                    $this->lastPing = time();
                    break;
                case 42:
                    // message
                    if(preg_match("/^\[\"(.+)\",(?={)(.+)\]$/", $matches[2], $matches) &&
                            $matches[1] == "newtrack")
                        $this->addTrack(json_decode($matches[2], true));
                    break;
                }
            }
        });

        $conn->on('close', function($code = null, $reason = null) use($timer) {
            $this->lastPing = null;
            $this->loop->cancelTimer($timer);

            $this->logger->error("Connection closed: $reason ($code), reconnecting");

            // try to reconnect in 10 seconds
            $this->loop->addTimer(10, function () {
                $this->reconnect();
            });
        });
    }
}
