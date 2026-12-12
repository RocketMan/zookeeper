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
use Enm\JsonApi\Model\Response\CreatedResponse;
use Enm\JsonApi\Model\Response\DocumentResponse;
use Enm\JsonApi\Model\Response\EmptyResponse;
use Enm\JsonApi\Model\Response\ResponseInterface;
use Enm\JsonApi\Server\RequestHandler\NoRelationshipFetchTrait;
use Enm\JsonApi\Server\RequestHandler\NoRelationshipModificationTrait;
use Enm\JsonApi\Server\RequestHandler\RequestHandlerInterface;


class Labels implements RequestHandlerInterface {
    use OffsetPaginationTrait;
    use NoRelationshipFetchTrait;
    use NoRelationshipModificationTrait;

    const API_VERSION = 1;

    const FIELDS = [ "name", "attention", "address", "city", "state",
                     "zip", "phone", "fax", "mailcount", "maillist",
                     "international", "pcreated", "modified", "url",
                     "email" ];

    private static $paginateOps = [
        "name" => [ LibraryStore::LABEL_NAME, null ],
        "match(name)" => [ -1, "labels" ],
    ];

    public function __construct(
        protected ClientRequest $request,
        protected LibraryStore $libraryDBO,
        protected ArtworkStore $imageDBO,
        protected EditorStore $editorDBO,
        protected ReviewStore $reviewDBO,
    ) {}

    public function fromRecord($rec) {
        $res = new JsonResource("label", $rec["pubkey"]);
        $res->links()->set(new Link("self", $this->request->getBaseUrl(Labels::class)."label/".$rec["pubkey"]));
        foreach(self::FIELDS as $field) {
            if(!key_exists($field, $rec))
                continue;

            switch($field) {
            case "international":
                $value = $rec[$field] == 'T';
                break;
            default:
                $value = $rec[$field];
                break;
            }
            $res->attributes()->set($field, $value);
        }
        return $res;
    }

    public function fromAttrs($attrs) {
        $label = [];

        foreach(Labels::FIELDS as $field)
            if($attrs->has($field))
                $label[$field] = $attrs->getOptional($field);

        // normalize label fields
        foreach(["name","attention","address","city","maillist"] as $field) {
            if(isset($label[$field]))
                $label[$field] = Albums::zkAlpha($label[$field], true);
        }

        return $label;
    }

    public function fetchResource(RequestInterface $request): ResponseInterface {
        $key = $request->id();
        $labels = $this->libraryDBO->search(LibraryStore::LABEL_PUBKEY, 0, 1, $key);
        if(sizeof($labels) == 0)
            throw new ResourceNotFoundException("label", $key);

        $label = $labels[0];
        $resource = $this->fromRecord($label);

        $document = new Document($resource);

        $response = new DocumentResponse($document);
        return $response;
    }

    protected function paginateCursor(RequestInterface $request): ResponseInterface {
        // pagination according to the cursor pagination profile
        // https://jsonapi.org/profiles/ethanresnick/cursor-pagination/

        if($request->hasFilter("name")) {
            $op = LibraryStore::OP_BY_NAME;
            $key = $request->filterValue("name");
        } else if($request->hasFilter("album.id")) {
            $op = LibraryStore::OP_BY_TAG;
            $key = $request->filterValue("album.id");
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

        $records = $this->libraryDBO->listLabels($op, $key, $limit);
        $result = [];
        foreach($records as $record) {
            $resource = $this->fromRecord($record);
            $result[] = $resource;
        }

        $document = new Document($result);

        $base = $this->request->getBaseUrl(Labels::class)."label?";
        $size = "&page%5Bprofile%5D=cursor&page%5Bsize%5D=$limit";

        $obj = $records[0];
        $prev = urlencode("{$obj["name"]}|{$obj["pubkey"]}");
        $document->links()->set(new Link("prev", "{$base}page%5Bbefore%5D={$prev}{$size}"));
        $document->links()->set(new Link("prevLine", "{$base}page%5Bprevious%5D={$prev}{$size}"));
        $document->links()->set(new Link("nextLine", "{$base}page%5Bnext%5D={$prev}{$size}"));

        $obj = $records[sizeof($records)-1];
        $next = urlencode("{$obj["name"]}|{$obj["pubkey"]}");
        $document->links()->set(new Link("next", "{$base}page%5Bafter%5D={$next}{$size}"));

        $response = new DocumentResponse($document);
        return $response;
    }

    public function fetchResources(RequestInterface $request): ResponseInterface {
        $profile = $request->hasPagination("profile")?
                   $request->paginationValue("profile"):"offset";
        switch($profile) {
        case "cursor":
            $response = $this->paginateCursor($request);
            break;
        case "offset":
            $response = $this->paginateOffset($request, self::$paginateOps, 0);
            break;
        default:
            throw new BadRequestException("unknown pagination profile '{$profile}'");
        }

        return $response;
    }

    public function createResource(RequestInterface $request): ResponseInterface {
        if(!$this->request->getSession()->isAuth("m"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $lr = $request->requestBody()->data()->first("label");
        $attrs = $lr->attributes();

        // try to find by name
        $name = Albums::zkAlpha($attrs->getRequired("name"), true);
        $rec = $this->libraryDBO->search(LibraryStore::LABEL_NAME, 0, 1, $name);
        if(sizeof($rec))
            throw new JsonApiException("label with this name already exists");

        $label = $this->fromAttrs($attrs);
        $label["pubkey"] = 0;
        $label["foreign"] = $label["international"] ?? false;

        $this->editorDBO->insertUpdateLabel($label); // raises exception on error
        return new CreatedResponse($this->request->getBaseUrl(Labels::class)."label/{$label['pubkey']}");
    }

    public function patchResource(RequestInterface $request): ResponseInterface {
        if(!$this->request->getSession()->isAuth("m"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $key = $request->id();
        if(empty($key))
            throw new BadRequestException("must specify id");

        $rec = $this->libraryDBO->search(LibraryStore::LABEL_PUBKEY, 0, 1, $key);
        if(sizeof($rec) == 0)
            throw new ResourceNotFoundException("label", $key);
        $label = $rec[0];

        $lr = $request->requestBody()->data()->first("label");
        $attrs = $lr->attributes();

        if($attrs->has("name")) {
            // check for duplicate name
            $name = Albums::zkAlpha($attrs->getRequired("name"), true);
            $alt = $this->libraryDBO->search(LibraryStore::LABEL_NAME, 0, 10, $name);
            if(sizeof($alt) > 1 || sizeof($alt) && $alt[0]["pubkey"] != $key)
                throw new JsonApiException("label with this name already exists");
        }

        $label = array_merge($label, $this->fromAttrs($attrs));
        $label["foreign"] = $label["international"];

        $this->editorDBO->insertUpdateLabel($label); // raises exception on error
        return new EmptyResponse();
    }

    public function deleteResource(RequestInterface $request): ResponseInterface {
        if(!$this->request->getSession()->isAuth("m"))
            throw new UnauthorizedRequestException("Operation requires authentication");

        $key = $request->id();
        if(empty($key))
            throw new BadRequestException("must specify id");

        $this->editorDBO->deleteLabel($key);

        return new EmptyResponse();
    }
}
