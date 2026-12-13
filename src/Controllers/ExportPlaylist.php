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

use ZK\Engine\Formatter;
use ZK\Engine\RequestContext;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\PlaylistStore;
use ZK\Persistence\PlaylistEntry;
use ZK\Persistence\PlaylistObserver;

use ZK\UI\UICommon as UI;

class ExportPlaylist extends CommandTarget implements Controller {
    private static $actions = [
        [ "html", "emitHTML" ],
        [ "xml", "emitXML" ],
        [ "csv", "emitCSV" ],
        [ "json", "emitJSON" ],
    ];

    private $dj;
    private $airname;
    private $user;
    private $show;
    private $date;
    private $time;
    private $records;

    public function __construct(
        protected Formatter $formatter,
        protected RequestContext $requestContext,
        protected LibraryStore $libraryDBO,
        protected PlaylistStore $playlistDBO,
    ) {}

    public function processRequest() {
        // Ensure user has selected a playlist
        $playlist = intval($this->requestContext->getRequest()->getRequestParam("playlist") ?? 0);
        if($playlist == 0) {
            $referer = $this->requestContext->getRequest()->getServerParam("HTTP_REFERER");
            if($referer)
                $this->requestContext->getResponse()->doHttpRedirect($referer);

            return;
        }
        
        // Get the show and DJ information
        $row = $this->playlistDBO->getPlaylist($playlist, 1);
        if($row) {
            $this->airname = $row[4];
            $this->user = $row[5];
            if($row[4]) {
                $this->dj = $row[4];
            } else {
                $user = $this->libraryDBO->search(LibraryStore::PASSWD_NAME, 0, 1, $row[5]);
                $this->dj = $user[0]["realname"];
            }
        
            $this->show = $row[0];
            $this->date = $row[1];
            $this->time = $row[2];

            // Run the query to get the tracks
            $this->records = $this->playlistDBO->getTracks($playlist);
        }

        // Emit the result in the requested format
        $this->process($this->requestContext->getRequest()->getRequestParam("format"), null);
    }

    public function processLocal($action, $subaction) {
        $this->dispatchAction($action, self::$actions);
    }

    public function emitJSON() {
        $this->requestContext->getResponse()->doHttpRedirect(
               $this->requestContext->getRequest()->getBaseUrl() .
               "api/v1/playlist/" . $this->requestContext->getRequest()->getRequestParam("playlist")
        );
    }

    public function emitXML() {
        $response = $this->requestContext->getResponse();
        $response->addHeader("Content-type", "application/xml");
        $response->addHeader("Content-disposition", "attachment; filename=playlist.xml");

        $body = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        if(!$this->records ||
                !$this->airname && $this->user != $this->requestContext->getSession()->getUser())
            return;

        $body .= "<playlist>\n";
        $body .= "  <show name=\"$this->show\"\n";
        $body .= "        dj=\"".$this->dj."\"\n";
        $body .= "        date=\"$this->date\"/>\n";

        $observer = (new PlaylistObserver())->onComment(function($entry) use(&$break, &$body) {
            $body .= "  <comment>".htmlspecialchars(stripslashes($entry->getComment()))."</comment>\n";
            $break = false;
        })->onLogEvent(function($entry) use(&$break, &$body) {
            if(!$break) {
                $body .= "  <break/>\n";
                $break = true;
            }
        })->onSetSeparator(function($entry) use(&$break, &$body) {
            if(!$break) {
                $body .= "  <break/>\n";
                $break = true;
            }
        })->onSpin(function($entry) use(&$break, &$i, &$body) {
            $body .= "  <track>\n";
            $artist = $entry->getArtist();
            if($artist)
                $body .= "    <artist name=\"".htmlspecialchars(stripslashes($artist))."\"/>\n";
            $track = $entry->getTrack();
            if($track)
                $body .= "    <track name=\"".htmlspecialchars(stripslashes($track))."\"/>\n";
            $album = $entry->getAlbum();
            if($album)
                $body .= "    <album name=\"".htmlspecialchars(stripslashes($album))."\"/>\n";
            $label = $entry->getLabel();
            if($label)
                $body .= "    <label name=\"".htmlspecialchars(stripslashes($label))."\"/>\n";
            $tag = $entry->getTag();
            if($tag)
                $body .= "    <tag number=\"$tag\"/>\n";
            $body .= "    <sequence number=\"".$i++."\"/>\n";
            $body .= "  </track>\n";
            $break = false;
        });

        $i=1;
        $break = false;
        while($row = $this->records->fetch()) {
            $observer->observe(new PlaylistEntry($row));
        }
        $body .= "</playlist>\n";
        $response->setContent($body);
    }

    /**
     * extract the time component of a datetime string
     *
     * @param datetime string in IPlaylist::TIME_FORMAT_SQL format
     * @return time component on success; original input value otherwise
     */
    public static function extractTime($datetime) {
        if (!$datetime) return '';

        // yyyy-mm-dd hh:mm:ss
        if(strlen($datetime) == 19)
            $datetime = substr($datetime, 11, 8);
        return $datetime;
    }

    public function emitCSV() {
        $response = $this->requestContext->getResponse();
        $response->addHeader("Content-type", "application/csv");
        $response->addHeader("Content-disposition", "attachment; filename=playlist.csv");
    
        if(!$this->records ||
                !$this->airname && $this->user != $this->requestContext->getSession()->getUser())
            return;
    
        // emit the show info
        $body = "Show\n$this->show\n\n";
        $body .= "DJ\n$this->dj\n\n";
        $body .= "Date\n$this->date\n\n";
    
        // emit the tracks
        $body .= "Artist\tTrack\tAlbum\tTag\tLabel\tTimestamp\n";
        $observer = (new PlaylistObserver())->onSpin(function($entry) use(&$body) {
            $body .= ($entry->getTag() ? PlaylistEntry::swapNames($entry->getArtist()) : $entry->getArtist())."\t".
                 $entry->getTrack()."\t".
                 $entry->getAlbum()."\t".
                 $entry->getTag()."\t".
                 $entry->getLabel()."\t".
                 self::extractTime($entry->getCreated())."\n";
        });
        while($row = $this->records->fetch()) {
            $observer->observe(new PlaylistEntry($row));
        }
        $response->setContent($body);
    }
    
    public function emitHTML() {
        $response = $this->requestContext->getResponse();

        list($y,$m,$d) = explode("-", $this->date);
        $usLocale = $this->requestContext->getRequest()->isUsLocale();
        $dateSpec = $usLocale ? 'D M d, Y ' : 'D d M Y ';
        $displayDate = date($dateSpec, mktime(0,0,0,$m,$d,$y));
        $displayTime = $this->formatter->timeToLocale($this->time);

        $title = "Zookeeper playlist for $this->show, $displayDate";
        $body = <<<ENDDOC
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd">
<html>
<head>
<title>$title</title>
<style><!--
  td { font-family: verdana, arial, helvetica, sans-serif;
       font-size: 11px; }
  th { font-family: verdana, arial, helvetica, sans-serif;
       font-size: 11px;
       background: #cccccc; }
  .sub { font-family: verdana, arial, helvetica, sans-serif;
       font-size: 10px; }
-->
</style>
</head>
<body bgcolor="#ffffff">
ENDDOC;

        if(!$this->records ||
                !$this->airname && $this->user != $this->requestContext->getSession()->getUser()) {
            $body .= "<b>Sorry, the playlist you have requested does not exist.</b>\n";
            $body .= "</body>\n</html>\n";
            $response->setContent($body);
            return;
        }

        $body .= <<<TABDOC
    <table width="100%" border=0 cellpadding=2 cellspacing=2>
    <tr><td align=center>
      <table width="90%" cellpadding=2 cellspacing=2>
TABDOC;

        $body .= "    <tr><td valign=bottom align=left><h3>$this->show</h3></td>\n";
        $body .= "        <td valign=bottom align=right><h3>DJ: ".$this->dj."</h3></td>\n";
        $body .= "        <td valign=bottom align=right><h3>$displayDate / $displayTime</h3></td></tr>\n";


        $body .= <<<TABDOC2
      </TABLE>
    </TD></TR>
    <TR><TD ALIGN=CENTER>
      <TABLE CELLPADDING=2 WIDTH="90%">
        <TR><TH>Artist</TH><TH>Track</TH><TH COLSPAN=2>Album/Label</TH></TR>
TABDOC2;

        // Print the tracks
        $observer = (new PlaylistObserver())->onComment(function($entry) use(&$break, &$body) {
            $body .= "    <tr><td colspan=4>".UI::markdown($entry->getComment())."</td></tr>\n";
            $break = false;
        })->onLogEvent(function($entry) use(&$break, &$body) {
            if(!$break) {
                $body .= "    <tr><td colspan=4><hr size=2 noshade></td></tr>\n";
                $break = true;
            }
        })->onSetSeparator(function($entry) use(&$break, &$body) {
            if(!$break) {
                $body .= "    <tr><td colspan=4><hr size=2 noshade></td></tr>\n";
                $break = true;
            }
        })->onSpin(function($entry) use(&$break, &$body) {
            $body .= "    <tr><td align=left valign=top>".htmlentities($entry->getTag() ? PlaylistEntry::swapNames($entry->getArtist()) : $entry->getArtist()) . "</td><td align=left valign=top>" .
                 htmlentities($entry->getTrack()). "</td><td align=left>" .
                 htmlentities($entry->getAlbum()). "<br><font class=\"sub\">" .
                 htmlentities($entry->getLabel()). "</font></td><td align=right valign=top>";
            if($this->requestContext->getSession()->isAuth("u") && $entry->getTag())
                 $body .= htmlentities($entry->getTag());
            $body .= "</td></tr>\n";
            $break = false;
        });

        $break = false;
        while($row = $this->records->fetch()) {
            $observer->observe(new PlaylistEntry($row));
        }

	$body .= <<<TABDOC3
      </table>
    </td></tr>
    </table>
</body>
</html>
TABDOC3;

        $response->setContent($body);
    }
}
