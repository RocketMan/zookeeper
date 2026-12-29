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

use ZK\Controllers\Controller;
use ZK\Engine\Config;
use ZK\Engine\RequestContext;
use ZK\Persistence\ChartStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\PlaylistEntry;

use ZK\UI\UICommon as UI;

use JSMin\JSMin;

class AddManager extends MenuItem implements Controller {
    const MIN_REQUIRED = 4;        // minimum required A-File tracks/hour

    const MAX_CAT_COUNT = 16;      // requires DB schema change if > 16

    const DAY_START_TIME = "0600";
    const DAY_END_TIME = "0000";

    /**
     * This is the sequence of panels in the Adds genie
     *
     *     Key is seq name of panel
     *     Value is array containing panel proc & next panel seq name
     */
    private $addPanels = [
         "aid"=>      [ "panelAID", "tag" ],
         "tag"=>      [ "panelTag", "info" ],
         "info"=>     [ "panelInfo", "addpull" ],
         "addpull"=>  [ "panelAddPull", "cats" ],
         "cats"=>     [ "panelCats", "summary" ],
         "summary"=>  [ "panelSummary", "aid" ],
         ""=>         [ "panelNull", "aid" ],
    ];

    private $focus;
    private $emitted = [];
    private $queryParams;
    private $postParams;
    private $requestParams;
    private $albumAdded;
    private $editingAlbum;
    private $errorMessage;
    private $nextMessage;
    private $categoryMapCache; // cache for virtual property 'categoryMap'

    public function __construct(
        protected Config $config,
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
        protected ChartStore $chartDBO,
        protected LibraryStore $libraryDBO,
    ) {
        parent::__construct($requestContext, $templateFactory);
    }

    public function __get($var) {
        // lazy load the chart categoryMap
        if($var == 'categoryMap') {
            if(!isset($this->categoryMapCache))
                $this->categoryMapCache = $this->chartDBO->getCategories(self::MAX_CAT_COUNT);
            return $this->categoryMapCache;
        }
    }

    protected function withRequestParams(bool $newInstance = true): static {
        $copy = $newInstance ? clone $this : $this;

        $request = $copy->requestContext->getRequest();
        $copy->queryParams = $request->getQueryParams();
        $copy->postParams = $request->getPostParams();
        $copy->requestParams = array_merge($copy->queryParams, $copy->postParams);

        return $copy;
    }

    public function process($action, $subaction) {
        // capture temporal request parameters
        $this->withRequestParams(false)->processLocal($action, $subaction);
    }

    public function processLocal($action, $subaction) {
        $extra = "";
        if(!$subaction &&
                 ($this->requestContext->getSession()->isAuth("n") || $this->requestContext->getSession()->isAuth("o")))
            $extra .= "<A CLASS='nav' HREF='#top' onClick=window.open('?target=afile')>Print View</A>&nbsp;&nbsp;";
        $extra .= "<SPAN CLASS='sub'><B>Adds Feed:</B></SPAN> <A TYPE='application/rss+xml' HREF='zkrss.php?feed=adds'><IMG SRC='img/rss.png' ALT='rss'></A><BR><IMG SRC='img/blank.gif' WIDTH=1 HEIGHT=2 BORDER=0 ALT=''>";

        return $this->dispatchSubaction($action, $subaction, $extra);
    }

    public function addManagerEmitAlbums(&$records, $subaction, $static=0, $sort=0) {
        $this->addVar('catmap', $this->chartDBO->getCategories());

        // Get albums into an array
        $albums = $records->asArray();
        if($sort)
            usort($albums, function($a, $b) {
                // primary sort by artist name
                $cmp = $a["artist"] <=> $b["artist"];
                switch($cmp) {
                case 0:
                    // secondary sort by album title
                    $cmp = $a["album"] <=> $b["album"];
                    break;
                default:
                    break;
                }
                return $cmp;
            });

        // Mark reviewed albums
        $this->libraryDBO->markAlbumsReviewed($albums);
        if(!$static && $this->requestContext->getSession()->isAuth("u"))
            $this->libraryDBO->markAlbumsPlayable($albums);

        $this->setTemplate('currents/albums.html');
        $this->addVar('albums', $albums);
        $this->addVar('static', $static);
    }
    
    public function addManagerMain() {
        switch($this->requestContext->getRequest()->getRequestParam("op")) {
        case "edit":
            $this->addManagerEdit();
            break;
        case "del":
            $this->addManagerDel();
            break;
        default:
            if($this->requestContext->getSession()->isAuth("u"))
                $results = $this->chartDBO->getCurrentsWithPlays(date("Y-m-d"));
            else
                $results = $this->chartDBO->getCurrents(date("Y-m-d"));

            $this->addManagerEmitAlbums($results, "", false, true);
        }
    }
    
    public function addManagerShowAdd($date = null) {
        $date ??= $this->requestContext->getRequest()->getRequestParam("date");
        $records = $this->chartDBO->getAddDates(52)->asArray();
        $this->addVar('adddates', $records);

        if(count($records) && !array_reduce($records, function($carry, $item) use($date) {
            return $carry |= $item['adddate'] == $date;
        }, false))
            $date = $records[0]['adddate'];

        if($date) {
            $records = $this->chartDBO->getAdd($date);
            $this->addManagerEmitAlbums($records, "adds");
            $this->addVar('seldate', $date);
            $this->setTemplate('currents/adds.html');
        }
    }
    
    public function panelInfo($validate) {
        if($validate)
            return true;
    
        echo "        <TABLE CELLPADDING=2 CELLSPACING=0 BORDER=0>\n";
    
        // Artist and Album names
        $albumrec = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $this->requestParams["tag"]);
        if(sizeof($albumrec) > 0) {
            echo "          <TR><TD ALIGN=RIGHT>Artist:</TD><TH>" . htmlentities($albumrec[0]["artist"]) . "&nbsp;&nbsp;</TH></TR>\n";
            echo "          <TR><TD ALIGN=RIGHT>Album:</TD><TH>" . htmlentities($albumrec[0]["album"]) . "&nbsp;&nbsp;</TH></TR>\n";
            $name = isset($albumrec[0]["name"])?$albumrec[0]["name"]:"(Unknown)";
            echo "          <TR><TD ALIGN=RIGHT>Label:</TD><TH>" . htmlentities($name) . "</TH></TR>\n";
            $this->emitHidden("artist", $artist = $albumrec[0]["artist"]);
            $this->emitHidden("album", $album = $albumrec[0]["album"]);
        }
        echo "        </TABLE>\n";
    }

    private function isValidYMD(string $date): bool {
        $dt = \DateTime::createFromFormat("Y-m-d", $date);
        return $dt && $dt->format("Y-m-d") === $date;
    }

    public function panelAddPull($validate) {
        $adddate = $this->requestParams["adddate"] ?? '';
        $pulldate = $this->requestParams["pulldate"] ?? '';

        if($validate) {
            if (!$this->isValidYMD($adddate) || !$this->isValidYMD($pulldate)) {
                $this->errorMessage = "Ensure dates are valid";
                return false;
            }

            if ($pulldate <= $adddate) {
                $this->errorMessage = "Pull Date must follow Add Date";
                return false;
            }

            return true;
        }

        if(!$this->errorMessage) {
            // Setup defaults
            if(!$adddate)
                $adddate = date("Y-m-d");
            if(!$pulldate)
                $pulldate = date("Y-m-d", mktime(0,0,0,date("m"),date("d")+63,date("Y")));
        }
    ?>
          <TABLE CELLPADDING=2 CELLSPACING=0 BORDER=0>
            <TR><TD colspan=2>&nbsp;</TD></TR>
            <TR><TD ALIGN=RIGHT>Add Date:</TD>
                <TD ALIGN=LEFT><INPUT TYPE=TEXT NAME=adddate VALUE="<?php echo $adddate;?>" CLASS=input SIZE=15 MAXLENGTH=15></TD></TR>
                <TD ALIGN=RIGHT>Pull Date:</TD>
                <TD ALIGN=LEFT><INPUT TYPE=TEXT NAME=pulldate VALUE="<?php echo $pulldate;?>" CLASS=input SIZE=15 MAXLENGTH=15></TD></TR>
          </TABLE>
    <?php 
        $this->skipVar("adddate");
        $this->skipVar("pulldate");
        $this->panelSetFocus("adddate");
    }
    
    public function panelAID($validate) {
        // Check to ensure AID is numeric
        $aid = $this->requestParams["aid"] ?? '';
        $temp = (float)$aid;
        $temp = (string)$temp;
    
        if($validate)
            if($temp == $aid && $aid >= 100 && $aid <= 999)
                return true;
            else {
                $this->errorMessage = "Invalid Number";
                return;
        }
    
        // Setup default
        if(!$aid)
            $aid = $this->chartDBO->getNextAID();
    ?>
          <TABLE CELLPADDING=2 CELLSPACING=0 BORDER=0>
            <TR><TD COLSPAN=2>&nbsp;</TD></TR>
            <TR><TD ALIGN=RIGHT>A-File ID:</TD>
                <TD ALIGN=LEFT><INPUT TYPE=TEXT NAME=aid VALUE="<?php echo $aid;?>" CLASS=input SIZE=15 MAXLENGTH=15></TD></TR>
          </TABLE>
    <?php 
        $this->skipVar("aid");
        $this->panelSetFocus("aid");
    }
    
    public function panelTag($validate) {
        // Check to ensure tag is numeric
        $tag = $this->requestParams["tag"] ?? '';
        $temp = (float)$tag;
        $temp = (string)$temp;
    
        if($validate) {
            if($tag && $temp == $tag) {
                // Lookup tag
                $albumrec = $this->libraryDBO->search(LibraryStore::ALBUM_KEY, 0, 1, $tag);
                if(sizeof($albumrec) != 0) {
                    return true;
                }
            }
            $this->errorMessage = "Invalid tag";
            return;
        }
    ?>
          <TABLE CELLPADDING=2 CELLSPACING=0 BORDER=0>
            <TR><TD COLSPAN=2>&nbsp;</TD></TR>
            <TR><TD ALIGN=RIGHT>Album Tag:</TD>
                <TD ALIGN=LEFT><INPUT TYPE=TEXT NAME=tag VALUE="<?php echo $tag;?>" CLASS=input SIZE=15 MAXLENGTH=15></TD></TR>
          </TABLE>
    <?php 
        $this->skipVar("tag");
        $this->skipVar("artist");
        $this->skipVar("album");
        $this->panelSetFocus("tag");
    }

    private static function panelCatActive($cat) {
        return $cat['name'] && $cat['code'];
    }
    
    public function panelCats($validate) {
        $catlist = $this->requestParams["catlist"] ?? '';
    
        if($validate)
            return true;
    ?>
          <TABLE class="cats" CELLPADDING=2 CELLSPACING=0 BORDER=0>
    <?php 
        // Setup selected categories
        $cl = explode(",", $catlist);
        foreach($cl as $index => $cat)
             $selcats[(int)$cat - 1] = "X";
    
        $this->skipVar("catlist");
    
        // Emit the checkbox table 
        for($i=0; $i<4; $i++) {
            echo "        <TR><TD>";
            $selected = !empty($selcats[$i])?" CHECKED":"";
            if(self::panelCatActive($this->categoryMap[$i]))
                echo "<INPUT TYPE=CHECKBOX NAME=cat$i$selected>".htmlentities(stripslashes($this->categoryMap[$i]["name"]));
            echo "</TD><TD>";
            $selected = !empty($selcats[$i+4])?" CHECKED":"";
            if(self::panelCatActive($this->categoryMap[$i+4]))
                echo "<INPUT TYPE=CHECKBOX NAME=cat".($i+4)."$selected>".htmlentities(stripslashes($this->categoryMap[$i+4]["name"]));
            echo "</TD><TD>";
            $selected = !empty($selcats[$i+8])?" CHECKED":"";
            if(self::panelCatActive($this->categoryMap[$i+8]))
                echo "<INPUT TYPE=CHECKBOX NAME=cat".($i+8)."$selected>".htmlentities(stripslashes($this->categoryMap[$i+8]["name"]));
            echo "</TD><TD>";
            $selected = !empty($selcats[$i+12])?" CHECKED":"";
            if(self::panelCatActive($this->categoryMap[$i+12]))
                echo "<INPUT TYPE=CHECKBOX NAME=cat".($i+12)."$selected>".htmlentities(stripslashes($this->categoryMap[$i+12]["name"]));
            echo "</TD></TR>\n";
        }
    ?>
          </TABLE>
    <?php 
    }
    
    public function panelSummary($validate) {
        $adddate = $this->requestParams["adddate"];
        $pulldate = $this->requestParams["pulldate"];
        $aid = $this->requestParams["aid"];
        $tag = $this->requestParams["tag"];
        $artist = $this->requestParams["artist"];
        $album = $this->requestParams["album"];
    
        if($validate && $this->requestContext->getRequest()->getMethod() == 'POST') {
            // Add the album
            $emitted = false;
            $catstr = "";
            for($i=0; $i<self::MAX_CAT_COUNT; $i++)
                if(!empty($this->postParams["cat".$i])) {
                    if($emitted) $catstr .= ",";
                    $catstr .= (string)($i+1);
                    $emitted = true;
                }
            if($this->chartDBO->addAlbum($aid, $tag, $adddate, $pulldate, $catstr)) {
                // Clear the form data
                $this->skipVar("aid");
                $this->skipVar("tag");
                for($i=0; $i<self::MAX_CAT_COUNT; $i++)
                    $this->skipVar("cat".$i);
                $this->emitHidden("catlist", $catstr);
                $this->requestParams["aid"] = "";
                $this->albumAdded = true;
                return true;
            } else {
                $this->errorMessage = "Add failed";
                return;
            }
        }
    ?>
          <TABLE CELLPADDING=2 CELLSPACING=0 BORDER=0>
            <TR><TD ALIGN=RIGHT>Number:</TD><TH ALIGN=LEFT><?php echo $aid;?></TH></TR>
            <TR><TD ALIGN=RIGHT>Artist:</TD><TH ALIGN=LEFT><?php echo htmlentities(stripslashes($artist));?></TH></TR>
            <TR><TD ALIGN=RIGHT>Album:</TD><TH ALIGN=LEFT><?php echo htmlentities(stripslashes($album));?></TH></TR>
            <TR><TD ALIGN=RIGHT>Add Date:</TD><TD ALIGN=LEFT class='date'><?php echo $adddate;?></TD></TR>
            <TR><TD ALIGN=RIGHT>Pull Date:</TD><TD ALIGN=LEFT class='date'><?php echo $pulldate;?></TD></TR>
            <TR><TD ALIGN=RIGHT>Categories:</TD><TD ALIGN=LEFT><?php 
        $emitted = false;
        for($i=0; $i<self::MAX_CAT_COUNT; $i++)
            if(!empty($this->postParams["cat".$i])) {
                if($emitted) echo ", ";
                echo htmlentities(stripslashes($this->categoryMap[$i]["name"]));
                $emitted = true;
            }
    ?></TD></TR>
          </TABLE>
    <?php 
        $this->nextMessage = "Add Album";
    }
    
    private function skipVar($name) {
        $this->emitted[$name] = "X";
    }
    
    private function panelSetFocus($name) {
        $this->focus = $name;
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
            if(empty($this->emitted[$key]))
                 echo "    <INPUT TYPE=HIDDEN NAME=$key VALUE=\"" . htmlentities(stripslashes($value)) . "\">\n";
    }
    
    private function addManagerGetTitle($seq) {
        if($this->errorMessage)
            $title = "<FONT CLASS=\"error\">$this->errorMessage</FONT>";
        else
            switch($seq) {
            case "aid":
                $title = "Enter A-File Number";
                if($this->albumAdded)
                    $title = "Album Added!  $title for next album.";
                if($this->editingAlbum)
                    $title = "Editing Add.  Press Next to review details.";
                break;
            case "addpull":
                $title = "Enter Add and Pull Dates";
                break;
            case "tag":
                $title = "Enter Album Tag";
                break;
            case "info":
                $title = "Confirm Album";
                break;
            case "cats":
                $title = "Select Reporting Categories";
                break;
            case "summary":
                $title = "Add Album";
                break;
            default:
                $title = "Enter A-File Number";
                break;
            }
        return $title;
    }
    
    public function panelNull($validate) {
        return $validate;
    }
    
    public function addManagerAdd() {
        $seq = $this->requestParams["seq"] ?? '';
    
        // We're always going to make two passes:
        //    Pass 1:  Call step $seq to validate
        //    Pass 2a: If $seq validates, call $next to display
        //    Pass 2b: If $seq doesn't validate, call $seq to redisplay
    
        for($i=0; $i<2; $i++) {
            if($i == 1) {
                // Emit header
                $title = $this->addManagerGetTitle($seq);
                echo "  <FORM id='add-manager' ACTION=\"\" METHOD=POST>\n";
                echo "    <TABLE CELLPADDING=0 CELLSPACING=0 BORDER=0>\n      <TR><TH ALIGN=LEFT>$title</TH></TR>\n      <TR><TD HEIGHT=130 VALIGN=MIDDLE>\n";
    
            }
    
            // Handle default case
            if(!$this->addPanels[$seq])
                $seq = "";
    
            // Dispatch to panel
            $next = $this->addPanels[$seq][0];
            $status = $this->$next($i==0);
            if($status)
                $seq = $this->addPanels[$seq][1];
        }
    ?>
          </TD></TR>
        </TABLE>
    <?php 
        echo "    <INPUT TYPE=SUBMIT VALUE=\"" . ($this->nextMessage?$this->nextMessage:"  Next &gt;&gt;  ") . "\">\n";
        $this->emitHidden("seq", $seq);
        $this->emitVars();
        echo "  </FORM>\n";
        UI::setFocus($this->focus);
    }
    
    public function panelSummaryEdit($validate) {
        $adddate = $this->requestParams["adddate"];
        $pulldate = $this->requestParams["pulldate"];
        $id = $this->requestParams["id"];
        $aid = $this->requestParams["aid"];
        $tag = $this->requestParams["tag"];
        $artist = $this->requestParams["artist"];
        $album = $this->requestParams["album"];
    
        if($validate && $this->requestContext->getRequest()->getMethod() == 'POST') {
            // Add the album
            $emitted = false;
            $catstr = "";
            for($i=0; $i<self::MAX_CAT_COUNT; $i++)
                if(!empty($this->postParams["cat".$i])) {
                    if($emitted) $catstr .= ",";
                    $catstr .= (string)($i+1);
                    $emitted = true;
                }
            if($this->chartDBO->updateAlbum($id, $aid, $tag, $adddate, $pulldate, $catstr))
                return true;
            else {
                $this->errorMessage = "Update failed";
                return;
            }
        }
    ?>
          <TABLE CELLPADDING=2 CELLSPACING=0 BORDER=0>
            <TR><TD ALIGN=RIGHT>Number:</TD><TH ALIGN=LEFT><?php echo $aid;?></TH></TR>
            <TR><TD ALIGN=RIGHT>Artist:</TD><TH ALIGN=LEFT><?php echo htmlentities(stripslashes($artist));?></TH></TR>
            <TR><TD ALIGN=RIGHT>Album:</TD><TH ALIGN=LEFT><?php echo htmlentities(stripslashes($album));?></TH></TR>
            <TR><TD ALIGN=RIGHT>Add Date:</TD><TD ALIGN=LEFT class='date'><?php echo $adddate;?></TD></TR>
            <TR><TD ALIGN=RIGHT>Pull Date:</TD><TD ALIGN=LEFT class='date'><?php echo $pulldate;?></TD></TR>
            <TR><TD ALIGN=RIGHT>Categories:</TD><TD ALIGN=LEFT><?php 
        $emitted = false;
        for($i=0; $i<self::MAX_CAT_COUNT; $i++)
            if(!empty($this->postParams["cat".$i])) {
                if($emitted) echo ", ";
                echo htmlentities(stripslashes($this->categoryMap[$i]["name"]));
                $emitted = true;
            }
    ?></TD></TR>
          </TABLE>
    <?php 
        $this->nextMessage = "Update Album";
    }
    
    public function addManagerEdit() {
        $id = $this->requestParams["id"];
        $seq = $this->requestParams["seq"] ?? '';
    
        $aid = $this->requestParams["aid"] ?? '';
        $tag = $this->requestParams["tag"] ?? '';
        $adddate = $this->requestParams["adddate"] ?? '';
        $pulldate = $this->requestParams["pulldate"] ?? '';
        $catlist = $this->requestParams["catlist"] ?? '';
    
        // We're always going to make two passes:
        //    Pass 1:  Call step $seq to validate
        //    Pass 2a: If $seq validates, call $next to display
        //    Pass 2b: If $seq doesn't validate, call $seq to redisplay
    
        // Update final sequence for edit operation
        $this->addPanels["summary"] = [ "panelSummaryEdit", "fin" ];
        $this->addPanels["fin"] = [ "panelNull", "" ];
    
        for($i=0; $i<2; $i++) {
            if($i == 1 && $seq != "fin") {
                // Emit header
                $title = $this->addManagerGetTitle($seq);
                echo "  <FORM id='add-manager' ACTION=\"\" METHOD=POST>\n";
                echo "    <TABLE CELLPADDING=0 CELLSPACING=0 BORDER=0>\n      <TR><TH ALIGN=LEFT>$title</TH></TR>\n      <TR><TD HEIGHT=130 VALIGN=MIDDLE>\n";
    
            }
    
            // Handle default case
            if(!$seq || !$this->addPanels[$seq]) {
                $seq = "";
    
                // Pull in the values for this album
                $row = $this->chartDBO->getAlbum($id);
                if($row) {
                    $this->requestParams["aid"] = $row["afile_number"];
                    $this->requestParams["tag"] = $row["tag"];
                    $this->requestParams["adddate"] = $row["adddate"];
                    $this->requestParams["pulldate"] = $row["pulldate"];
                    $this->requestParams["catlist"] = $row["category"];
                    $this->emitHidden("tag", $row["tag"]);
                    $this->emitHidden("adddate", $row["adddate"]);
                    $this->emitHidden("pulldate", $row["pulldate"]);
                    $this->emitHidden("catlist", $row["category"]);
                    $this->editingAlbum = true;
                }
            }
    
            if($seq == "fin") {
                echo "<P><FONT CLASS=\"header\">Album updated!</FONT></P>\n";
                $this->addManagerShowAdd($adddate);
                return;
            }
    
            // Dispatch to panel
            $next = $this->addPanels[$seq][0];
            $status = $this->$next($i==0);
            if($status)
                $seq = $this->addPanels[$seq][1];
        }
    ?>
          </TD></TR>
        </TABLE>
    <?php 
        echo "    <INPUT TYPE=SUBMIT VALUE=\"" . ($this->nextMessage?$this->nextMessage:"  Next &gt;&gt;  ") . "\">\n";
        $this->emitHidden("seq", $seq);
        $this->emitVars();
        echo "  </FORM>\n";
        UI::setFocus($this->focus);
    }
    
    public function addManagerDel() {
        $id = $this->requestParams["id"];

        // Setup the date for AddManagerShowAdd() redisplay
        $row = $this->chartDBO->getAlbum($id);
        $date = $row ? $row["adddate"] : null;
    
        if($id && $this->requestContext->getRequest()->getMethod() == 'POST')
            $this->chartDBO->deleteAlbum($id);
        $this->addManagerShowAdd($date);
    }
    
    public function addManagerCats() {
        $seq = $this->requestParams["seq"] ?? '';
        $this->addVar('seq', $seq);

        if($seq == "update" && $this->requestContext->getRequest()->getMethod() == 'POST') {
            $success = true;
            for($i=1; $success && $i<=self::MAX_CAT_COUNT; $i++) {
                $name = $this->postParams["name".$i];
                $code = $this->postParams["code".$i];
                $dir = $this->postParams["dir".$i];
                $email = $this->postParams["email".$i];
                $success &= $this->chartDBO->updateCategory($i, $name, $code, $dir, $email);
            }
            $this->addVar('success', $success);
        }

        $this->addVar('cats', $this->categoryMap);
        $this->setTemplate('currents/cats.html');
    }
    
    public function addManagerEMail() {
        $instance_chartman = $this->config->get('email.chartman');
        $date = $this->requestParams["date"];
        $address = $this->requestParams["address"] ?? '';
        $format = $this->requestParams["format"] ?? '';
    
    
        list($y,$m,$d) = explode("-", $date);
    
        if($address) {
            // Allow only alphanumeric and {@,-,.} in address
            for($i=0; $i<strlen($address); $i++) {
                $c = strtolower(substr($address, $i, 1));
                if(!($c == "@" || $c == "-" || $c == "." ||
                     ($c >= "0" && $c <= "9") ||
                     ($c >= "a" && $c <= "z")))
                    break;
            }
    
            if($i != strlen($address)) {
                echo "  <P CLASS=\"header\">E-Mail address is invalid.</P>\n";
            } else {
                // Fetch the add        
                $albums = $this->chartDBO->getAdd($date)->asArray();
                $this->libraryDBO->markAlbumsReviewed($albums, 0, true);

                foreach($albums as &$row) {
                    $row['body'] = $row['review'] ??= '';
                    $row['tracks'] = '';

                    if($row['review'] && preg_match('/(.+?)(?=(\r?\n)[\p{P}\p{S}\s]*\d+[\p{P}\p{S}\d]*\s)/su',
                            $row['review'], $matches) && $matches[1]) {
                        $row['tracks'] = trim(mb_substr($row['review'], mb_strlen($matches[1])));
                        $row['body'] = $matches[1];
                    }
                }

                $station = $this->config->get('station_title');
                $from = "$station <$instance_chartman>";
                $subject = "$station: Adds for $date";

                $boundary = "zk-part-" . md5(uniqid(rand()));
                $mime = "Content-Type: multipart/" .
                         ($format == "tab" ? "mixed" : "alternative") .
                         "; boundary=\"";
                $mime .= $boundary . "\"\r\nMIME-Version: 1.0\r\n";

                // Setup the headers
                $headers = "From: $from\r\n$mime";

                $vars = [];
                $vars['albums'] = $albums;
                $vars['baseUrl'] = $this->requestContext->getRequest()->getBaseUrl();
                $vars['entry'] = new PlaylistEntry();
                $vars['CATMAP'] = $this->categoryMap;
                $vars['date'] = $date;
                $vars['dateSpec'] = $this->requestContext->getRequest()->isUsLocale() == 'en_US' ? 'F j, Y' : 'j F Y';
                $vars['boundary'] = $boundary;

                $template = $this->templateFactory->load($format == 'tab' ?
                                    'currents/emailCSV.txt' :
                                    'currents/emailText.html');
                $body = $template->render($vars);

                // send the mail
                $stat = mail($address, $subject, $body, $headers);

                // Check for errors
                if(!$stat) {
                    echo "  <P CLASS=\"header\">Possible Problem Sending E-Mail</P>\n";
                    echo "  <P>There may have been a problem sending your e-mail.  ";
                    echo "</P>\n";
                } else {
                    echo "  <P CLASS=\"header\">E-Mail Sent!</P>\n";
                    echo "  <P>Please check to see whether your e-mail was ";
                    echo "received.  If not, you may try again.</P>\n";
                }
            }
            echo "  <HR>\n";
        }
    ?>
      <FORM id='add-manager' ACTION="" METHOD=POST>
        <TABLE CELLPADDING=2 BORDER=0>
          <TR><TD ALIGN=RIGHT>Add For:</TD><TD ALIGN=LEFT><?php echo date("j F Y", mktime(0,0,0,$m,$d,$y));?></TD></TR>
          <TR><TD ALIGN=RIGHT>E-Mail To:</TD><TD ALIGN=LEFT><INPUT TYPE=TEXT NAME=address VALUE="<?php echo htmlentities($address);?>" CLASS=INPUT SIZE=30></TD></TR>
          <TR><TD ALIGN=RIGHT>Format:</TD><TD ALIGN=LEFT><INPUT TYPE=RADIO NAME=format VALUE="normal" CHECKED>Normal&nbsp;(for&nbsp;Noise)&nbsp;&nbsp;&nbsp;<INPUT TYPE=RADIO NAME=format VALUE="tab">Tab&nbsp;Delimited</TD></TR>
          <TR><TD></TD><TD><INPUT TYPE=SUBMIT VALUE=" E-Mail Add "></TD></TR>
        </TABLE>
        <INPUT TYPE=HIDDEN NAME=date VALUE="<?php echo $date;?>">
        <INPUT TYPE=HIDDEN NAME=action VALUE="addmgr">
        <INPUT TYPE=HIDDEN NAME=subaction VALUE="addsemail">
      </FORM>
    <?php 
        UI::setFocus("address");
    }
    
    private function aFileActivityGetReport(&$records, &$albums) {
        while($row = $records->fetch()) {
            $userName = $this->libraryDBO->search(LibraryStore::PASSWD_NAME, 0, 1, $row["dj"]);
            if(sizeof($userName) && $userName[0]["realname"])
                $row["name"] = $userName[0]["realname"];
            else
                $row["name"] = $row["dj"];
    
            if($row["total"] > 0)
                $row["percent"] = round($row["afile"] / $row["total"] * 100);
            else
                $row["percent"] = 0;
    
            $start = substr($row["showtime"], 0, 2);
            $end = substr($row["showtime"], 5, 2);
    
            if($end < $start)
                $end += 24;
            $duration = $end - $start;
            if($duration == 0)
                $duration = 3;
            $row["duration"] = $duration;
    
            $albums[] = $row;
        }
    }
    
    private function aFileActivityEmitReport(&$records, $subaction, $static=0) {
        $total = 0;
        $afile = 0;
        $lastShowEnd = self::DAY_START_TIME;
        $lastDate = null;
        $lastDateRaw = null;

        // Get albums into array
        $shows = [];
        $this->aFileActivityGetReport($records, $shows);

        $result = [];
        foreach($shows as $show) {
            $showTime = $show["showtime"];
            $startStopAr = explode("-", $showTime);
            $showStart = $startStopAr[0];
            $showEnd = $startStopAr[1];
            list($y, $m, $d) = explode("-", $show["showdate"]);
            $showDate = date("D", mktime(0,0,0,$m,$d,$y));

            if($showDate != $lastDate ) {
                if($showStart != self::DAY_END_TIME &&
                        $lastDate && $lastShowEnd != self::DAY_END_TIME) {
                    $result[] = [
                        'noplaylist' => true,
                        'date' => $lastDateRaw . " " . $lastDate,
                        'time' => $lastShowEnd . "-" . self::DAY_END_TIME
                    ];
                }
            } else if($showStart > $lastShowEnd &&
                        $showStart != self::DAY_START_TIME) {
                // insert no playlist row if there is a gap in the regular 
                // program day, eg 6am - 11:59:59pm.
                $result[] = [
                    'noplaylist' => true,
                    'date' => $show['showdate'] . " " . $showDate,
                    'time' => $lastShowEnd . "-" . $showStart
                ];
            }

            $lastShowEnd = $showEnd;
            $lastDate = $showDate;
            $lastDateRaw = $show['showdate'];

            $show["date"] = $show['showdate'] . ' ' . $showDate;
            $show["time"] = $showTime;
            $show["noquota"] = $show["afile"] < $show["duration"] * self::MIN_REQUIRED;
            $result[] = $show;
            $total += $show["total"];
            $afile += $show["afile"];
        }
    
        $percent = 0;
        if($total > 0)
            $percent = round($afile / $total * 100);

        $this->addVar('shows', $result);
        $this->addVar('total', $total);
        $this->addVar('afile', $afile);
        $this->addVar('percent', $percent);
    }
    
    public function aFileActivityShowWeekly() {
        $dates = $this->chartDBO->getChartDates(52)->asArray();
        $this->addVar('dates', $dates);
        $first = count($dates) ? $dates[0]['week'] : null;
        $date = $this->requestContext->getRequest()->getRequestParam("date", $first);
        $this->addVar('seldate', $date);
        $this->setTemplate('currents/activity.html');

        if($date) {
            $records = $this->chartDBO->getWeeklyActivity($date);
            $this->aFileActivityEmitReport($records, "activity");
        }
    }

    public function emitPrintableCurrentFile() {
        $results = $this->chartDBO->getCurrents(date("Y-m-d"));
        $this->addManagerEmitAlbums($results, "", true, true);
        $this->setTemplate('currents/export.html');
    }

    public function processRequest() {
        $copy = $this->withRequestParams();
        $copy->emitPrintableCurrentFile();
        $copy->requestContext->getResponse()->setContent($copy->render());
    }
}
