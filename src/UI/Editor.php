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

use ZK\Controllers\API;

use ZK\Engine\Config;
use ZK\Engine\RequestContext;
use ZK\Engine\Zookeeper;
use ZK\Persistence\ArtworkStore;
use ZK\Persistence\EditorStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\PlaylistEntry;

use ZK\UI\UICommon as UI;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\RequestOptions;
use Psr\Log\LoggerInterface;

class Editor extends MenuItem {
    const DISCOGS_BASE = "https://www.discogs.com";
    const DISCOGS_SEARCH = "https://api.discogs.com/database/search";

    // tagFont[digit][col][row]
    private static $tagFont = [
        [ [ 0xc9, 0xba, 0xc8 ],    // 0
          [ 0xcd, 0x20, 0xcd ],
          [ 0xbb, 0xba, 0xbc ]
        ],
        [ [ 0xb7, 0xba, 0xd0 ]     // 1
        ],
        [ [ 0xd5, 0xc9, 0xc8 ],    // 2
          [ 0xcd, 0xcd, 0xcd ],
          [ 0xbb, 0xbc, 0xcd ]
        ],
        [ [ 0xd5, 0x20, 0xd4 ],    // 3
          [ 0xcd, 0xcd, 0xcd ],
          [ 0xbb, 0xb9, 0xbc ]
        ],
        [ [ 0xd6, 0xc8, 0x20 ],    // 4
          [ 0x20, 0xcd, 0x20 ],
          [ 0xb7, 0xce, 0xd0 ]
        ],
        [ [ 0xc9, 0xc8, 0xd4 ],    // 5
          [ 0xcd, 0xcd, 0xcd ],
          [ 0x20, 0xbb, 0xbc ]
        ],
        [ [ 0xc9, 0xcc, 0xc8 ],    // 6
          [ 0xcd, 0xcd, 0xcd ],
          [ 0x20, 0xbb, 0xbc ]
        ],
        [ [ 0xd5, 0x20, 0x20 ],    // 7
          [ 0xcd, 0x20, 0x20 ],
          [ 0xbb, 0xba, 0xd0 ]
        ],
        [ [ 0xc9, 0xcc, 0xc8 ],    // 8
          [ 0xcd, 0xcd, 0xcd ],
          [ 0xbb, 0xb9, 0xbc ]
        ],
        [ [ 0xc9, 0xc8, 0x20 ],    // 9
          [ 0xcd, 0xcd, 0xcd ],
          [ 0xbb, 0xb9, 0xbc ]
        ]
    ];

    private static $boxToUTF8 = [
        "\xb7" => "\xe2\x95\x96", // "\u{2556}",
        "\xb9" => "\xe2\x95\xa3", // "\u{2563}",
        "\xba" => "\xe2\x95\x91", // "\u{2551}",
        "\xbb" => "\xe2\x95\x97", // "\u{2557}",
        "\xbc" => "\xe2\x95\x9d", // "\u{255d}",
        "\xc8" => "\xe2\x95\x9a", // "\u{255a}",
        "\xc9" => "\xe2\x95\x94", // "\u{2554}",
        "\xcc" => "\xe2\x95\xa0", // "\u{2560}",
        "\xcd" => "\xe2\x95\x90", // "\u{2550}",
        "\xce" => "\xe2\x95\xac", // "\u{256c}",
        "\xd0" => "\xe2\x95\xa8", // "\u{2568}",
        "\xd4" => "\xe2\x95\x98", // "\u{2558}",
        "\xd5" => "\xe2\x95\x92", // "\u{2552}",
        "\xd6" => "\xe2\x95\x93", // "\u{2553}",
    ];

    private static $charset = [
        "UTF-8" => UI::CHARSET_UTF8,
        "LATIN-1" => UI::CHARSET_LATIN1,
        "ASCII" => UI::CHARSET_ASCII,
    ];

    private static $printStatus = [
        "none" => "",
        "connecting-to-device" => "",
        "offline" => "The printer is not responding",
        "marker-supply-low" => "Low ink",
        "marker-supply-empty" => "Out of ink",
        "toner-low" => "Low toner",
        "toner-empty" => "Out of toner",
        "media-low" => "Geting low on labels!",
        "media-empty" => "Out of labels!",
        "media-needed" => "More labels needed!",
        "media-jam" => "Paper jam!",
        "timed-out" => "The printer is not responding",
    ];

    private static $printStatusSuffixes = [ "-warn", "-error", "-report" ];
    
    private $editorPanels = [
         "search"=>    ["panelSearch", "details"],
         "details"=>   ["panelDetails", "label"],
         "label"=>     ["panelLabel", "ldetails"],
         "ldetails"=>  ["panelLDetails", "tracks"],
         "tracks"=>    ["panelTracks", "search"],
         ""=>          ["panelNull", "search"]
    ];

    private $tagQPanels = [
         "select"=>    ["queueList", "form"],
         "form"=>      ["queueForm", "print"],
         "print"=>     ["queuePlace", "confirm"],
         "confirm"=>   ["queueConfirm", "select"],
         ""=>          ["panelNull", "select"]
    ];
    
    private $limit = 14;
    private $tracksPerPage = 15;
    private $nextTrack;

    private $subaction;
    private $seq;
    private $emitted = [];
    private $queryParams;
    private $postParams;
    private $requestParams;
    private $albumAdded;
    private $albumUpdated;
    private $tagPrinted;
    private $printConfig;
    private $discogsConfig;

    public function emitQueueHook($session) {
        if($this->editorDBO->getNumQueuedTags($session->getUser()))
            echo "<P>You have <A HREF=\"?action=editor&amp;subaction=tagq\" CLASS=\"nav\">tags queued for printing</A>.</P>";
    }

    private static function isEmpty($var) {
        return !isset($var) || strlen(trim($var)) === 0;
    }

    public function __construct(
        protected Config $config,
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
        protected DeepStorage $deepStorage,
        protected EditorStore $editorDBO,
        protected ArtworkStore $imageDBO,
        protected LibraryStore $libraryDBO,
        protected LoggerInterface $logger,
        protected Zookeeper $theApp,
    ) {
        parent::__construct($requestContext, $templateFactory);

        $this->printConfig = $config->get('label_printer');
    }

    public function getSubactions($action): array {
        $subactions = parent::getSubactions($action);
        // remove tagQueue subaction if no tags are queued
        if(!$this->editorDBO->getNumQueuedTags($this->requestContext->getSession()->getUser()))
            array_pop($subactions);
        return $subactions;
    }

    protected function withRequestParams(bool $newInstance = true): static {
        $copy = $newInstance ? clone $this : $this;

        $request = $copy->requestContext->getRequest();
        $copy->queryParams = $request->getQueryParams();
        $copy->postParams = $request->getPostParams();
        $copy->requestParams = array_merge($copy->queryParams, $copy->postParams);
        $copy->seq = $request->getRequestParam("seq", "");
        $copy->nextTrack = $request->getRequestParam("nextTrack");

        return $copy;
    }

    public function process($action, $subaction) {
        // capture temporal request parameters
        $this->withRequestParams(false)->processLocal($action, $subaction);
    }
    
    public function processLocal($action, $subaction) {
        if($this->requestContext->getSession()->isAuth("m")) {
            switch($subaction) {
            case "prefill":
                echo $this->prefillTracks();
                return;
            case "status":
                echo $this->getPrintStatus();
                return;
            }
        }

        if(substr($subaction, -1) != "_")
            UI::emitJS('js/editor.common.js');
        $this->subaction = $subaction;
        return $this->dispatchSubaction($action, $subaction);
    }

    public function deepStorage() {
        $this->deepStorage->withContextFrom($this)->processLocal("editor", "deepStorage");
    }

    /**
     * @return string for apikey auth, array for client auth, false if none
     */
    private function getDiscogsConfig() {
        return $this->discogsConfig ??=
            (($config = $this->config->get('discogs'))
                && !empty($config['apikey']) ? $config['apikey'] :
            ($config
                && !empty($config['client_id'])
                && !empty($config['client_secret']) ? $config : false));
    }

    private function getUrlAutofill() {
        return $this->config->get('external_links_enabled')
                && $this->requestContext->getSession()->isAuth("p");
    }

    private static function isSpecialEdition($formats) {
        return array_reduce($formats,
            function($carry, $item) {
                return $carry ||
                    $item == "Promo" ||
                    strpos($item, "Edition") !== false ||
                    strpos($item, "Test") !== false;
            });
    }

    private function prefillTracks() {
        $config = $this->getDiscogsConfig();
        if($config) {
            $discogs = new Client([
                RequestOptions::HEADERS => [
                    'User-Agent' => Zookeeper::UA,
                    'Authorization' => is_string($config) ?
                        "Discogs token=$config" :
                        "Discogs key={$config['client_id']}, secret={$config['client_secret']}"
                ]
            ]);

            switch($this->queryParams["medium"] ?? null) {
            case 'S':
                $format = "7\"";
                break;
            case 'T':
            case 'V':
                $format = "Vinyl";
                break;
            case 'M':
                $format = "Cassette";
                break;
            case 'D':
                $format = "File";
                break;
            default:
                $format = "CD";
                break;
            }

            $response = $discogs->get(self::DISCOGS_SEARCH, [
                RequestOptions::QUERY => [
                    "artist" => $this->queryParams["artist"] ?? "Various",
                    "release_title" => $this->queryParams["album"],
                    "per_page" => 40
                ]
            ]);

            $page = $response->getBody()->getContents();
            $json = json_decode($page);

            // precedence: preferred-medium > master > CD/Vinyl > other
            if($json->results && ($result = $json->results[0])) {
                foreach($json->results as $r) {
                    // exact medium match is definitive
                    // if not Promo or Limited/Special Edition
                    if(in_array($format, $r->format) &&
                            !self::isSpecialEdition($r->format)) {
                        $result = $r;
                        break;
                    }

                    // master releases take precedence...
                    if($result->type == "master")
                        continue;

                    // ...followed by CDs and Vinyl that are neither Promos nor Limited/Special Editions
                    if($r->type == "master" ||
                            count(array_intersect($r->format, ['CD', 'Vinyl'])) &&
                            !self::isSpecialEdition($r->format)) {
                        $result = $r;
                    }
                }

                $imageUrl = $result->cover_image &&
                    !preg_match('|/spacer.gif$|', $result->cover_image) ?
                    $result->cover_image : null;
                $infoUrl = self::DISCOGS_BASE . $result->uri;
                $response = $discogs->get($result->resource_url);
                $page = $response->getBody()->getContents();
                $json = json_decode($page);
                $seq = 0;
                $tracks = [];
                $addUrls = $this->getUrlAutofill();
                foreach($json->tracklist as $track) {
                    if($track->type_ == "index") {
                        $title = !empty($track->title) &&
                                preg_match('/^(.+?)(?:\s\(.+\))?$/', $track->title, $matches) ?
                                trim($matches[1]) . ': ' : '';

                        foreach($track->sub_tracks as $track) {
                            $entry = [];
                            $entry["seq"] = ++$seq;
                            $entry["oseq"] = trim($track->position);
                            $entry["time"] = trim($track->duration);
                            $entry["title"] = mb_substr($title . trim($track->title), 0, PlaylistEntry::MAX_FIELD_LENGTH);

                            // strip optional numeric suffix from artist name
                            if(!empty($track->artists) &&
                                    preg_match('/^(.+?)(?:\s\(\d+\))?$/', $track->artists[0]->name, $matches))
                                $entry["artist"] = mb_substr(trim($matches[1]), 0, PlaylistEntry::MAX_FIELD_LENGTH);

                            $tracks[] = $entry;
                        }
                        continue;
                    }

                    if($track->type_ != "track")
                        continue;

                    $entry = [];
                    $entry["seq"] = ++$seq;
                    $entry["oseq"] = trim($track->position);
                    $entry["time"] = trim($track->duration);
                    $entry["title"] = mb_substr(trim($track->title), 0, PlaylistEntry::MAX_FIELD_LENGTH);
                    // strip optional numeric suffix from artist name
                    if(!empty($track->artists) &&
                            preg_match('/^(.+?)(?:\s\(\d+\))?$/', $track->artists[0]->name, $matches))
                        $entry["artist"] = mb_substr(trim($matches[1]), 0, PlaylistEntry::MAX_FIELD_LENGTH);

                    if($addUrls && $json->videos) {
                        foreach($json->videos as $key => $video) {
                            if(mb_stripos($video->title, $entry['title']) !== false) {
                                unset($json->videos[$key]);
                                $entry["url"] = mb_substr($video->uri, 0, EditorStore::MAX_PLAYABLE_URL_LENGTH);

                                // audio track is definitive
                                if(preg_match('/\Waudio\W/iu', $video->title))
                                    break;
                            }
                        }
                    }
                    $tracks[] = $entry;
                }

                $res = json_encode([
                    "imageUrl" => $imageUrl,
                    "infoUrl" => $infoUrl,
                    "tracks" => $tracks
                ]);
            }
        }

        return $res ?? "{}";
    }

    private function getPrinterQueue($probe = false) {
        $printers = $this->printConfig['print_queue'] ?? null;
        if(is_array($printers)) {
            $queue = $this->requestParams['printqueue'] ?? "";
            if(!$queue || sizeof($printers) == 1) {
                if(sizeof($printers) > 1) {
                    if($probe)
                        return "";
                    $this->logger->error("multiple printers defined but none selected");
                }
                $queue = $printers[0]['queue'];
            }
        } else
            $queue = $printers;

        return $queue;
    }

    private function getPrinterDescription($pattern = "%%") {
        $queue = $this->requestParams['printqueue'] ?? "";
        $printers = $this->printConfig['print_queue'] ?? null;
        if(is_array($printers)) {
            foreach($printers as $printer) {
                if($printer['queue'] == $queue)
                    return str_replace("%%", $printer['description'], $pattern);
            }
        }
        return "";
    }

    private function getPrinterInfo() {
        $info = $this->printConfig;
        $printers = $info['print_queue'] ?? null;
        if(is_array($printers)) {
            $queue = $this->requestParams['printqueue'] ?? "";
            if(!$queue || sizeof($printers) == 1) {
                if(sizeof($printers) > 1)
                    $this->logger->error("multiple printers defined but none selected");
                $info = $printers[0];
            } else {
                foreach($printers as $printer) {
                    if($printer['queue'] == $queue) {
                        $info = $printer;
                        break;
                    }
                }
            }
        }

        return function($param) use($info) {
            return $info[$param] ?? $this->printConfig[$param];
        };
    }

    private function addrInSubnets($addr, $subnets) {
        foreach(is_array($subnets) ? $subnets : [ $subnets ] as $subnet) {
            if($this->requestContext->getRequest()->addrInSubnet($addr, $subnet))
                return true;
        }
        return false;
    }

    private function emitPrinterSelection() {
        $printers = $this->printConfig['print_queue'] ?? null;
        if(!is_array($printers) || sizeof($printers) < 2)
            return;

        $clientIP = $this->requestContext->getRequest()->getRemoteAddr();

        $options = "";
        $haveSelected = "";
        foreach($printers as $printer) {
            $haveSelected |= $selected = !$haveSelected && $this->requestContext->getRequest()->addrInSubnets($clientIP, $printer['preferred'] ?? "0") ? " selected" : "";
            $options .= "<option value='".htmlentities($printer['queue'], ENT_QUOTES)."'$selected>".htmlentities($printer['description'], ENT_QUOTES, 'UTF-8');
        }

        // unique but irreversible identifier for the user
        $uuid = md5($this->requestContext->getSession()->getUser());
?>
        <div id="select-printer-dialog" class="zk-popup">
            <div class="zk-popup-content">
                <h4>Which printer would you like to use today?</h4>
                <p>Print tag to:
                <select id="select-printer">
                <?php echo $options; ?>
                </select></p>
                <p class="sub">(Your selection will be remembered for the rest of this session.)</p>
                <div class="zk-popup-actionarea">
                    <button type="button">Cancel</button>
                    <button type="button" class="default">Print</button>
                </div>
            </div>
        </div> <!-- select-printer-dialog -->
        <input type='hidden' id='print-queue' name='printqueue'>
        <input type='hidden' id='user-uuid' value='<?php echo $uuid; ?>'>
<?php
    }

    public function musicEditor() {
        if($this->subaction == "labels") {
             $this->editorPanels["ldetails"][1] = "label";
             $this->editorPanels[""][1] = "label";
        }
    
        // We're always going to make two passes:
        //    Pass 1:  Call step $seq to validate
        //    Pass 2a: If $seq validates, call $next to display
        //    Pass 2b: If $seq doesn't validate, call $seq to redisplay
    
        for($i=0; $i<2; $i++) {
            if($i == 1) {
                // Emit header
                $title = $this->getPanelTitle($this->seq);
                echo "  <FORM id='editor' ACTION=\"?\" METHOD=POST>\n";
                echo "    <TABLE CELLPADDING=0 CELLSPACING=0 BORDER=0 WIDTH=\"100%\">\n      <TR><TH ALIGN=LEFT>$title</TH><TH ALIGN=RIGHT CLASS=\"error\">";
                if(!$this->subaction && $this->canPrintLocal()) {
                    echo "<span id='print-status'></span>\n";
                }
                echo "</TH></TR>\n      <TR><TD COLSPAN=2 HEIGHT=130 VALIGN=MIDDLE>\n";
    
            }
    
            // Handle default case
            if(!$this->editorPanels[$this->seq])
                $this->seq = "";
    
            // Dispatch to panel
            $next = $this->editorPanels[$this->seq][0];
            $status = $this->$next($i==0);
            if($status)
                $this->seq = $this->editorPanels[$this->seq][1];
        }
    ?>
       </TD></TR>
    </TABLE>
<?php 
        $this->emitHidden("seq", $this->seq);
        $this->emitVars();
        if($this->canPrintLocal())
            $this->emitPrinterSelection();
        echo "  </FORM>\n";
    }

    public function tagQueue() {
        // Remove label selection panel if there is only one template
        $labels = $this->printConfig['labels'];
        if(count($labels) == 1) {
            $key = array_keys($labels)[0];
            $nosel = $labels[$key]["rows"] * $labels[$key]["cols"] == 1;
            $this->tagQPanels["select"][1] = $nosel?"confirm":"print";
        }
    
        // We're always going to make two passes:
        //    Pass 1:  Call step $seq to validate
        //    Pass 2a: If $seq validates, call $next to display
        //    Pass 2b: If $seq doesn't validate, call $seq to redisplay
    
        for($i=0; $i<2; $i++) {
            if($i == 1) {
                // Emit header
                $title = $this->getPanelTitle($this->seq);
                echo "  <FORM id='editor' ACTION=\"?\" METHOD=POST>\n";
                echo "    <TABLE CELLPADDING=0 CELLSPACING=0 BORDER=0 WIDTH=\"100%\">\n      <TR><TH ALIGN=LEFT>$title</TH></TR>\n      <TR><TD HEIGHT=130 VALIGN=MIDDLE>\n";
    
            }
    
            // Handle default case
            if(!$this->tagQPanels[$this->seq])
                $this->seq = "";
    
            // Dispatch to panel
            $next = $this->tagQPanels[$this->seq][0];
            $status = $this->$next($i==0);
            if($status)
                $this->seq = $this->tagQPanels[$this->seq][1];
        }
    ?>
      </TD></TR>
    </TABLE>
<?php
        $this->emitHidden("seq", $this->seq);
        $this->emitVars();
        if($this->canPrintLocal())
            $this->emitPrinterSelection();
        echo "  </FORM>\n";
    }
    
    public function queueList($validate) {
         if($validate) {
              if($this->requestParams["printToPDF"] ?? false) {
                  $selTags = array();
                  foreach($this->postParams as $key => $value) {
                      if(substr($key, 0, 3) == "tag" && $value == "on") {
                          $selTags[] = substr($key, 3);
                          $this->skipVar($key);
                      }
                  }
                  
                  $this->emitHidden("seltags", implode(",", $selTags));

                  $labels = $this->printConfig['labels'];
                  if(count($labels) == 1) {
                      $form = $labels[array_keys($labels)[0]];
                      if($form["rows"] * $form["cols"] == 1)
                          $this->emitHidden("sel", $this->postParams["seltags"]);
                  }

                  return true;
              }
                  
              $this->tagQPanels["select"][1] = "select";
              foreach($this->postParams as $key => $value) {
                 if(substr($key, 0, 3) == "tag" && $value == "on") {
                     $tag = substr($key, 3);
                     if($this->requestParams["print"] ?? false)
                         $this->printTag($tag);
                     $this->editorDBO->dequeueTag($tag, $this->requestContext->getSession()->getUser());
                     $this->skipVar("tag".$tag);
                 }
              }
              return true;
         }
         if(!$this->editorDBO->getNumQueuedTags($this->requestContext->getSession()->getUser())) {
              echo "  <P>There are no queued tags.</P>\n";
              return;
         }
         echo "<P><B>Tags queued for printing:</B>\n";
         echo "</P>\n";
         echo "    <TABLE BORDER=0>\n      <TR><TH><INPUT NAME=all id='all' TYPE=checkbox></TH><TH ALIGN=RIGHT>Tag&nbsp;&nbsp;</TH><TH ALIGN=left>Artist</TH><TH>&nbsp;</TH><TH ALIGN=left>Album</TH></TR>\n";
         if($result = $this->editorDBO->getQueuedTags($this->requestContext->getSession()->getUser())) {
              while($row = $result->fetch()) {
                   echo "      <TR><TD><INPUT NAME=tag".$row["tag"]." TYPE=checkbox".(($this->postParams["tag".$row["tag"]] ?? '') == "on"?" checked":"")."></TD>";
                   echo "<TD ALIGN=RIGHT>".$row["tag"]."&nbsp;&nbsp;</TD><TD>".htmlentities($row["artist"])."</TD><TD></TD><TD>".htmlentities($row["album"])."</TD></TR>\n";
                   $this->skipVar("tag".$row["tag"]);
              }
         }
         $this->skipVar("all");
         $this->skipVar("delete");
         $this->skipVar("print");
         $this->skipVar("printToPDF");
         echo "    </TABLE>\n";
         echo "    <P><INPUT TYPE=submit CLASS=submit NAME=delete VALUE=\" Remove from Queue \">&nbsp;&nbsp;&nbsp;\n";
         if(in_array('lpr', $this->printConfig['print_methods']))
             echo "       <INPUT TYPE=submit CLASS=submit NAME=print id='print' VALUE=\" Print \">&nbsp;&nbsp;&nbsp;\n";
         if(in_array('pdf', $this->printConfig['print_methods']))
             echo "       <INPUT TYPE=submit CLASS=submit NAME=printToPDF id='printToPDF' VALUE=\" Print To PDF &gt; \">\n";
             echo "       <INPUT TYPE=hidden id='local' VALUE='". ($this->requestContext->getSession()->isLocal()?"1":"0") ."'>\n";
         echo "    </P>\n"; ?>
    <?php
    }
    
    public function queueForm($validate) {
        if($validate) {
            if($this->requestParams["back"] ?? false) {
                $this->tagQPanels["form"][1] = "select";
                foreach(explode(",", $this->requestContext->getRequest()->getRequestParam("seltags")) as $tag)
                    $this->emitHidden("tag".$tag, "on");
                $this->skipVar("seltags");
                $this->skipVar("back");
                return true;
            }
            $labels = $this->printConfig['labels'];
            $formname = count($labels) == 1?
                array_keys($labels)[0]:$this->requestParams["form"];
            $form = $labels[$formname];
            if($form["rows"] * $form["cols"] == 1) {
                $this->emitHidden("sel", $this->requestContext->getRequest()->getRequestParam("seltags"));
                $this->tagQPanels["form"][1] = "confirm";
            }
            return $validate;
        }
        echo "<P><B>Choose a label printer:</B></P>\n";
        echo "<TABLE BORDER=0>\n";
        foreach($this->printConfig['labels'] as $label)
            echo "  <TR><TD><INPUT NAME=form TYPE=radio VALUE=\"".$label["code"]."\"".(($this->postParams["form"] ?? '') == $label["code"]?" checked":"").">".$label["name"]."</TD></TR>\n";
        echo "</TABLE>\n";
        echo "<P><INPUT TYPE=submit CLASS=submit NAME=back VALUE=\" &lt; Back \">&nbsp;&nbsp;&nbsp;<INPUT TYPE=SUBMIT CLASS=submit NAME=next id='queueform-next' VALUE=\" Next &gt; \"></P>\n";
        $this->skipVar("form");
        $this->skipVar("back");
        $this->skipVar("next");
    }
    
    public function queuePlace($validate) {
        $labels = $this->printConfig['labels'];
        $oneform = count($labels) == 1;
        if($validate) {
            if($this->requestParams["back"] ?? false) {
                if($oneform) {
                    foreach(explode(",", $this->requestContext->getRequest()->getRequestParam("seltags")) as $tag)
                        $this->emitHidden("tag".$tag, "on");
                    $this->skipVar("seltags");
                }
            
                $this->tagQPanels["print"][1] = $oneform?"select":"form";
                $this->skipVar("back");
            }
            return $validate;
        }

        $count = 0;
        foreach(explode(",", $this->postParams["seltags"]) as $tag)
           $count++;
        $formname = $oneform?array_keys($labels)[0]:$this->requestParams["form"];
        $form = $labels[$formname];
        $numRow = $form["rows"];
        $numCol = $form["cols"];
        $numLabels = $numRow * $numCol;
        if($count > $numLabels) $count = $numLabels;
        echo "    <P>Select up to <B><SPAN id=\"count\">$count</SPAN></B> labels:</P>\n";
        echo "    <TABLE BORDER=0 CELLPADDING=0 CELLSPACING=0>\n";
        echo "    <TR><TD CLASS=\"label-form\">\n";
        echo "    <SPAN CLASS=\"form-name\">".mb_strtoupper($form["name"])." LABELS</SPAN><BR>\n";
        for($i=0; $i<$numRow; $i++) {
            echo "    ";
            for($j=0; $j<$numCol; $j++) {
                $index = $i*$numCol + $j;
                echo "<A HREF=\"#\" id=\"label$index\" data-label=\"$index\">".($i + $j*$numRow + 1)."</A>&nbsp;";
            }
            echo "<BR>\n";
        }
        echo "    </TD></TR>\n    <TR><TD>&nbsp;</TD></TR>\n";
        echo "    <TR><TD STYLE=\"text-align: right;\"><INPUT TYPE=submit CLASS=submit NAME=back VALUE=\" &lt; Back \">&nbsp;&nbsp;&nbsp;<INPUT TYPE=SUBMIT CLASS=submit NAME=next id='queueplace-next' VALUE=\" Next &gt; \">\n";
        echo "    <INPUT TYPE=HIDDEN id='num-labels' VALUE=\"$numLabels\">\n";
        echo "    <INPUT TYPE=HIDDEN id='max-count' VALUE=\"$count\">\n";
        echo "    <INPUT TYPE=HIDDEN NAME=sel ID=sel VALUE=\"\"></TD></TR></TABLE>\n";
        $this->skipVar("sel");
        $this->skipVar("back");
        $this->skipVar("next");
        $this->skipVar("printToPDF");
    }

    public function queueConfirm($validate) {
        if($validate) {
            if($this->requestParams["back"] ?? false) {
                foreach(explode(",", $this->requestContext->getRequest()->getRequestParam("seltags")) as $tag)
                    $this->emitHidden("tag".$tag, "on");
            } else {
                $selCount = $this->requestParams["selcount"];
                foreach(explode(",", $this->requestContext->getRequest()->getRequestParam("seltags")) as $tag)
                    if($selCount-- > 0)
                        $this->editorDBO->dequeueTag($tag, $this->requestContext->getSession()->getUser());
                    else
                        $this->emitHidden("tag".$tag, "on");
            }
            $this->skipVar("sel");
            $this->skipVar("seltags");
            $this->skipVar("selcount");
            $this->skipVar("back");
            $this->skipVar("done");
            return $validate;
        }

        $labels = $this->printConfig['labels'];
        $formname = count($labels) == 1?
            array_keys($labels)[0]:$this->requestParams["form"];
        $form = $labels[$formname];

        echo "        <P>A new window has been opened with a PDF for printing.</P>\n";
        echo "        <P>If the window did not open, disable pop-up blockers and try again.</P>\n";
        if(array_key_exists("message", $form))
            echo "        <P>".$form["message"]."</P>\n";
        else
            echo "        <P>Please load <B>".$form["name"]." labels</B> in your printer and print the PDF.</P>\n";
        echo "        <P>Choose <B>Done</B> after you have printed the labels successfully.</P>\n";
        echo "        <P>&nbsp;</P>\n";
        echo "        <INPUT TYPE=SUBMIT CLASS=submit NAME=back VALUE=\" &lt; Back \">&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;\n        <INPUT TYPE=SUBMIT CLASS=submit NAME=done VALUE=\" Done \">\n";
        
        $selLabels = explode(",", $this->postParams["sel"]);
        $selTags = explode(",", $this->postParams["seltags"]);
        $selCount = 0;
        for($i=0, $j=0; $i<sizeof($selLabels); $i++) {
            if($selLabels[$i]) {
                $selLabels[$i] = $selTags[$j++];
                $selCount++;
            }
        }
        $this->emitHidden("selcount", $selCount);
        $merged = implode(",", $selLabels);
        echo "        <SCRIPT><!--\n";
        echo "        window.open('?target=print&form=".$form["code"]."&tags=$merged', '_blank', 'toolbar=no,location=no,width=800,height=800');\n";
        echo "        // -->\n";
        echo "        </SCRIPT>\n";
    }
    
    public function panelNull($validate) {
        return $validate;
    }

    public function panelSearch($validate) {
        if($validate) {
            if(!empty($this->requestParams["print"]) && !empty($this->requestParams["seltag"])) {
               $this->printTag($this->requestParams["seltag"]);
            }
            return (!empty($this->requestParams["seltag"]) || !empty($this->requestParams["new"])) &&
                       empty($this->requestParams["bup_x"]) && empty($this->requestParams["bdown_x"]) &&
                       empty($this->requestParams["go"]) && empty($this->requestParams["print"]);
        }
        $this->emitAlbumSel();
        $this->skipVar("bup");
        $this->skipVar("bup_x");
        $this->skipVar("bup_y");
        $this->skipVar("bdown");
        $this->skipVar("bdown_x");
        $this->skipVar("bdown_y");
        $this->skipVar("go");
        $this->skipVar("search");
        $this->skipVar("coll");
        $this->skipVar("up");
        $this->skipVar("down");
        $this->skipVar("seltag");
        $this->skipVar("new");
        $this->skipVar("edit");
        $this->skipVar("next");
        $this->skipVar("done");
        $this->skipVar("print");
        $this->skipVar("selpubkey");
        $this->skipVar("tdb");
        $this->skipVar("nextTrack");
        $this->skipVar("artist");
        $this->skipVar("album");
        $this->skipVar("category");
        $this->skipVar("medium");
        $this->skipVar("format");
        $this->skipVar("location");
        $this->skipVar("bin");
        $this->skipVar("userfile");
        $this->skipVar("aart");
        $this->skipVar("aimg");
        $this->skipVar("adel");
        for($i=1; isset($this->postParams["track" . $i]); $i++) {
            $this->skipVar("track" . $i);
            $this->skipVar("artist" . $i);
            $this->skipVar("trackDuration" . $i);
            $this->skipVar("trackUrl" . $i);
        }
    }
           
    public function panelDetails($validate) {
        if($validate) {
            $success = (!empty($this->requestParams["coll"]) || !empty($this->requestParams["artist"])) &&
                                         !empty($this->requestParams["album"]);
            if(!empty($this->requestParams["next"]))
                $this->editorPanels["details"][1] = "tracks";
            else if(!empty($this->requestParams["done"]) && $success && $this->insertUpdateAlbum())
                $this->editorPanels["details"][1] = "search";
            return $success;
        }
        $this->albumForm();
        $this->skipVar("bup");
        $this->skipVar("bup_x");
        $this->skipVar("bup_y");
        $this->skipVar("bdown");
        $this->skipVar("bdown_x");
        $this->skipVar("bdown_y");
        $this->skipVar("search");
        $this->skipVar("go");
        $this->skipVar("coll");
        $this->skipVar("artist");
        $this->skipVar("album");
        $this->skipVar("label");
        $this->skipVar("category");
        $this->skipVar("medium");
        $this->skipVar("format");
        $this->skipVar("location");
        $this->skipVar("bin");
        $this->skipVar("userfile");
        $this->skipVar("aart");
        $this->skipVar("aimg");
        $this->skipVar("adel");
        $this->skipVar("up");
        $this->skipVar("down");
        $this->skipVar("edit");
        $this->skipVar("next");
        $this->skipVar("done");
    }
    
    public function panelLabel($validate) {
        if($validate) {
            $success = (!empty($this->requestParams["selpubkey"]) || !empty($this->requestParams["lnew"]) ||
                       (string)($this->requestParams["selpubkey"] ?? '') == '0') &&
                       empty($this->requestParams["go"]) && empty($this->requestParams["bup_x"]) &&
                       empty($this->requestParams["bdown_x"]);
            if($success && !empty($this->requestParams["next"]))
                if(!empty($this->requestParams["seltag"]))
                   $this->editorPanels["label"][1] = "details";
                else
                   $this->editorPanels["label"][1] = "tracks";
            return $success;
        }
        $this->emitLabelSel();
        $this->skipVar("bup");
        $this->skipVar("bup_x");
        $this->skipVar("bup_y");
        $this->skipVar("bdown");
        $this->skipVar("bdown_x");
        $this->skipVar("bdown_y");
        $this->skipVar("go");
        $this->skipVar("search");
        $this->skipVar("up");
        $this->skipVar("down");
        $this->skipVar("lnew");
        $this->skipVar("edit");
        $this->skipVar("next");
        $this->skipVar("selpubkey");
        $this->skipVar("name");
        $this->skipVar("address");
        $this->skipVar("city");
        $this->skipVar("state");
        $this->skipVar("zip");
    }
    
    public function panelLDetails($validate) {
        if($validate) {
            $success = ($this->requestParams["name"] ?? '') != '';
            if($success && $this->subaction == "labels")
                 $this->insertUpdateLabel();
            else if(!empty($this->requestParams["seltag"]))
                 $this->editorPanels["ldetails"][1] = "details";
            return $success;
        }
        $this->labelForm();
        $this->skipVar("name");
        $this->skipVar("address");
        $this->skipVar("city");
        $this->skipVar("state");
        $this->skipVar("zip");
        $this->skipVar("foreign");
        $this->skipVar("phone");
        $this->skipVar("fax");
        $this->skipVar("email");
        $this->skipVar("url");
        $this->skipVar("attention");
        $this->skipVar("maillist");
        $this->skipVar("mailcount");
        $this->skipVar("up");
        $this->skipVar("down");
        $this->skipVar("edit");
        $this->skipVar("next");
    }
    
    public function panelTracks($validate) {
        if($validate)
            return !empty($this->requestParams["next"]) && $this->validateTracks() && $this->insertUpdateAlbum();
        $this->trackForm();
        $this->skipVar("nextTrack");
        $this->skipVar("more");
        $this->skipVar("up");
        $this->skipVar("down");
        $this->skipVar("edit");
        $this->skipVar("next");
    }
    
    private function skipVar($name) {
        $this->emitted[$name] = "X";
    }
    
    private function emitHidden($name, $value) {
        $post = $this->requestContext->getRequest()->getMethod() == "POST";
    
        if($post)
            $this->postParams[$name] = $value;
        else
            $this->queryParams[$name] = $value;
    }
    
    private function emitVars() {
        $post = $this->requestContext->getRequest()->getMethod() == "POST";
    
        foreach($post ? $this->postParams : $this->queryParams as $key => $value)
            if(!array_key_exists($key, $this->emitted))
                 echo "    <INPUT TYPE=HIDDEN NAME=$key VALUE=\"" . htmlentities(stripslashes($value ?? '')) . "\">\n";
    }

    private function insertUpdateAlbum() {
        if($this->requestContext->getRequest()->getMethod() != 'POST')
            return false;

        $album = $this->getAlbum();
        $tracks = $this->getTracks();
        try {
            $this->editorDBO->insertUpdateAlbum($album, $tracks, $this->getLabel()); // raises exception on error

            if(!empty($this->requestParams["new"])) {
                $this->requestParams["seltag"] = $album["tag"];
                $infoUrl = $this->requestParams["infoUrl"] ?? null;
                if($infoUrl) {
                    $this->imageDBO->insertAlbumArt(
                        $this->requestParams["seltag"],
                        $this->requestParams["imageUrl"] ?? null,
                        $infoUrl);
                }

                // don't automatically print/queue tag for digital media
                if($album["medium"] != "D")
                    $this->printTag($this->requestParams["seltag"]);
            } else {
                // album update
                $aapi = $this->imageDBO;
                $tag = $this->requestParams["seltag"];
                $art = $aapi->getAlbumArt($tag);
                $aart = $this->requestParams["aart"]; // 1 to enable, 0 to disable
                if(!$aart && (!$art || $art["image_id"] !== 0)) {
                    // disable album art
                    $aapi->deleteAlbumArt($tag);
                    $aapi->insertAlbumArt($tag, '', null);
                } else if($aart && $this->requestParams["aimg"]) {
                    // upload album art
                    $aapi->deleteAlbumArt($tag);
                    $aapi->insertAlbumArt($tag, $this->requestParams["aimg"], null);
                } else if($aart && $art && $art["image_id"] === 0) {
                    // enable previously disabled album art
                    $aapi->deleteAlbumArt($tag);
                } else if($art && $this->requestParams['adel']) {
                    // delete album art
                    $aapi->deleteAlbumArt($tag);
                }
            }

            $this->albumAdded = $this->requestParams["new"] ?? false;
            $this->albumUpdated = !$this->albumAdded;
            $this->skipVar("name");
            $this->skipVar("imageUrl");
            $this->skipVar("infoUrl");
        } catch (\Throwable $t) {
            $this->logger->error(t->getMessage());
            return false;
        }

        return true;
    }

    private function insertUpdateLabel() {
        if($this->requestContext->getRequest()->getMethod() != 'POST')
            return false;

        $label = $this->getLabel();
        try {
            $this->editorDBO->insertUpdateLabel($label); // raises exception on error
            $this->albumAdded = $this->requestParams["lnew"] ?? false;
            $this->albumUpdated = !$this->albumAdded;
            if($this->albumAdded)
                $this->requestParams["selpubkey"] = $label["pubkey"];
            $this->requestParams["search"] = $this->requestParams["name"] ?? '';
        } catch (\Throwable $t) {
            $this->logger->error(t->getMessage());
            return false;
        }

        return true;
    }

    private function getAlbum() {
         $album = $this->requestParams;
         $album["tag"] = !empty($album["new"]) ? 0 : $album["seltag"];
         if(array_key_exists("selpubkey", $album))
              $album["pubkey"] = $album["selpubkey"];
         return $album;
    }
    
    private function getLabel() {
         $label = $this->requestParams;
         $label["pubkey"] = !empty($label["lnew"]) ? 0 : ($label["selpubkey"] ?? 0);
         $label["foreign"] ??= false;
         return $label;
    }
    
    // returns list of tuples containing track, url and artist. note that
    // artist will be empty for single artist disks.
    private function getTracks() {
         $tracks = array();
         $isColl = array_key_exists("coll", $this->requestParams) && $this->requestParams["coll"];
         $postData = false;

         for($i=1; array_key_exists("track".$i, $this->postParams); $i++) {
             $postData = true;
             $track = $this->postParams["track". $i];
             if ($track === '')
                 break;

             $duration = trim($this->postParams["trackDuration". $i]);
             $url = $this->postParams["trackUrl". $i];
             $artist = $isColl ? $this->postParams["artist".$i] : "";
             $tracks[$i] = ["track" => $track, "url" => $url, "artist" => $artist, "duration" => empty($duration) ? null : $duration];
         }
         return $postData ? $tracks : null;
    }
    
    private function getPanelTitle($seq) {
        $albumLabel = htmlentities(stripslashes((!empty($this->requestParams["coll"]) ? "" : ($this->requestParams["artist"] ?? '') . " / ") . ($this->requestParams["album"] ?? '')));
        switch($seq) {
        case "search":
            $title = "Album Editor";
            if($this->albumAdded)
                $title = "Album Added!";
            else if($this->albumUpdated)
                $title = "Album Updated!";
            if(!is_null($this->tagPrinted)) {
                $printed = $this->tagPrinted == -1 ? "Queued" : "Printed" . $this->tagPrinted;
                $title .= "&nbsp;&nbsp;<FONT CLASS=\"success\">Tag $printed</FONT>";
            }
            break;
        case "details":
            $title = !empty($this->requestParams["new"])?"New Album":"Edit Album";
            break;
        case "label":
            if($this->subaction == "labels") {
                $title = "Label Editor";
                if($this->albumAdded)
                    $title = "Label Added!";
                else if($this->albumUpdated)
                    $title = "Label Updated!";
            } else
                $title = "Select label for $albumLabel";
            break;
        case "ldetails":
            $title = "Label Details";
            break;
        case "tracks":
            $title = "Tracks for $albumLabel";
            if(empty($this->requestParams["new"]) && is_null($this->nextTrack) &&
                    $this->getUrlAutofill())
                $title .= " <button class='discogs-prefill' title='Load URLs from Discogs'><img src='img/discogs.svg'><span> Load URLs</span></button>";
            break;
        case "select":
            $title = "Select tags to print";
            if(!is_null($this->tagPrinted))
                $title .= "&nbsp;&nbsp;<FONT CLASS=\"success\">Tag(s) Printed" . $this->tagPrinted . "</FONT>";
            break;
        case "form":
            $title = "Select the label format";
            break;
        case "print":
            $title = "Place album tags on the label form";
            break;
        case "confirm":
            $title = "Tags are ready for printing";
            break;
        default:
            $title = "Album Editor";
            break;
        }
        return $title;
    }
    
    private function emitAlbumSel() {
         UI::emitJS('js/editor.album.js');
    
         echo "<TABLE CELLPADDING=5 CELLSPACING=5 WIDTH='100%'><TR><TD VALIGN=TOP WIDTH=220>\n";
         echo "<INPUT TYPE=HIDDEN NAME=seltag id='seltag' VALUE='".($this->requestParams["seltag"] ?? '')."'>\n";
         echo "<TABLE BORDER=0 CELLPADDING=4 CELLSPACING=0 WIDTH='100%'>";
         echo "<TR><TD COLSPAN=2 ALIGN=LEFT><B>Artist or Tag number:</B><BR><INPUT TYPE=TEXT CLASS=text STYLE='width:214px;' NAME=search id='search' VALUE='' autocomplete=off><BR>\n";
         echo "<SPAN CLASS='sub'>compilation?</SPAN><INPUT TYPE=CHECKBOX NAME=coll id='coll'></TD><TD></TD></TR>\n";
         echo "<TR><TD COLSPAN=2 ALIGN=LEFT><INPUT tabindex='-1' NAME='bup' id='bup' VALUE='&and;' TYPE='submit' CLASS='editorUp'><UL tabindex='0' class='listbox editorChooser no-text-select' id='list'>\n";
         for($i=0; $i<$this->limit; $i++)
             echo "  <LI>&nbsp;\n";
         echo "</UL><INPUT tabindex='-1' NAME='bdown' id='bdown' VALUE='&or;' TYPE='submit' CLASS='editorDown' ></TD>\n";
         echo "</TR></TABLE>\n";
         echo "  <INPUT TYPE=HIDDEN id='list-size' VALUE='$this->limit'>\n";
    ?>
    </TD><TD>
    <TABLE>
      <TR><TD ALIGN=RIGHT>Album&nbsp;Tag:</TD><TD ID="tag"></TD></TR>
      <TR><TD ALIGN=RIGHT>Artist:</TD><TD ID="artist" CLASS="header"></TD></TR>
      <TR><TD ALIGN=RIGHT>Album:</TD><TD ID="album" CLASS="header"></TD></TR>
      <TR><TD ALIGN=RIGHT>Category:</TD><TD ID="category"></TD></TR>
      <TR><TD ALIGN=RIGHT>Media:</TD><TD ID="medium"></TD></TR>
      <TR><TD ALIGN=RIGHT>Format:</TD><TD ID="size"></TD></TR>
      <TR><TD ALIGN=RIGHT>Location:</TD><TD><SPAN ID="location"></SPAN>&nbsp;<SPAN ID="bin"></SPAN></TD></TR>
      <TR><TD ALIGN=RIGHT>Date In:</TD><TD ID="created"></TD></TR>
      <TR><TD ALIGN=RIGHT>Date Mod:</TD><TD ID="updated"></TD></TR>
      <TR><TD ALIGN=RIGHT>Label:</TD><TD ID="name" CLASS="header"></TD></TR>
      <TR><TD ALIGN=RIGHT></TD><TD ID="address"></TD></TR>
      <TR><TD ALIGN=RIGHT></TD><TD><SPAN ID="city"></SPAN>&nbsp;<SPAN ID="state"></SPAN>&nbsp;<SPAN ID="zip"></SPAN></TD></TR>
      <TR><TD ALIGN=RIGHT></TD><TD ID="label3">&nbsp;</TD></TR>
    </TABLE>
    <div class="album-thumb">
      <img id="albumart" src="img/blank.gif">
    </div>
    </TD></TR>
    <TR><TD ALIGN=CENTER>
    <!--P ALIGN=CENTER-->
      <INPUT TYPE=SUBMIT NAME=new CLASS=submit VALUE="  New  ">&nbsp;
      <INPUT TYPE=SUBMIT NAME=edit CLASS=submit VALUE="  Edit  ">&nbsp; <?php
         if(!empty($this->printConfig['print_methods']))

             echo "      <INPUT TYPE=SUBMIT NAME=print CLASS=submit VALUE=\"  Print  \">&nbsp;\n"; ?>
    <!--/P-->
    </TD><TD></TD></TR>
    </TABLE>
    <?php
    }

    private function albumForm() {
    ?>
    <TABLE>
    <?php 
        $coll = $this->requestParams["coll"] ?? false;
        $new = $this->requestParams["new"] ?? '';
        if($new) {
            echo "  <TR><TD></TD><TD>&nbsp;</TD></TR>\n";
            $album = "";
            $artist = "";
            $agenre = "G";    // General
            $amedium = "C";   // CD
            $aformat = "F";   // Full
            $alocation = LibraryStore::LOCATION_AWAITING_REVIEW;
            $bin = "";
            $this->skipVar("seltag");
            $this->skipVar("selpubkey");
        } else {
            $row = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $this->requestParams["seltag"])[0];
            $artist = stripslashes($row["artist"]);
            $album = stripslashes($row["album"]);
            $agenre = $row["category"];
            $amedium = $row["medium"];
            $aformat = $row["size"];
            $alocation = $row["location"];
            $bin = $alocation == LibraryStore::LOCATION_STORAGE ? $row["bin"] : '';
            $coll = $row["iscoll"];
            $name = $this->requestParams["name"] ?? '';
            if(!$name) {
                if(!empty($this->requestParams["selpubkey"])) {
                    $row = $this->libraryDBO->search(LibraryStore::LABEL_PUBKEY, 0, 1, $this->requestParams["selpubkey"])[0];
                    $name = $row["name"] ?? "(Unknown)";
                    $address = $row["address"];
                    $city = $row["city"];
                    $state = $row["state"];
                    $zip = $row["zip"];
                } else {
                    $name = $row["name"] ?? "(Unknown)";
                    $address = $row["address"];
                    $city = $row["city"];
                    $state = $row["state"];
                    $zip = $row["zip"];
                }
            } else {
                $address = $this->requestParams["address"];
                $city = $this->requestParams["city"];
                $state = $this->requestParams["state"];
                $zip = $this->requestParams["zip"];
            }
            echo "  <TR><TD></TD><TD>&nbsp;</TD></TR>\n";
            echo "  <TR><TD ALIGN=RIGHT>Album&nbsp;Tag:</TD><TH ALIGN=LEFT ID=\"tag\">".$this->requestParams["seltag"]."</TH></TR>\n";
        }
    ?>
      <TR><TD ALIGN=RIGHT>Compilation:</TD><TD CLASS="header"><INPUT TYPE=CHECKBOX id='comp' NAME=coll<?php echo $coll?" CHECKED":"";?>></TD></TR>
      <TR><TD ID="lartist" ALIGN=RIGHT STYLE="visibility:<?php echo $coll?"hidden":"visible";?>">Artist:</TD><TD CLASS="header"><INPUT NAME=artist TYPE=TEXT CLASS=text SIZE=60 maxlength=<?php echo PlaylistEntry::MAX_FIELD_LENGTH;?> VALUE="<?php echo htmlentities(stripslashes($artist));?>" STYLE="visibility:<?php echo $coll?"hidden":"visible";?>" data-zkalpha<?php echo $coll?"":" data-focus";?>></TD></TR>
      <TR><TD ALIGN=RIGHT>Album:</TD><TD CLASS="header"><INPUT NAME=album TYPE=TEXT CLASS=text SIZE=60 maxlength=<?php echo PlaylistEntry::MAX_FIELD_LENGTH;?> VALUE="<?php echo htmlentities(stripslashes($album));?>" data-zkalpha<?php echo $coll?" data-focus":"";?>></TD></TR>
      <TR><TD ALIGN=RIGHT>Category:</TD><TD><SELECT NAME=category CLASS=textsp>
    <?php 
        foreach(LibraryStore::GENRES as $code => $genre) {
            $selected = ($agenre == $code)?" SELECTED":"";
            echo "             <OPTION VALUE=\"$code\"$selected>$genre\n";
        }
    ?>
                    </SELECT></TD></TR>
      <TR><TD ALIGN=RIGHT>Media:</TD><TD><SELECT NAME=medium CLASS=textsp>
    <?php 
        foreach(LibraryStore::MEDIA as $code => $medium) {
            $selected = ($amedium == $code)?" SELECTED":"";
            echo "             <OPTION VALUE=\"$code\"$selected>$medium\n";
        }
    ?>
                    </SELECT></TD></TR>
      <TR><TD ALIGN=RIGHT>Format:</TD><TD><SELECT NAME=format CLASS=textsp>
    <?php 
        foreach(LibraryStore::LENGTHS as $code => $format) {
            $selected = ($aformat == $code)?" SELECTED":"";
            echo "             <OPTION VALUE=\"$code\"$selected>$format\n";
        }
    ?>
                    </SELECT></TD></TR>
    <?php 
        echo "  <TR><TD ALIGN=RIGHT>Location:</TD><TD><SELECT NAME=location id='location' CLASS=textsp>\n";
        foreach(LibraryStore::LOCATIONS as $code => $location) {
            $selected = ($alocation == $code)?" SELECTED":"";
            echo "             <OPTION VALUE=\"$code\"$selected>$location\n";
        }
    ?>
                    </SELECT>&nbsp;&nbsp;<SPAN ID=lbin STYLE="visibility:<?php echo ($alocation == LibraryStore::LOCATION_STORAGE) ? "visible" : "hidden"; ?>">Bin:&nbsp;</SPAN><INPUT NAME=bin TYPE=text CLASS=text SIZE=10 maxlength='8' VALUE="<?php echo $bin;?>" STYLE="visibility:<?php echo ($alocation == LibraryStore::LOCATION_STORAGE) ? "visible" : "hidden"; ?>"></TD></TR>
    <?php 
        if(!$new) {
            $art = $this->imageDBO->getAlbumArt($this->requestParams["seltag"]);
            $isDisabled = $art && $art['image_id'] === 0;
            $hasArt = $art && $art['image_uuid'];
    ?>
      <TR><TD COLSPAN=2></TD></TR>
      <TR><TD ALIGN=RIGHT>Label:</TD><TD CLASS="header"><?php echo $name;?></TD></TR>
      <TR><TD></TD><TD><?php echo $address;?></TD></TR>
      <TR><TD></TD><TD><?php echo "$city $state $zip";?></TD></TR>
      <TR><TD ALIGN=RIGHT>Album art:</TD><TD>
        <SELECT NAME='aart' class='textsp'>
          <OPTION VALUE="1">Enabled
          <OPTION VALUE="0" <?php if($isDisabled) echo 'selected'; ?>>Disabled
        </SELECT></TD></TR>
      <TR><TD></TD><TD>
        <div class='file-area album-thumb' <?php if($isDisabled) echo "style='display: none'"; ?>>
          <input type='file' name='userfile' accept='image/*' <?php if($hasArt) echo "title='Change album artwork' class='has-file'"; ?>>
          <div class='file-overlay'>
            <div class='default'>
              <h4 class='caption'>Album Art</h4>
              Drag&hairsp;&amp;&hairsp;Drop<br>file here or<br>
              <div class='pseudo-button'>Browse Files</div>
            </div>
            <div class='success'><img id='albumart' src='<?php echo $hasArt ? $this->imageDBO->getCachePath($art['image_uuid']) : 'img/blank.gif'; ?>'></div>
            <div class='delete'><a href='#' title='Delete album artwork'><span class='fas fa-trash'></span></a></div>
            <input type='hidden' name='adel' value='0'>
            <input type='hidden' name='aimg' value=''>
          </div>
        </div>
      </TD></TR>
    <?php 
        }
    ?>
      <TR><TD ALIGN=RIGHT></TD><TD>&nbsp;</TD></TR>
      <TR><TD></TD><TD><?php if(!$new){?><INPUT TYPE=SUBMIT NAME=edit CLASS=submit VALUE="  Change Label...  ">&nbsp;&nbsp;<?php }?><INPUT TYPE=SUBMIT NAME=<?php echo $new?"edit":"next";?> CLASS=submit VALUE="  <?php echo $new?"Next &gt;&gt;":"Tracks...";?>  ">&nbsp;&nbsp;<?php if(!$new){?><INPUT TYPE=SUBMIT NAME=done CLASS=submit VALUE="  Done!  "><?php }?></TD></TR>
    </TABLE>
    <?php 
        echo "  <INPUT TYPE=HIDDEN NAME=new VALUE=\"$new\">\n";
    }
    
    private function emitLabelSel() {
         UI::emitJS('js/editor.label.js');
    
        echo "<TABLE CELLPADDING=5 CELLSPACING=5 WIDTH='100%'><TR><TD VALIGN=TOP WIDTH=220>\n";
        echo "  <INPUT TYPE=HIDDEN NAME=selpubkey id='selpubkey' VALUE='".($this->requestParams["selpubkey"] ?? '')."'>\n";
        echo "<TABLE BORDER=0 CELLPADDING=4 CELLSPACING=0 WIDTH='100%'>";
        echo "<TR><TD COLSPAN=2 ALIGN=LEFT><B>Label Name:</B><BR><INPUT TYPE=TEXT CLASS=text STYLE='width:214px;' NAME=search id='search' VALUE='' autocomplete=off></TD></TR>\n";
        echo "  <TR><TD COLSPAN=2 ALIGN=LEFT><INPUT tabindex='-1' NAME='bup' id='bup' VALUE='&and;' TYPE='submit' CLASS='editorUp'><UL tabindex='0' class='listbox editorChooser no-text-select' id='list'>\n";
        for($i=0; $i<$this->limit; $i++)
            echo "  <LI>&nbsp;\n";
        echo "</UL><INPUT tabindex='-1' NAME='bdown' id='bdown' VALUE='&or;' TYPE='submit' CLASS='editorDown'></TD>\n";
        echo "</TR></TABLE>\n";
        echo "  <INPUT TYPE=HIDDEN id='list-size' VALUE='$this->limit'>\n";
        echo "  <INPUT TYPE=HIDDEN id='seltag' VALUE='".($this->requestParams["seltag"] ?? '')."'>\n";
        echo "  <INPUT TYPE=HIDDEN id='req-name' VALUE=\"".($this->requestParams["name"] ?? '')."\">\n";
    ?>
    </TD><TD>
    <TABLE>
      <TR><TD ALIGN=RIGHT>Label&nbsp;ID:</TD><TD ID="pubkey"></TD></TR>
      <TR><TD ALIGN=RIGHT>Name:</TD><TD ID="name" CLASS="header"></TD></TR>
      <TR><TD ALIGN=RIGHT></TD><TD ID="address"></TD></TR>
      <TR><TD ALIGN=RIGHT></TD><TD><SPAN ID="city"></SPAN>&nbsp;<SPAN ID="state"></SPAN>&nbsp;<SPAN ID="zip"></SPAN></TD></TR>
      <TR><TD ALIGN=RIGHT>Attn:</TD><TD ID="attention"></TD></TR>
      <TR><TD ALIGN=RIGHT>E-mail:</TD><TD ID="email"></TD></TR>
      <TR><TD ALIGN=RIGHT>URL:</TD><TD ID="url"></TD></TR>
      <TR><TD ALIGN=RIGHT>Mail List:</TD><TD ID="maillist"></TD></TR>
      <TR><TD ALIGN=RIGHT>Mail Count:</TD><TD ID="mailcount"></TD></TR>
      <TR><TD ALIGN=RIGHT>Date In:</TD><TD ID="pcreated"></TD></TR>
      <TR><TD ALIGN=RIGHT>Date Mod:</TD><TD ID="modified"></TD></TR>
      <TR><TD ALIGN=RIGHT></TD><TD ID="label3">&nbsp;</TD></TR>
    </TABLE>
    </TD></TR>
    <TR><TD ALIGN=CENTER>
    <!--P ALIGN=CENTER-->
      <INPUT TYPE=SUBMIT NAME=lnew CLASS=submit VALUE="  New  ">
      <INPUT TYPE=SUBMIT NAME=edit CLASS=submit VALUE="  Edit  ">
    <?php  if(!empty($this->requestParams["seltag"])) { ?>
      <INPUT TYPE=SUBMIT NAME=next CLASS=submit VALUE="   OK   ">
    <?php  } else if($this->subaction != "labels") { ?>
      <INPUT TYPE=SUBMIT NAME=next CLASS=submit VALUE="Tracks &gt;&gt;">
    <?php  } ?>
    <!--/P-->
    </TD><TD></TD></TR>
    </TABLE>
    <?php
    }
    
    private function labelForm() {
        echo "<TABLE>\n";
    
        if(!empty($this->requestParams["lnew"])) {
            echo "  <TR><TD></TD><TD>&nbsp;</TD></TR>\n";
            $this->skipVar("selpubkey");
            $row = [];
            $foreign = false;
        } else {
            $row = $this->libraryDBO->search(LibraryStore::LABEL_PUBKEY, 0, 1, $this->requestParams["selpubkey"])[0];
            $foreign = $row["international"] == "T";
            echo "  <TR><TD></TD><TD>&nbsp;</TD></TR>\n";
            echo "  <TR><TD ALIGN=RIGHT>Label&nbsp;ID:</TD><TH ALIGN=LEFT ID=\"pubkey\">".$row["pubkey"]."</TH></TR>\n";
        }
    ?>
      <TR><TD ALIGN=RIGHT>Name:</TD><TD CLASS="header"><INPUT NAME=name TYPE=TEXT CLASS=text SIZE=60 maxlength='80' VALUE="<?php echo htmlentities(stripslashes($row["name"] ?? ''));?>" data-zkalpha="true" data-focus></TD></TR>
      <TR><TD ALIGN=RIGHT>Attn:</TD><TD><INPUT NAME=attention TYPE=TEXT CLASS=text SIZE=60 maxlength='80' VALUE="<?php echo htmlentities(stripslashes($row["attention"] ?? ''));?>" data-zkalpha="true"></TD></TR>
      <TR><TD ALIGN=RIGHT>Address:</TD><TD><INPUT NAME=address TYPE=TEXT CLASS=text SIZE=60 maxlength='80' VALUE="<?php echo htmlentities(stripslashes($row["address"] ?? ''));?>" data-zkalpha="true"></TD></TR>
      <TR><TD ALIGN=RIGHT>City:</TD><TD><INPUT NAME=city TYPE=TEXT CLASS=text SIZE=60 maxlength='80' VALUE="<?php echo htmlentities(stripslashes($row["city"] ?? ''));?>" data-zkalpha="true"></TD></TR>
      <TR><TD ALIGN=RIGHT ID=lstate STYLE="visibility:<?php echo $foreign?"hidden":"visible";?>">State:</TD><TD><INPUT NAME=state TYPE=TEXT CLASS=text SIZE=20 maxlength='80' VALUE="<?php echo htmlentities(stripslashes($row["state"] ?? ''));?>" data-upper></TD></TR>
      <TR><TD ALIGN=RIGHT ID=lzip><?php echo $foreign?"&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Country":"Postal Code";?>:</TD><TD><INPUT NAME=zip id='zip' TYPE=TEXT CLASS=text SIZE=20 maxlength='10' VALUE="<?php echo htmlentities(stripslashes($row["zip"] ?? ''));?>" data-upper><INPUT NAME=foreign id='foreign' TYPE=CHECKBOX<?php echo $foreign?" CHECKED":"";?>><SPAN CLASS="sub">Foreign?</SPAN></TD></TR>
      <TR><TD ALIGN=RIGHT>Phone:</TD><TD><INPUT NAME=phone TYPE=TEXT CLASS=text SIZE=20 maxlength='20' VALUE="<?php echo htmlentities(stripslashes($row["phone"] ?? ''));?>"></TD></TR>
      <TR><TD ALIGN=RIGHT>Fax:</TD><TD><INPUT NAME=fax TYPE=TEXT CLASS=text SIZE=20 maxlength='20' VALUE="<?php echo htmlentities(stripslashes($row["fax"] ?? ''));?>"></TD></TR>
      <TR><TD ALIGN=RIGHT>E-Mail:</TD><TD><INPUT NAME=email TYPE=TEXT CLASS=text SIZE=60 maxlength='80' VALUE="<?php echo htmlentities(stripslashes($row["email"] ?? ''));?>"></TD></TR>
      <TR><TD ALIGN=RIGHT>URL:</TD><TD><INPUT NAME=url TYPE=TEXT CLASS=text SIZE=60 maxlength='80' VALUE="<?php echo htmlentities(stripslashes($row["url"] ?? ''));?>"></TD></TR>
      <TR><TD ALIGN=RIGHT>Mail List:</TD><TD><INPUT NAME=maillist TYPE=TEXT CLASS=text SIZE=5 VALUE="<?php echo $row["maillist"] ?? '';?>" data-zkalpha="true"></TD></TR>
      <TR><TD ALIGN=RIGHT>Mail Count:</TD><TD><INPUT NAME=mailcount TYPE=TEXT CLASS=text SIZE=5 VALUE="<?php echo $row["mailcount"] ?? '';?>"></TD></TR>
    <?php 
        if(empty($this->requestParams["lnew"])) {
    ?>
      <TR><TD ALIGN=RIGHT>Date In:</TD><TD><?php echo $row["pcreated"] ?? '';?></TD></TR>
      <TR><TD ALIGN=RIGHT>Date Mod:</TD><TD><?php echo $row["modified"] ?? '';?></TD></TR>
    <?php 
        }
    ?>
      <TR><TD ALIGN=RIGHT></TD><TD>&nbsp;</TD></TR>
      <TR><TD></TD><TD><INPUT TYPE=SUBMIT NAME=edit CLASS=submit VALUE="  <?php echo ($this->subaction=="labels")?"Done!":(!empty($this->requestParams["seltag"]) ? "  OK  " : "Next &gt;&gt;");?>  ">&nbsp;</TD></TR>
    </TABLE>
    <?php 
    }
    
    private function validateTracks() {
        $isCollection = $this->requestParams["coll"] ?? false;

        $lowestBlank = $highestTrack = 0;
        $trackPattern = "/track\d/";
        foreach($this->postParams as $key => $value) {
            if(preg_match_all($trackPattern, $key)) {
                $i = substr($key, 5) * 1;
                if(!self::isEmpty($value) && $i > $highestTrack)
                    $highestTrack = $i;
                if(self::isEmpty($value) && (!$lowestBlank || $i < $lowestBlank))
                    $lowestBlank = $i;

                if($isCollection) {
                    $value = $this->postParams["artist" . $i];
                    if(!self::isEmpty($value) && $i > $highestTrack)
                        $highestTrack = $i;
                    if(self::isEmpty($value) && (!$lowestBlank || $i < $lowestBlank))
                        $lowestBlank = $i;
                }
            }
        }

        return !$lowestBlank || $lowestBlank > $highestTrack;
    }
    
    private function emitTrackList($focusTrack, $isCollection) {
        UI::emitJSVar("mediaTypes",
            $this->getDiscogsConfig() ? LibraryStore::MEDIA : false);
    ?>
        <div class='user-tip discogs-prefill-confirm'>
        <p class='title'>Confirm Track Prefill</p>
        <p>Tracks have been prefilled from Discogs.
        Please confirm the names are correct.</p>
        <p>You may make changes as needed or 'Clear Prefill'
        if the tracks do not match the album.</p></div>
        <div class='user-tip discogs-no-match'>
        <p>No Discogs tracks for <span id='discogs-no-match-album'></span>
        found.</p></div>
        <table class='trackEditor'>
    <?php
        $artistHdr = $isCollection ? "<TH>Artist</TH>" : "";
        $cellWidth = $isCollection ? "c3" : "c2";

        echo "<TR><TH></TH><TH>Track Name</TH>{$artistHdr}<TH class='duration'>Time</TH><TH>URL</TH><TD align=right>Insert/Delete&nbsp;Track:&nbsp;<INPUT TYPE=BUTTON NAME=insert id='insert' CLASS=submit VALUE='+'>&nbsp;<INPUT TYPE=BUTTON NAME=delete id='delete' CLASS=submit VALUE='&minus;'></TD></TR>\n";

        for($i=0; $i<$this->tracksPerPage; $i++) {
            $trackNum = $this->nextTrack + $i;
            $this->skipVar("track".$trackNum);
            $this->skipVar("trackDuration".$trackNum);
            $this->skipVar("trackUrl".$trackNum);
            $title = isset($this->postParams["track" . $trackNum]) ? htmlentities(stripslashes($this->postParams["track".$trackNum])) : '';
            $focus = $focusTrack == $trackNum && self::isEmpty($title)? " data-focus" : "";

            echo "<TR>";
            echo "<TD ALIGN='RIGHT' style='width:20px' ><b>$trackNum:</b></TD>";
            echo "<TD><INPUT NAME='track$trackNum' VALUE=\"$title\" TYPE=text CLASS='text $cellWidth' maxlength=" . PlaylistEntry::MAX_FIELD_LENGTH . " data-zkalpha='true' data-track='$trackNum' $focus ></TD>";

            if($isCollection) {
                $artist = isset($this->postParams["artist".$trackNum]) ? htmlentities(stripslashes($this->postParams["artist".$trackNum])) : '';
                $focus = !$focus && $focusTrack == $trackNum && self::isEmpty($artist)? " data-focus" : "";
                echo "<TD><INPUT NAME=artist$trackNum VALUE=\"$artist\" TYPE=text CLASS='text $cellWidth' maxlength=" . PlaylistEntry::MAX_FIELD_LENGTH . " data-zkalpha='true' data-track='$trackNum' $focus ></TD>";
                $this->skipVar("artist".$trackNum);
            }

            $duration = $this->postParams["trackDuration$trackNum"] ?? '';
            echo "<TD><INPUT NAME='trackDuration$trackNum' class='text duration' VALUE='$duration' maxlength='8' pattern='[0-9:]*'></TD>";

            $url = $this->postParams["trackUrl$trackNum"] ?? '';
            echo "<TD COLSPAN=2><INPUT class='text $cellWidth' value='{$url}' NAME='trackUrl$trackNum' TYPE='url' maxlength=" . EditorStore::MAX_PLAYABLE_URL_LENGTH . " data-track='$trackNum' /></TD>";

            echo "</TR>\n";
        }
        echo "</table>\n";
    }

    private function trackForm() {
        $isCollection = $this->requestParams["coll"] ?? false;

        if(!empty($this->requestParams["seltag"]) && empty($this->requestParams["tdb"])) {
            $tracks = $this->libraryDBO->search($isCollection?LibraryStore::COLL_KEY:LibraryStore::TRACK_KEY, 0, 2000, $this->requestParams["seltag"]);
            foreach($tracks as $row) {
                $this->emitHidden("track".$row["seq"], $row["track"]);
                $this->postParams["track".$row["seq"]] = $row["track"];
                $duration = $row["duration"];
                if($duration)
                    $duration = preg_replace("/^0(0:0?)?/", "", $duration);
                $this->emitHidden("trackDuration".$row["seq"], $duration);
                $this->postParams["trackDuration".$row["seq"]] = $duration;
                $this->emitHidden("trackUrl".$row["seq"], $row["url"]);
                $this->postParams["trackUrl".$row["seq"]] = $row["url"];
                if($isCollection) {
                    $this->emitHidden("artist" . $row["seq"], $row["artist"]);
                    $this->postParams["artist".$row["seq"]] = $row["artist"];
                }
            }
            $this->emitHidden("tdb", "true");
        }

        if($this->nextTrack) {
            // validate previous batch of tracks were entered
            $lastBatch = $this->nextTrack - $this->tracksPerPage;
            for($i=0; $i<$this->tracksPerPage; $i++) {
                if(self::isEmpty($this->postParams["track".(int)($lastBatch+$i)]) ||
                        $isCollection && self::isEmpty($this->postParams["artist".(int)($lastBatch+$i)])) {
                    $this->nextTrack -= $this->tracksPerPage;
                    $focusTrack = $lastBatch+$i;
                    break;
                }
            }
        } else {
            $this->nextTrack = 1;
        }
    
        $focusTrackList = $focusTrack ?? $this->nextTrack;
        $this->emitTrackList($focusTrackList, $isCollection);

        if($focusTrack ?? false)
            echo "    <div class='error' style='padding-top: 8px; padding-left: 25px;'>Enter required field</div>";
    ?>

    <div style="padding-top:8px; padding-left:25px;">
        <INPUT TYPE=SUBMIT CLASS='submit' NAME=more VALUE='  More Tracks...  '>
        <INPUT TYPE=SUBMIT CLASS='submit clear-prefill zk-hidden' VALUE='  Clear Prefill  '>
        <INPUT TYPE=SUBMIT CLASS='submit' NAME=next VALUE='  Done!  '>
        <INPUT TYPE=HIDDEN NAME=nextTrack VALUE=<?php echo (int)($this->nextTrack+$this->tracksPerPage);?>>
    </div>

    <?php
    }

    public function makeLabel($tag, $charset, $dark=1,
                                        $boxEscape="", $textEscape="") {
        $al = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag)[0];
        $digits = array_map('intval', str_split(strrev((string)$tag)));

        $output = $boxEscape."\r";
        for($row=0; $row < 3; $row++) {
            for($darken=0; $darken < $dark; $darken++) {
                for($i=sizeof($digits)-1; $i >=0; $i--) {
                    for($col=0; $col < sizeof(self::$tagFont[$digits[$i]]); $col++)
                        $output .= chr(self::$tagFont[$digits[$i]][$col][$row]);
                    $output .= " ";
                    if($i && !($i%3))
                        $output .= "  ";
                }
                $output .= "\r";
            }
            $output .= "\n";
        }

        if($charset == UI::CHARSET_UTF8)
            $output = strtr($output, self::$boxToUTF8);

        $output .= $textEscape;
    
        $artist = UI::deLatin1ify($al["artist"], $charset);
        ////if(mb_strlen($artist) > 25)
        ////  $artist = mb_substr($artist, 0, 25) . "...";
        if(mb_strlen($artist) > 30)
            $artist = mb_substr($artist, 0, 30);
      
        for($darken=0; $darken < $dark; $darken++)
            $output .= $artist . "\r";
        $output .= "\n";
    
        $album = UI::deLatin1ify($al["album"], $charset);
        $cat = " (" . LibraryStore::GENRES[$al["category"]] . ")";
        $maxAlbumLen = 23 - mb_strlen($cat);
        if(mb_strlen($album) > $maxAlbumLen + 3)
            $album = mb_substr($album, 0, $maxAlbumLen) . "...";
    
        $alcat = sprintf("  %s%".(26-mb_strlen($album))."s\r", $album, $cat);
        for($darken=0; $darken < $dark; $darken++)
            $output .= $alcat;
        $output .= "\n\n";

        return $output;
    }

    private function enqueueTag($tag) {
        if(!empty($this->printConfig['print_methods'])) {
            // Enqueue tag for later printing
            $this->editorDBO->enqueueTag($tag, $this->requestContext->getSession()->getUser());
            $this->tagPrinted = -1;
        }
    }

    private function canPrintLocal() {
        return $this->requestContext->getSession()->isLocal() &&
                    in_array('lpr', $this->printConfig['print_methods']);
    }
    
    private function printTag($tag) {
        if(!$this->canPrintLocal()) {
            // Enqueue tag for later printing
            $this->enqueueTag($tag);
            return;
        }

        $info = $this->getPrinterInfo();
        $charset = self::$charset[$info('charset')];

        $template = $info('use_template');
        if($template) {
            $inst = urlencode($this->requestContext->getRequest()->getBaseUrl());
            $request = new ServerRequest(
                "GET",
                "/?target=print&form=$template&tags=$tag&inst=$inst",
            );

            $output = $this->theApp->processRequest($request)->getContent();
        } else
            $output = $this->makeLabel($tag, $charset,
                                  $info('darkness'),
                                  $info('box_mode'),
                                  $info('text_mode'));
    
        $printer = popen("lpr -P".$this->getPrinterQueue(), "w");
        fwrite($printer, $output);
        pclose($printer);

        $this->tagPrinted = $this->getPrinterDescription(" to %%");
    }

    private function getPrintStatus() {
        $status = "";
        if($this->canPrintLocal() && ($queue = $this->getPrinterQueue(true))) {
            $printer = popen("lpoptions -d $queue", "r");
            $output = stream_get_contents($printer);
            pclose($printer);
            $options = explode(' ', $output);
            foreach($options as $option) {
                // we are interested only in "printer-state-reasons"
                $tuple = explode('=', $option);
                if($tuple[0] == "printer-state-reasons") {
                    // there can be 1 or more comma-separated reasons
                    $reasons = explode(',', $tuple[1]);
                    foreach($reasons as $reason) {
                        // remove suffix, if any, from the reason code
                        foreach(self::$printStatusSuffixes as $suffix) {
                            $suffixLen = strlen($suffix);
                            if(substr($reason, -$suffixLen) == $suffix) {
                                $reason = substr($reason, 0,
                                                 strlen($reason)-$suffixLen);
                                break;
                            }
                        }

                        // map reason code to user-friendly message
                        if(array_key_exists($reason, self::$printStatus))
                            $reason = self::$printStatus[$reason];

                        if($reason) {
                            if($status)
                                $status .= ", ";
                            $status .= $reason;
                        }
                    }
                    break;
                }
            }
        }

        if($status)
            $status = $this->getPrinterDescription("%% ") . "label printer alert: $status";

        return json_encode(["text" => $status]);
    }
}
