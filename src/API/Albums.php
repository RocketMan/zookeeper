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

namespace ZK\API;

use ZK\Persistence\ArtworkStore;
use ZK\Persistence\EditorStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\ReviewStore;

use Enm\JsonApi\Exception\BadRequestException;
use Enm\JsonApi\Exception\JsonApiException;
use Enm\JsonApi\Exception\ResourceNotFoundException;
use Enm\JsonApi\Model\Document\Document;
use Enm\JsonApi\Model\Request\RequestInterface;
use Enm\JsonApi\Model\Resource\JsonResource;
use Enm\JsonApi\Model\Resource\Link\Link;
use Enm\JsonApi\Model\Resource\Relationship\Relationship;
use Enm\JsonApi\Model\Resource\ResourceCollection;
use Enm\JsonApi\Model\Response\CreatedResponse;
use Enm\JsonApi\Model\Response\DocumentResponse;
use Enm\JsonApi\Model\Response\EmptyResponse;
use Enm\JsonApi\Model\Response\ResponseInterface;
use Enm\JsonApi\Server\RequestHandler\RequestHandlerInterface;


class Albums implements RequestHandlerInterface {
    use OffsetPaginationTrait;

    const API_VERSION = 1;

    const FIELDS = [ "artist", "album", "category", "medium", "size",
                     "created", "updated", "location", "bin", "coll",
                     "albumart" ];

    const TRACK_FIELDS = [ "seq", "artist", "track", "duration", "url" ];

    const LINKS_NONE = 0;
    const LINKS_LABEL = 1;
    const LINKS_REVIEWS = 2;
    const LINKS_REVIEWS_WITH_BODY = 4;
    const LINKS_TRACKS = 8;
    const LINKS_ARTWORK = 16;
    const LINKS_ALL = ~0;

    private static $paginateOps = [
        "artist" =>               [ LibraryStore::ALBUM_ARTIST, null ],
        "album" =>                [ LibraryStore::ALBUM_NAME, null ],
        "location" =>             [ LibraryStore::ALBUM_LOCATION, null ],
        "track" =>                [ LibraryStore::TRACK_NAME, null ],
        "label.id" =>             [ LibraryStore::ALBUM_PUBKEY, null ],
        "reviews.airname.id" =>   [ LibraryStore::ALBUM_AIRNAME, null ],
        "reviews.hashtag" =>      [ LibraryStore::ALBUM_HASHTAG, null ],
        "match(artist)" =>        [ -1, "artists" ],
        "match(artist,album)" =>  [ -1, "albums" ],
        "match(album,artist)" =>  [ -1, "albums" ],
        "match(artist,track)" =>  [ LibraryStore::TRACK_NAME, "compilations" ],
        "match(track,artist)" =>  [ LibraryStore::TRACK_NAME, "compilations" ],
        "match(track)" =>         [ LibraryStore::TRACK_NAME, "tracks" ],
    ];

    private const NONALNUM='/([^\p{L}\d\'\x{2019}])/u';
    private const STOPWORDS="/^(a|an|and|at|but|by|for|in|nor|of|on|or|out|so|the|to|up|yet)$/i";

    /**
     * This is the PHP equivalent of the editor.common.js zkAlpha function
     */
    public static function zkAlpha($val, $isTrack=false) {
        $words = preg_split(self::NONALNUM, $val, 0, PREG_SPLIT_DELIM_CAPTURE);
        $newVal = join('', array_map(function(int $index, string $word) use($words) {
            // words starting with caps are kept as-is
            if(preg_match('/^\p{Lu}/u', $word))
                return $word;

            // stopwords are not capitalized, unless first or last
            if(preg_match(self::STOPWORDS, $word) &&
                        $index != 0 &&
                        $index != sizeof($words) - 1 &&
                        preg_match('/\s/', $words[$index - 1])) {
                return mb_strtolower($word);
            }

            // otherwise, capitalize the word
            return mb_strtoupper(mb_substr($word, 0, 1)) .
                    mb_strtolower(mb_substr($word, 1));
        }, array_keys($words), array_values($words)));

        if(!$isTrack && mb_substr($newVal, 0, 4) == 'The ')
            $newVal = mb_substr($newVal, 4) . ', The';

        return $newVal;
    }

    public static function getFieldValueToCodeMap() {
        return [
            ["category", array_flip(LibraryStore::GENRES)],
            ["medium", array_flip(LibraryStore::MEDIA)],
            ["size", array_flip(LibraryStore::LENGTHS)],
            ["location", array_flip(LibraryStore::LOCATIONS)]
        ];
    }

    public function __construct(
        protected ClientRequest $request,
        protected Labels $labels,
        protected LibraryStore $libraryDBO,
        protected ArtworkStore $imageDBO,
        protected EditorStore $editorDBO,
        protected ReviewStore $reviewDBO,
    ) {}

    public function fromRecord($rec, $wantTracks = true) {
        $res = new JsonResource("album", $rec["tag"]);
        $res->links()->set(new Link("self", $this->request->getBaseUrl(Albums::class)."album/".$rec["tag"]));
        foreach(self::FIELDS as $field) {
            $tfield = $field == "coll" ? "iscoll" : $field;
            if(!array_key_exists($tfield, $rec))
                continue;

            switch($field) {
            case "category":
                $value = LibraryStore::GENRES[$rec[$field]];
                break;
            case "medium":
                $value = LibraryStore::MEDIA[$rec[$field]];
                break;
            case "size":
                $value = LibraryStore::LENGTHS[$rec[$field] ?? 'F'];
                break;
            case "location":
                $value = LibraryStore::LOCATIONS[$rec[$field]];
                break;
            case "coll":
                $value = $rec["iscoll"]?true:false;
                break;
            case "bin":
                $value = $rec["location"] == LibraryStore::LOCATION_STORAGE ? $rec[$field] ?? null : null;
                break;
            default:
                $value = $rec[$field] ?? null;
                break;
            }
            $res->attributes()->set($field, $value);
        }

        // the framework will remove any fields not requested, but track
        // retrieval is expensive, so we avoid it if not needed
        $albumTracks = null;
        if($wantTracks) {
            $fields = self::TRACK_FIELDS;
            if($rec["iscoll"])
                $key = LibraryStore::COLL_KEY;
            else {
                $key = LibraryStore::TRACK_KEY;
                $fields = array_diff($fields, ["artist"]);
            }
            $tracks = $this->libraryDBO->search($key, 0, 200, $rec["tag"]);

            $albumTracks = [];
            foreach($tracks as $track) {
                $r = [];
                foreach($fields as $field)
                    $r[$field] = $track[$field];
                $albumTracks[] = $r;
            }
        }
        $res->attributes()->set("tracks", $albumTracks);
        return $res;
    }

    public function fromArray(array $records, $flags = self::LINKS_NONE) {
        $result = [];
        $labelMap = [];

        // collect review information only if requested.
        //
        // review body retrieval is expensive, so unless
        // it will appear in the response, we avoid it.
        if($flags & self::LINKS_REVIEWS)
            $this->libraryDBO->linkReviews($records, $this->request->getSession()->isAuth("u"), $flags & self::LINKS_REVIEWS_WITH_BODY);

        // require authentication to prevent scraping of artwork
        if($flags & self::LINKS_ARTWORK && $this->request->getSession()->isAuth("u"))
            $this->imageDBO->injectAlbumArt($records, $this->request->getAppBasePath());

        foreach($records as $record) {
            $resource = $this->fromRecord($record, $flags & self::LINKS_TRACKS);
            $result[] = $resource;

            if($flags & self::LINKS_REVIEWS && isset($record["reviews"])) {
                $relations = new ResourceCollection();
                $relation = new Relationship("reviews", $relations);
                $relation->links()->set(new Link("related", $this->request->getBaseUrl(Albums::class)."album/{$record["tag"]}/reviews"));
                $resource->relationships()->set($relation);
                foreach($record["reviews"] as $review) {
                    $res = Reviews::fromRecord($review, $this->request->getBaseUrl(Reviews::class));
                    $relations->set($res);
                }
            }

            if($flags & self::LINKS_LABEL
                    && !empty($record["pubkey"])) {
                if(array_key_exists($record["pubkey"], $labelMap))
                    $res = $labelMap[$record["pubkey"]];
                else {
                    $res = $this->labels->fromRecord($record);
                    $labelMap[$record["pubkey"]] = $res;
                }

                $relation = new Relationship("label", $res);
                $relation->links()->set(new Link("related", $this->request->getBaseUrl(Albums::class)."album/{$record["tag"]}/label"));
                $relation->links()->set(new Link("self", $this->request->getBaseUrl(Albums::class)."album/{$record["tag"]}/relationships/label"));
                $relation->metaInformation()->set("name", $res->attributes()->getOptional("name"));
                $resource->relationships()->set($relation);
            }
        }

        return $result;
    }

    public function fromAttrs($attrs, $required = false) {
        $album = [];

        foreach(self::FIELDS as $field) {
            if($attrs->has($field)) {
                $value = $attrs->getRequired($field);
                switch($field) {
                case "artist":
                case "album":
                    $value = self::zkAlpha($value);
                    break;
                default:
                    break;
                }
                $album[$field] = $value;
            }
        }

        // map field values to codes
        $maps = self::getFieldValueToCodeMap();
        foreach($maps as $field)
            if($attrs->has($field[0]) || $required) {
                $val = $attrs->getRequired($field[0]);
                if(!isset($field[1][$val]))
                    throw new BadRequestException("Value $val is not defined for property {$field[0]}");
                $album[$field[0]] = $field[1][$val];
            }

        $tracks = $attrs->getOptional("tracks");
        if($tracks) {
            // reindex tracks
            $tracks = array_combine(range(1, sizeof($tracks)),
                        array_values($tracks));

            // normalize track names
            foreach($tracks as &$track) {
                $track["track"] = self::zkAlpha($track["track"], true);
                if(isset($track["artist"]))
                    $track["artist"] = self::zkAlpha($track["artist"]);
            }
        }

        return [$album, $tracks];
    }

    protected function marshallReviews(array $records, $flags) {
        $result = [];
        foreach($records as $record) {
            $resource = $this->fromRecord($record, $flags & Albums::LINKS_TRACKS);
            $result[] = $resource;

            $relations = new ResourceCollection();
            $relation = new Relationship("reviews", $relations);
            $relation->links()->set(new Link("related", $this->request->getBaseUrl(Albums::class)."album/{$record["tag"]}/reviews"));
            $resource->relationships()->set($relation);
            if($flags & Albums::LINKS_REVIEWS_WITH_BODY) {
                $review = $this->reviewDBO->getReviews($record["id"], 1, "", $this->request->getSession()->isAuth("u"), 1)[0];
                $res = Reviews::fromRecord($review, $this->request->getBaseUrl(Reviews::class));
            } else
                $res = new JsonResource("review", $record["id"]);
            $res->metaInformation()->set("date", $record["reviewed"]);
            $relations->set($res);

            $res = $this->labels->fromRecord($record);
            $relation = new Relationship("label", $res);
            $relation->links()->set(new Link("related", $this->request->getBaseUrl(Albums::class)."album/{$record["tag"]}/label"));
            $relation->links()->set(new Link("self", $this->request->getBaseUrl(Albums::class)."album/{$record["tag"]}/relationships/label"));
            $relation->metaInformation()->set("name", $record["name"] ?? "(Unknown)");
            $resource->relationships()->set($relation);
        }

        return $result;
    }

    public function fetchResource(RequestInterface $request): ResponseInterface {
        $id = $request->id();
        $printq = $id == "printq" && $this->request->getSession()->isAuth("m");
        $albums = $printq ?
            $this->editorDBO->getQueuedTags($this->request->getSession()->getUser())->asArray() :
            $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $id);
        if(sizeof($albums) == 0 && !$printq)
            throw new ResourceNotFoundException("album", $request->id());

        $resource = $this->fromArray($albums, self::LINKS_ALL);
        $document = new Document($printq ? $resource : $resource[0]);
        $response = new DocumentResponse($document);
        return $response;
    }

    protected function paginateCursor(RequestInterface $request): ResponseInterface {
        // pagination according to the cursor pagination profile
        // https://jsonapi.org/profiles/ethanresnick/cursor-pagination/

        if($request->hasFilter("artist")) {
            $op = LibraryStore::OP_BY_NAME;
            $key = $request->filterValue("artist");
        } else if($request->hasFilter("id")) {
            $op = LibraryStore::OP_BY_TAG;
            $key = $request->filterValue("id");
        } else if($request->hasPagination("before")) {
            // previous page
            $op = LibraryStore::OP_PREV_PAGE;
            $key = $request->paginationValue("before");
        } else if($request->hasPagination("after")) {
            // next page
            $op = LibraryStore::OP_NEXT_PAGE;
            $key = $request->paginationValue("after");
        } else if($request->hasPagination("previous")) {
            // previous line
            $op = LibraryStore::OP_PREV_LINE;
            $key = $request->paginationValue("previous");
        } else if($request->hasPagination("next")) {
            // next line
            $op = LibraryStore::OP_NEXT_LINE;
            $key = $request->paginationValue("next");
        } else
            throw new BadRequestException("must specify filter or page");

        $limit = $request->hasPagination("size") ?
                min($request->paginationValue("size"), ApiServer::MAX_LIMIT) :
                ApiServer::DEFAULT_LIMIT;

        if(!$this->request->getSession()->isAuth('C'))
            throw new BadRequestException("Operation requires challenge");

        $records = $this->libraryDBO->listAlbums($op, $key, $limit);
        $links = self::LINKS_LABEL;
        $links |= $request->requestsField("album", "tracks") ? self::LINKS_TRACKS : 0;
        $links |= $request->requestsField("album", "albumart") ? self::LINKS_ARTWORK : 0;
        $result = $this->fromArray($records, $links);
        $document = new Document($result);

        $base = $this->request->getBaseUrl(Albums::class)."album?";
        $size = "&page%5Bprofile%5D=cursor&page%5Bsize%5D=$limit";

        $obj = $records[0];
        $prev = urlencode("{$obj["artist"]}|{$obj["album"]}|{$obj["tag"]}");
        $document->links()->set(new Link("prev", "{$base}page%5Bbefore%5D={$prev}{$size}"));
        $document->links()->set(new Link("prevLine", "{$base}page%5Bprevious%5D={$prev}{$size}"));
        $document->links()->set(new Link("nextLine", "{$base}page%5Bnext%5D={$prev}{$size}"));

        $obj = $records[sizeof($records)-1];
        $next = urlencode("{$obj["artist"]}|{$obj["album"]}|{$obj["tag"]}");
        $document->links()->set(new Link("next", "{$base}page%5Bafter%5D={$next}{$size}"));

        return new DocumentResponse($document);
    }

    public function fetchResources(RequestInterface $request): ResponseInterface {
        $profile = $request->hasPagination("profile")?
                   $request->paginationValue("profile"):"offset";
        switch($profile) {
        case "cursor":
            $response = $this->paginateCursor($request);
            break;
        case "offset":
            $links = self::LINKS_ALL;
            if(!$request->requestsInclude("reviews"))
                $links &= ~self::LINKS_REVIEWS_WITH_BODY;

            if(!$request->requestsField("album", "tracks"))
                $links &= ~self::LINKS_TRACKS;

            if(!$request->requestsField("album", "albumart"))
                $links &= ~self::LINKS_ARTWORK;

            $response = $this->paginateOffset($request, self::$paginateOps, $links);
            break;
        default:
            throw new BadRequestException("unknown pagination profile '{$profile}'");
        }

        return $response;
    }

    public function fetchRelationship(RequestInterface $request): ResponseInterface {
        $key = $request->id();
        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $key);
        if(sizeof($albums) == 0)
            throw new ResourceNotFoundException("album", $key);

        $album = $albums[0];

        $res = null;
        switch($request->relationship()) {
        case "label":
            if($album["pubkey"])
                $res = $this->labels->fromRecord($album);
            break;
        case "reviews":
            $reviews = $this->reviewDBO->getReviews($key);
            if(sizeof($reviews)) {
                $res = new ResourceCollection();
                foreach($reviews as $review) {
                    $r = Reviews::fromRecord($review, $this->request->getBaseUrl(Reviews::class));
                    $res->set($r);
                }
            }
            break;
        case "relationships":
            throw new BadRequestException("unspecified relationship");
        default:
            throw new BadRequestException('You are not allowed to fetch the relationship ' . $request->relationship());
        }

        $document = new Document($res);
        if($request->requestsAttributes())
            $document->links()->set(new Link("self", $this->request->getBaseUrl(Albums::class)."album/$key/".$request->relationship()));
        else {
            $document->links()->set(new Link("self", $this->request->getBaseUrl(Albums::class)."album/$key/relationships/".$request->relationship()));
            $document->links()->set(new Link("related", $this->request->getBaseUrl(Albums::class)."album/$key/".$request->relationship()));
        }

        $response = new DocumentResponse($document);
        return $response;
    }

    public function createResource(RequestInterface $request): ResponseInterface {
        if(!$this->request->getSession()->isAuth("m"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $album = $request->requestBody()->data()->first("album");
        $attrs = $album->attributes();

        $attrs->getRequired("artist");
        $attrs->getRequired("album");
        [$a, $tracks] = $this->fromAttrs($attrs, true);

        // try to resolve the label by pubkey
        $id = $album->relationships()->get("label")->related()->first("label")->id();
        if (is_numeric($id) &&
                sizeof($rec = $this->libraryDBO->search(LibraryStore::LABEL_PUBKEY, 0, 1, $id))) {
            $a["pubkey"] = $id;
            $label = null;
        } else {
            // if not found by pubkey, consult the included relation
            $lr = $request->requestBody()->included()->get("label", $id);

            // try to find by name
            $rec = $this->libraryDBO->search(LibraryStore::LABEL_NAME, 0, 1, $lr->attributes()->getRequired("name"));
            if(sizeof($rec)) {
                $a["pubkey"] = $rec[0]["pubkey"];
                $label = null;
            } else {
                $label = [];
                $la = $lr->attributes();
                foreach(Labels::FIELDS as $field)
                    if($la->has($field))
                        $label[$field] = $la->getOptional($field);

                // normalize label fields
                foreach(["name","attention","address","city","maillist"] as $field) {
                    if(isset($label[$field]))
                        $label[$field] = self::zkAlpha($label[$field], true);
                }

                $a["pubkey"] = $label["pubkey"] = 0;
                $label["foreign"] = $label["international"] ?? false;
            }
        }

        $a["tag"] = 0;
        $a["format"] = $a["size"];
        $this->editorDBO->insertUpdateAlbum($a, $tracks, $label); // raises exception on error
        if($attrs->has('albumart'))
            $this->imageDBO->insertAlbumArt($a['tag'], $attrs->getRequired('albumart'), null);

        return new CreatedResponse($this->request->getBaseUrl(Albums::class)."album/{$a['tag']}");
    }

    public function patchResource(RequestInterface $request): ResponseInterface {
        if(!$this->request->getSession()->isAuth("m"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $key = $request->id();
        if(empty($key))
            throw new BadRequestException("must specify id");

        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $key);
        if(sizeof($albums) == 0)
            throw new ResourceNotFoundException("album", $key);

        $attrs = $request->requestBody()->data()->first("album")->attributes();
        [$album, $tracks] = $this->fromAttrs($attrs);
        $albums[0]["coll"] = $albums[0]["iscoll"]; // pre-merge
        $albums[0] = array_merge($albums[0], $album);
        if (array_key_exists("size", $albums[0]))
            $albums[0]["format"] = $albums[0]["size"]; // post-merge
        $this->editorDBO->insertUpdateAlbum($albums[0], $tracks, null); // raises exception on error
        if($attrs->has('albumart')) {
            $this->imageDBO->deleteAlbumArt($key);
            $this->imageDBO->insertAlbumArt($key, $attrs->getRequired('albumart'), null);
        }

        return new EmptyResponse();
    }

    public function deleteResource(RequestInterface $request): ResponseInterface {
        if(!$this->request->getSession()->isAuth("m"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $key = $request->id();
        if(empty($key))
            throw new BadRequestException("must specify id");

        $this->editorDBO->deleteAlbum($key);

        return new EmptyResponse();
    }

    public function addRelatedResources(RequestInterface $request): ResponseInterface {
        if($request->relationship() != "printq" || !$this->request->getSession()->isAuth("m"))
            throw new BadRequestException('You are not allowed to modify the relationship ' . $request->relationship());

        $tag = $request->id();
        $user = $this->request->getSession()->getUser();
        if($this->editorDBO->enqueueTag($tag, $user))
            return new EmptyResponse();

        throw new JsonApiException("enqueue failed");
    }

    public function removeRelatedResources(RequestInterface $request): ResponseInterface {
        if($request->relationship() != "printq" || !$this->request->getSession()->isAuth("m"))
            throw new BadRequestException('You are not allowed to modify the relationship ' . $request->relationship());

        $tag = $request->id();
        if($this->editorDBO->dequeueTag($tag, $this->request->getSession()->getUser()))
            return new EmptyResponse();

        throw new JsonApiException("dequeue failed");
    }

    public function replaceRelatedResources(RequestInterface $request): ResponseInterface {
        if($request->relationship() != "label")
            throw new BadRequestException('You are not allowed to modify the relationship ' . $request->relationship());

        if(!$this->request->getSession()->isAuth("m"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $pubkey = $request->requestBody()->data()->first("label")->id();
        $labels = $this->libraryDBO->search(LibraryStore::LABEL_PUBKEY, 0, 1, $pubkey);
        if(sizeof($labels) == 0)
            throw new ResourceNotFoundException("label", $pubkey);

        $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $request->id());
        if(sizeof($albums) == 0)
            throw new ResourceNotFoundException("album", $request->id());

        $albums[0]["format"] = $albums[0]["size"];
        $albums[0]["pubkey"] = $pubkey;
        $this->editorDBO->insertUpdateAlbum($albums[0], null, null); // raises exception on error

        return new EmptyResponse();
    }
}
