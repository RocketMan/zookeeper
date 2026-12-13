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

namespace ZK\Persistence\Impl;

use Psr\Log\LoggerInterface;

use ZK\Engine\Config;
use ZK\Engine\RequestContext;
use ZK\Persistence\ArtworkStore;
use ZK\Persistence\EditorStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\PlaylistEntry;

/**
 * Library Editor operations
 */
class EditorImpl extends DBO implements EditorStore {
    use AuditTrait;

    public function __construct(
        protected Config $config,
        protected ArtworkStore $imageDBO,
        protected LibraryStore $libraryDBO,
        protected LoggerInterface $logger,
        protected PDO $pdo,
        protected PDOFactory $pdoFactory,
        protected RequestContext $requestContext,
    ) {
        parent::__construct($pdo);
    }

    protected function getLogger(): LoggerInterface {
        return $this->logger;
    }

    private function getNextTag() {
        $query = "SELECT MAX(tag) FROM albumvol";
        $stmt = $this->prepare($query);
        $stmt->execute();
        $row = $stmt->fetch();
        $next = floor($row[0] / 10) + 1;
        for($sum = 0, $temp = $next;$temp;$temp = floor($temp/10))
           $sum += $temp % 10;
        return (int)($next * 10 + $sum % 10);
    }
    
    private function getNextPubkey() {
        $query = "SELECT MAX(pubkey) FROM publist";
        $stmt = $this->prepare($query);
        $stmt->execute();
        $row = $stmt->fetch();
        $next = $row[0] + 1;
        return $next;
    }
    
    public function insertUpdateAlbum(&$album, $tracks, $label) {
        switch($album["location"]) {
        case LibraryStore::LOCATION_STORAGE:
            break;
        case LibraryStore::LOCATION_IN_REVIEW:
            $oa = $album['tag'] ? $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $album['tag']) : [];
            $album['bin'] = count($oa) && $oa[0]['location'] == LibraryStore::LOCATION_IN_REVIEW ? $oa[0]['bin'] : $this->requestContext->getSession()->getUser();
            break;
        default:
            $album['bin'] = '';
            break;
        }
    
        $name = $label && array_key_exists("name", $label) ?
            mb_substr(trim($label["name"]), 0, PlaylistEntry::MAX_FIELD_LENGTH) : null;

        $newLabel = $name && empty($label["pubkey"]);

        // Label
        $this->adviseLock(1); // lock labels
        try {
            if($newLabel) {
                $label["pubkey"] = $this->getNextPubkey();
                $query = "INSERT INTO publist " .
                        "(pubkey, name, attention, address, " .
                        "city, state, zip, international, phone, " .
                        "fax, email, url, mailcount, maillist, " .
                        "pcreated, modified) VALUES " .
                        "(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, " .
                        "now(), now())";
                $stmt = $this->prepare($query);
                $stmt->bindValue(1, $label["pubkey"]);
                $stmt->bindValue(2, $name);
                $stmt->bindValue(3, $label["attention"] ?? "");
                $stmt->bindValue(4, $label["address"] ?? "");
                $stmt->bindValue(5, $label["city"] ?? "");
                $stmt->bindValue(6, $label["state"] ?? "");
                $stmt->bindValue(7, $label["zip"] ?? "");
                $stmt->bindValue(8, ($label["foreign"] ?? false)?"T":"F");
                $stmt->bindValue(9, $label["phone"] ?? "");
                $stmt->bindValue(10, $label["fax"] ?? "");
                $stmt->bindValue(11, $label["email"] ?? "");
                $stmt->bindValue(12, $label["url"] ?? "");
                $stmt->bindValue(13, (int)($label["mailcount"] ?? 0));
                $stmt->bindValue(14, $label["maillist"] ?? "");
            } else if($label && array_key_exists("name", $label)) {
                $query = "UPDATE publist SET name=?, attention=?, " .
                         "address=?, city=?, state=?, zip=?, international=?, " .
                         "phone=?, fax=?, email=?, url=?, mailcount=?, " .
                         "maillist=?, modified=now() WHERE pubkey=?";
                $stmt = $this->prepare($query);
                $stmt->bindValue(1, $name);
                $stmt->bindValue(2, $label["attention"]);
                $stmt->bindValue(3, $label["address"]);
                $stmt->bindValue(4, $label["city"]);
                $stmt->bindValue(5, $label["state"]);
                $stmt->bindValue(6, $label["zip"]);
                $stmt->bindValue(7, $label["foreign"]?"T":"F");
                $stmt->bindValue(8, $label["phone"]);
                $stmt->bindValue(9, $label["fax"]);
                $stmt->bindValue(10, $label["email"]);
                $stmt->bindValue(11, $label["url"]);
                $stmt->bindValue(12, (int)$label["mailcount"]);
                $stmt->bindValue(13, $label["maillist"]);
                $stmt->bindValue(14, $label["pubkey"]);
            } else if(empty($album["tag"])) {
                $query = "UPDATE publist SET modified=now() WHERE pubkey=?";
                $stmt = $this->prepare($query);
                $stmt->bindValue(1, $album["pubkey"]);
            }

            //echo "DEBUG: query=$query<BR>";

            if(isset($query)) {
                if (!$stmt->execute())
                    throw new \Exception("label "
                            . ($newLabel ? "creation" : "update")
                            . " failed");

                if(empty($album["pubkey"]))
                    $album["pubkey"] = $label["pubkey"];
            }
        } finally {
            $this->adviseUnlock(1); // unlock labels
        }

        // Album
        $title = trim($album["album"]);
        $artist = trim($album["artist"]);
        $iscoll = "0";
        if(empty($album["location"]))
            $album["location"] = "L";
        if(array_key_exists("coll", $album) && $album["coll"]) {
            $artist = "[coll]: $title";
            $iscoll = "1";
        }

        $title = mb_substr($title, 0, PlaylistEntry::MAX_FIELD_LENGTH);
        $artist = mb_substr($artist, 0, PlaylistEntry::MAX_FIELD_LENGTH);
    
        $newAlbum = empty($album["tag"]);
    
        $this->adviseLock(2); // lock albums
        try {
            if($newAlbum) {
                $album["tag"] = $this->getNextTag();
                $query = "INSERT INTO albumvol (tag, artist, " .
                        "album, category, medium, size, location, bin, " .
                        "iscoll, pubkey, created, updated) VALUES (?, ?, " .
                        "?, ?, ?, ?, ?, ?, ?, ?, now(), now())";
                $stmt = $this->prepare($query);
                $stmt->bindValue(1, $album["tag"]);
                $stmt->bindValue(2, $artist);
                $stmt->bindValue(3, $title);
                $stmt->bindValue(4, $album["category"]);
                $stmt->bindValue(5, $album["medium"]);
                $stmt->bindValue(6, $album["format"]);
                $stmt->bindValue(7, $album["location"]);
                $stmt->bindValue(8, $album["bin"]);
                $stmt->bindValue(9, $iscoll);
                $stmt->bindValue(10, $album["pubkey"]);
            } else {
                $hasPubKey = array_key_exists("pubkey", $album);
                $query = "UPDATE albumvol SET artist=?, " .
                         "album=?, category=?, medium=?, " .
                         "size=?, location=?, bin=?, iscoll=?, " .
                         ($hasPubKey?"pubkey=?, ":"") .
                         "updated=now() WHERE tag=?";
                $stmt = $this->prepare($query);
                $i=1;
                $stmt->bindValue($i++, $artist);
                $stmt->bindValue($i++, $title);
                $stmt->bindValue($i++, $album["category"]);
                $stmt->bindValue($i++, $album["medium"]);
                $stmt->bindValue($i++, $album["format"]);
                $stmt->bindValue($i++, $album["location"]);
                $stmt->bindValue($i++, $album["bin"]);
                $stmt->bindValue($i++, $iscoll);
                if($hasPubKey)
                    $stmt->bindValue($i++, $album["pubkey"]);
                $stmt->bindValue($i++, $album["tag"]);
            }
            //echo "DEBUG: query=$query, pubkey=".$album["pubkey"]."<BR>\n";
            if (!$stmt->execute())
                throw new \Exception("album "
                        . ($newAlbum ? "creation" : "update")
                        . " failed");
        } finally {
            $this->adviseUnlock(2); // unlock albums
        }

        // Tracks
        if(!is_null($tracks)) {
            // We delete from both tracknames and colltracknames
            // because someone could have toggled the 'compilation'
            // checkbox; this ensures no stale track names remain
            // in the other table.
            $query = "DELETE FROM colltracknames WHERE tag=?";
            $stmt = $this->prepare($query);
            $stmt->bindValue(1, $album["tag"]);
            $stmt->execute();
            $query = "DELETE FROM tracknames WHERE tag=?";
            $stmt = $this->prepare($query);
            $stmt->bindValue(1, $album["tag"]);
            $stmt->execute();

            $query = $iscoll ?
                "INSERT INTO colltracknames (tag, seq, track, url, duration, artist) VALUES (?, ?, ?, ?, ?, ?)" :
                "INSERT INTO tracknames (tag, seq, track, url, duration) VALUES (?, ?, ?, ?, ?)";
            $stmt = $this->prepare($query);
            $stmt->bindValue(1, $album["tag"]);

            foreach($tracks as $seq => $trackRow) {
                $trackName = mb_substr(trim($trackRow['track']), 0, PlaylistEntry::MAX_FIELD_LENGTH);
                $trackUrl = trim($trackRow['url'] ?? "");
                $duration = $trackRow['duration'] ?? null;
                if($duration) {
                    // If we give just m:s, MySQL assumes h:m
                    while(substr_count($duration, ':') < 2)
                        $duration = '0:' . $duration;
                }

                $stmt->bindValue(2, $seq);
                $stmt->bindValue(3, $trackName);
                $stmt->bindValue(4, $trackUrl);
                $stmt->bindValue(5, $duration);
                if ($iscoll)
                    $stmt->bindValue(6, mb_substr(trim($trackRow["artist"]), 0, PlaylistEntry::MAX_FIELD_LENGTH));

                $stmt->execute();
            }
        }

        $this->audit($newAlbum ? AuditAction::Insert : AuditAction::Update,
                        $album["tag"],
                        "tag={$album["tag"]}, title=\"{$album["album"]}\"");
    }
    
    public function insertUpdateLabel(&$label) {
        $newLabel = $label && !$label["pubkey"];

        // Label
        $this->adviseLock(1); // lock labels
        try {
            if($newLabel) {
                $label["pubkey"] = $this->getNextPubkey();
                $query = "INSERT INTO publist " .
                        "(pubkey, name, attention, address, " .
                        "city, state, zip, international, phone, " .
                        "fax, email, url, mailcount, maillist, " .
                        "pcreated, modified) VALUES " .
                        "(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, " .
                        "now(), now())";
                $stmt = $this->prepare($query);
                $stmt->bindValue(1, $label["pubkey"]);
                $stmt->bindValue(2, trim($label["name"]));
                $stmt->bindValue(3, $label["attention"] ?? "");
                $stmt->bindValue(4, $label["address"] ?? "");
                $stmt->bindValue(5, $label["city"] ?? "");
                $stmt->bindValue(6, $label["state"] ?? "");
                $stmt->bindValue(7, $label["zip"] ?? "");
                $stmt->bindValue(8, ($label["foreign"] ?? false)?"T":"F");
                $stmt->bindValue(9, $label["phone"] ?? "");
                $stmt->bindValue(10, $label["fax"] ?? "");
                $stmt->bindValue(11, $label["email"] ?? "");
                $stmt->bindValue(12, $label["url"] ?? "");
                $stmt->bindValue(13, (int)($label["mailcount"] ?? 0));
                $stmt->bindValue(14, $label["maillist"] ?? "");
            } else if($label) {
                $query = "UPDATE publist SET name=?, attention=?, " .
                         "address=?, city=?, state=?, zip=?, international=?, " .
                         "phone=?, fax=?, email=?, url=?, mailcount=?, " .
                         "maillist=?, modified=now() WHERE pubkey=?";
                $stmt = $this->prepare($query);
                $stmt->bindValue(1, trim($label["name"]));
                $stmt->bindValue(2, $label["attention"]);
                $stmt->bindValue(3, $label["address"]);
                $stmt->bindValue(4, $label["city"]);
                $stmt->bindValue(5, $label["state"]);
                $stmt->bindValue(6, $label["zip"]);
                $stmt->bindValue(7, $label["foreign"]?"T":"F");
                $stmt->bindValue(8, $label["phone"]);
                $stmt->bindValue(9, $label["fax"]);
                $stmt->bindValue(10, $label["email"]);
                $stmt->bindValue(11, $label["url"]);
                $stmt->bindValue(12, (int)$label["mailcount"]);
                $stmt->bindValue(13, $label["maillist"]);
                $stmt->bindValue(14, $label["pubkey"]);
            }
    
            //echo "DEBUG: query=$query<BR>";
            if(isset($query) && !$stmt->execute())
                throw new \Exception("label "
                        . ($newLabel ? "creation" : "update")
                        . " failed");
        } finally {
            $this->adviseUnlock(1); // unlock labels
        }
    }

    public function deleteAlbum($tag) {
        // use a fresh connection so we don't adversely affect
        // anything else by changing the attributes, etc.
        $pdo = $this->pdoFactory->create();
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->beginTransaction();

        try {
            $query = "SELECT artist, album FROM albumvol WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $album = $stmt->executeAndFetch();
            if(!$album)
                throw new \Exception("album does not exist");

            $query = "SELECT count(*) c FROM reviews WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $result = $stmt->executeAndFetch();
            if($result['c'])
                throw new \Exception("album has reviews");

            $query = "SELECT count(*) c FROM currents WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $result = $stmt->executeAndFetch();
            if($result['c'])
                throw new \Exception("album has been in the a-file");

            $query = "SELECT count(*) c FROM plays WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $result = $stmt->executeAndFetch();
            if($result['c'])
                throw new \Exception("album has charted");

            $this->audit(AuditAction::Delete, $tag, "title=\"{$album['album']}\", artist=\"{$album['artist']}\"");

            $query = "DELETE FROM tagqueue WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $stmt->execute();

            $query = "DELETE FROM tracknames WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $stmt->execute();

            $query = "DELETE FROM colltracknames WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $stmt->execute();

            $query = "DELETE FROM albumvol WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $stmt->execute();

            $this->imageDBO->deleteAlbumArt($tag);

            // any spins which reference this album will already have
            // a private copy of the artist/album/label name; all that
            // remains is to remove the link to the album
            $query = "UPDATE tracks SET tag = NULL WHERE tag = ?";
            $stmt = $pdo->prepare($query);
            $stmt->bindValue(1, $tag);
            $stmt->execute();

            // if we made it this far, success!
            $pdo->commit();
        } catch(\Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function deleteLabel($pubkey) {
        $query = "SELECT count(*) c FROM publist WHERE pubkey = ?";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $pubkey);
        $result = $stmt->executeAndFetch();
        if($result['c'] == 0)
            throw new \Exception("label does not exist");

        $query = "SELECT count(*) c FROM albumvol WHERE pubkey = ?";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $pubkey);
        $result = $stmt->executeAndFetch();
        if($result['c'])
            throw new \Exception("label has albums");

        $query = "DELETE FROM publist WHERE pubkey = ?";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $pubkey);
        return $stmt->execute();
    }

    public function enqueueTag($tag, $user) {
        $query = "INSERT INTO tagqueue (user, tag, keyed) values (?, ?, now())";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $user);
        $stmt->bindValue(2, $tag);
        return $stmt->execute();
    }
    
    public function dequeueTag($tag, $user) {
        $query = "DELETE FROM tagqueue WHERE user=? and tag=?";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $user);
        $stmt->bindValue(2, $tag);
        return $stmt->execute();
    }

    public function getNumQueuedTags($user) {
        $count = 0;
        $query = "SELECT count(*) FROM tagqueue WHERE user=?";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $user);
        if($stmt->execute()) {
            $row = $stmt->fetch();
            $count = $row[0];
        }
        return $count;
    }

    public function getQueuedTags($user) {
        $query = "SELECT * FROM tagqueue t " .
                 "LEFT JOIN albumvol a ON t.tag = a.tag " .
                 "WHERE user=? ORDER BY keyed";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $user);
        return $stmt->iterate();
    }

    public function setLocation($tag, $location, $bin=null) {
        $query = "UPDATE albumvol SET location = ?, " .
                 "updated = now(), bin = ? WHERE tag = ?";
        $stmt = $this->prepare($query);
        $stmt->bindValue(1, $location);
        $stmt->bindValue(2, $bin);
        $stmt->bindValue(3, $tag);
        return $stmt->execute();
    }
}
