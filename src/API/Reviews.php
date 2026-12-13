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

namespace ZK\API;

use ZK\Engine\Engine;
use ZK\Persistence\ArtworkStore;
use ZK\Persistence\DJStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\ReviewStore;

use Enm\JsonApi\Exception\BadRequestException;
use Enm\JsonApi\Exception\JsonApiException;
use Enm\JsonApi\Exception\NotAllowedException;
use Enm\JsonApi\Exception\ResourceNotFoundException;
use Enm\JsonApi\Model\Document\Document;
use Enm\JsonApi\Model\Document\DocumentInterface;
use Enm\JsonApi\Model\Request\RequestInterface;
use Enm\JsonApi\Model\Response\CreatedResponse;
use Enm\JsonApi\Model\Resource\JsonResource;
use Enm\JsonApi\Model\Resource\Link\Link;
use Enm\JsonApi\Model\Resource\Relationship\Relationship;
use Enm\JsonApi\Model\Response\DocumentResponse;
use Enm\JsonApi\Model\Response\EmptyResponse;
use Enm\JsonApi\Model\Response\ResponseInterface;
use Enm\JsonApi\Server\RequestHandler\NoRelationshipModificationTrait;
use Enm\JsonApi\Server\RequestHandler\NoResourceFetchTrait;
use Enm\JsonApi\Server\RequestHandler\RequestHandlerInterface;


class Reviews implements RequestHandlerInterface {
    use OffsetPaginationTrait;
    use NoRelationshipModificationTrait;

    const API_VERSION = 1;

    const FIELDS = [ "airname", "published", "date", "review" ];

    const LINKS_NONE = 0;
    const LINKS_ALBUM = 1;
    const LINKS_ALBUM_TRACKS = 2;
    const LINKS_REVIEW_BODY = 4;
    const LINKS_ALL = ~0;

    private static $paginateOps = [
        "match(review)" => [ -1, "reviews" ],
    ];

    public function __construct(
        protected ClientRequest $request,
        protected Albums $albums,
        protected Labels $labels,
        protected ArtworkStore $imageDBO,
        protected LibraryStore $libraryDBO,
        protected DJStore $djDBO,
        protected ReviewStore $reviewDBO,
    ) {}

    /*
     * This method is static to avoid a circular dependency, as
     * Albums references this method.
     *
     * This necessitates the caller's passing in baseUrl.
     */
    public static function fromRecord($rec, $baseUrl) {
        $res = new JsonResource("review", $rec["id"]);
        $res->links()->set(new Link("self", "{$baseUrl}review/{$rec['id']}"));
        foreach(self::FIELDS as $field) {
            switch($field) {
            case "date":
                $value = substr($rec["reviewed"] ?? $rec["created"], 0, 10);
                break;
            case "airname":
                $value = $rec["airname"] ?? $rec["realname"];
                break;
            case "published":
                $value = !($rec["private"] ?? false);
                break;
            default:
                if(!array_key_exists($field, $rec))
                    continue 2;
                $value = $rec[$field];
                break;
            }
            $res->attributes()->set($field, $value);
        }
        return $res;
    }

    public function fromArray(array $records, $flags = self::LINKS_NONE) {
        $result = [];
        $wantsAlbum = $flags & self::LINKS_ALBUM;
        $wantsReview = $flags & self::LINKS_REVIEW_BODY;
        foreach($records as $record) {
            if(empty($record["review"]) && $wantsReview) {
                $reviews = $this->reviewDBO->getReviews($record["id"], 1, "", $this->request->getSession()->isAuth("u"), 1);
                $record["review"] = $reviews[0]["review"];
            }
            $resource = self::fromRecord($record, $this->request->getBaseUrl(Reviews::class));
            $result[] = $resource;

            if($wantsAlbum) {
                // full text reviews album info is incomplete;
                // fetch if the caller has requested it
                $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $record["tag"]);
                $aflags = Albums::LINKS_LABEL;
                if($flags & self::LINKS_ALBUM_TRACKS)
                    $aflags |= Albums::LINKS_TRACKS;
                $res = $this->albums->fromArray($albums, $aflags)[0];
            } else
                $res = $this->albums->fromRecord($record, false);

            $relation = new Relationship("album", $res);
            $relation->links()->set(new Link("related", $this->request->getBaseUrl(Reviews::class)."review/{$record["id"]}/album"));
            $relation->links()->set(new Link("self", $this->request->getBaseUrl(Reviews::class)."review/{$record["id"]}/relationships/album"));
            $relation->metaInformation()->set("album", $res->attributes()->getOptional("album"));
            $relation->metaInformation()->set("artist", $res->attributes()->getOptional("artist"));
            $resource->relationships()->set($relation);
        }
        return $result;
    }

    public function fetchResource(RequestInterface $request): ResponseInterface {
        $key = $request->id();
        $reviews = $this->reviewDBO->getReviews($key, 1, "", $this->request->getSession()->isAuth("u"), 1);

        if(sizeof($reviews) == 0)
            throw new ResourceNotFoundException("review", $key);

        $flags = self::LINKS_ALBUM;
        if($request->requestsInclude("album") &&
                $request->requestsField("album", "tracks"))
            $flags |= self::LINKS_ALBUM_TRACKS;

        $resource = $this->fromArray($reviews, $flags)[0];

        $document = new Document($resource);

        $response = new DocumentResponse($document);
        return $response;
    }

    public function fetchResources(RequestInterface $request): ResponseInterface {
        $flags = self::LINKS_NONE;
        if($request->requestsInclude("album"))
            $flags |= self::LINKS_ALBUM;
        if($request->requestsField("album", "tracks"))
            $flags |= self::LINKS_ALBUM_TRACKS;
        if($request->requestsField("review", "review"))
            $flags |= self::LINKS_REVIEW_BODY;
        return $this->paginateOffset($request, self::$paginateOps, $flags);
    }

    public function fetchRelationship(RequestInterface $request): ResponseInterface {
        $key = $request->id();
        $reviews = $this->reviewDBO->getReviews($key, 1, "", $this->request->getSession()->isAuth("u"), 1);

        if(sizeof($reviews) == 0)
            throw new ResourceNotFoundException("review", $key);

        switch($request->relationship()) {
        case "album":
            $albums = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $reviews[0]['tag']);
            if(sizeof($albums)) {
                $aflags = Albums::LINKS_LABEL;
                if($request->requestsField("album", "tracks"))
                    $aflags |= Albums::LINKS_TRACKS;
                $res = $this->albums->fromArray($albums, $aflags)[0];
            }
            break;
        case "relationships":
            throw new BadRequestException("unspecified relationship");
        default:
            throw new BadRequestException('You are not allowed to fetch the relationship ' . $request->relationship());
        }        

        $document = new Document($res);
        if($request->requestsAttributes())
            $document->links()->set(new Link("self", $this->request->getBaseUrl(Reviews::class)."review/$key/".$request->relationship()));
        else {
            $document->links()->set(new Link("self", $this->request->getBaseUrl(Reviews::class)."review/$key/relationships/".$request->relationship()));
            $document->links()->set(new Link("related", $this->request->getBaseUrl(Reviews::class)."review/$key/".$request->relationship()));
        }

        $response = new DocumentResponse($document);
        return $response;
    }

    public function createResource(RequestInterface $request): ResponseInterface {
        $review = $request->requestBody()->data()->first("review");
        $tag = $review->relationships()->get("album")->related()->first("album")->id();
        $album = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);
        if(sizeof($album) == 0)
            throw new ResourceNotFoundException("album", $tag);

        $user = $this->request->getSession()->getUser();
        $attrs = $review->attributes();
        $an = $attrs->getRequired("airname");
        $airname = $this->djDBO->getAirname($an);
        if(!$airname) {
            // airname does not exist; try to create it
            $success = $this->djDBO->insertAirname(mb_substr($an, 0, DJStore::MAX_AIRNAME_LENGTH), $user);
            if(!$success)
                throw new JsonApiException("Cannot create airname $an");

            $airname = $this->djDBO->lastInsertId();
        }

        $private = $attrs->getOptional("published", true) ? 0 : 1;
        $review = $attrs->getRequired("review");

        $reviews = $this->reviewDBO->getReviews($tag, 1, $user, 0);
        if(sizeof($reviews))
            throw new NotAllowedException("review already exists, use PATCH");

        if($this->reviewDBO->insertReview($tag, $private, $airname, $review, $user))
            return new CreatedResponse($this->request->getBaseUrl(Reviews::class)."review/{$this->reviewDBO->lastInsertId()}");

        throw new \Exception("creation failed");
    }

    public function patchResource(RequestInterface $request): ResponseInterface {
        $review = $request->requestBody()->data()->first("review");
        $tag = $review->relationships()->get("album")->related()->first("album")->id();
        $album = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);
        if(sizeof($album) == 0)
            throw new ResourceNotFoundException("album", $tag);

        $user = $this->request->getSession()->getUser();
        $attrs = $review->attributes();
        $an = $attrs->getRequired("airname");
        $airname = $this->djDBO->getAirname($an);
        if(!$airname) {
            // airname does not exist; try to create it
            $success = $this->djDBO->insertAirname(mb_substr($an, 0, DJStore::MAX_AIRNAME_LENGTH), $user);
            if(!$success)
                throw new JsonApiException("Cannot create airname $an");

            $airname = $this->djDBO->lastInsertId();
        }

        $private = $attrs->getOptional("published", true) ? 0 : 1;
        $review = $attrs->getRequired("review");

        $reviews = $this->reviewDBO->getReviews($tag, 1, $user, 0);
        if(!sizeof($reviews))
            throw new NotAllowedException("review does not exist, use POST");

        if($this->reviewDBO->updateReview($tag, $private, $airname, $review, $user))
            return new EmptyResponse();

        throw new \Exception("update failed");
    }

    public function deleteResource(RequestInterface $request): ResponseInterface {
        $session = $this->request->getSession();
        if(!$session->isAuth("u"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $key = $request->id();
        $reviews = $this->reviewDBO->getReviews($key, 1, "", $this->request->getSession()->isAuth("u"), 1);

        if(sizeof($reviews) == 0)
            throw new ResourceNotFoundException("review", $key);

        $user = $session->getUser();
        if($user != $reviews[0]["user"])
            throw new NotAllowedException("only review owner may delete");

        $this->reviewDBO->deleteReview($reviews[0]["tag"], $user);

        return new EmptyResponse();
    }
}
