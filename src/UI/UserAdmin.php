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

use ZK\Persistence\ChartStore;
use ZK\Persistence\DJStore;
use ZK\Persistence\LibraryStore;
use ZK\Persistence\UserStore;
use ZK\Engine\RequestContext;

use ZK\UI\UICommon as UI;

class UserAdmin extends MenuItem {
    private static $actions = [
        [ "adminUsers", "settings" ],
        [ "contact", "contact" ],
        [ "contactGuidelines", "contact" ],
    ];

    private $action;
    private $subaction;

    public function __construct(
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
        protected ChangePass $changePass,
        protected ChartStore $chartDBO,
        protected DJStore $djDBO,
        protected UserStore $userDBO,
        protected LibraryStore $libraryDBO,
    ) {
        parent::__construct($requestContext, $templateFactory);
    }

    public function processLocal($action, $subaction) {
        $this->action = $action;
        $this->subaction = $subaction;
        $this->dispatchAction($action, self::$actions);
    }

    public function settings() {
        if(substr($this->subaction, -1) != "_") {
            UI::emitJS("js/useradmin.js");
            UI::emitJS("js/zklistbox.js");
        }
        return $this->dispatchSubaction($this->action, $this->subaction);
    }

    public function contact() {
        $cats = $this->chartDBO->getCategories();

        $cats = array_filter($cats, fn($cat) => $cat['name']);
        usort($cats, fn($a, $b) => $a['name'] <=> $b['name']);

        $genres = array_map(function($cat) {
            $director = explode(':', $cat['director']);
            $isCompound = count($director) > 1;
            return [
                'name' => $isCompound ? $director[0] : "{$cat['name']} Director",
                'director' => trim($director[$isCompound ? 1 : 0]),
                'email' => $cat['email']
            ];
        }, $cats);

        $this->addVar("genres", $genres);
        $this->setTemplate("contact.html");
    }

    public function updateAirnames() {
        UI::emitJS("js/playlists.pick.js");

        $validate = $this->requestContext->getRequest()->getPostParam("validate", false);
        $multi = $this->requestContext->getRequest()->getRequestParam("multi", false);
        $url = $this->requestContext->getRequest()->getRequestParam("url", '');
        $email = $this->requestContext->getRequest()->getRequestParam("email", '');
        $airname = $this->requestContext->getRequest()->getRequestParam("airname", '');
        $name = trim($this->requestContext->getRequest()->getRequestParam("name", ''));

        if($validate && $airname) {
            // Update DJ info
            $success = $this->djDBO->updateAirname($name,
                     $this->requestContext->getSession()->getUser(), $url, $email,
                     $multi?0:$airname);
            if($success) {
                echo "<B>Your airname has been updated.</B>\n";
                return;
            } else
                echo "<B><FONT CLASS=\"error\">'$name' is invalid or already exists.</FONT></B>";
            // fall through...
        }
        $airnames = $this->djDBO->getAirnames(
                     $this->requestContext->getSession()->getUser(), $airname)->asArray();

        switch(sizeof($airnames)) {
        case 0:
            // No airnames
    ?>
    <P><B><FONT CLASS="error">You have no airnames</FONT></B></P>
    <P>Publish at least one playlist or music review to create
       an airname.</P>
    <?php
            break;
        case 1:
            // Only one airname; emit form
    ?>
    <FORM id="update-airname" ACTION="?" METHOD=POST>
    <h3 class='no-margin'>Update airname '<?php echo $airnames[0]['airname'];?>'</h3>
    <TABLE CELLPADDING=2 BORDER=0>
      <TR><TD ALIGN=RIGHT>Airname:</TD>
        <TD><INPUT id='name' TYPE=TEXT NAME=name required VALUE="<?php echo $name?$name:$airnames[0]['airname'];?>" CLASS=input MAXLENGTH=<?php echo DJStore::MAX_AIRNAME_LENGTH . ($name?" data-focus":"");?> SIZE=40></TD></TR>
      <TR><TD ALIGN=RIGHT>URL:</TD>
        <TD><INPUT TYPE=TEXT NAME=url VALUE="<?php echo $url?$url:$airnames[0]['url'];?>" CLASS=input SIZE=40 MAXLENGTH=80<?php echo $name?"":" data-focus"; ?>></TD></TR>
      <TR><TD ALIGN=RIGHT>e-mail:</TD>
        <TD><INPUT TYPE=TEXT NAME=email VALUE="<?php echo $email?$email:$airnames[0]['email'];?>" CLASS=input SIZE=40 MAXLENGTH=80></TD></TR>
    <?php
            // Suppress the account update option for local-only accounts,
            // as they tend to be shared.
            if($multi && !$this->requestContext->getSession()->isAuth("g"))
                echo "  <TR><TD>&nbsp</TD><TD><INPUT id='multi' TYPE=CHECKBOX NAME=multi>&nbsp;Check here to apply the URL and e-mail to all of your DJ airnames</TD></TR>";
    ?>
      <TR><TD COLSPAN=2>&nbsp;</TD></TR>
      <TR><TD>&nbsp;</TD><TD><INPUT TYPE=SUBMIT VALUE="  Update  ">
              <INPUT TYPE=HIDDEN NAME=airname VALUE="<?php echo $airnames[0]['id'];?>">
              <INPUT TYPE=HIDDEN id='oldname' VALUE="<?php echo $airnames[0]['airname'];?>">
              <INPUT TYPE=HIDDEN NAME=action VALUE="adminUsers">
              <INPUT TYPE=HIDDEN NAME=validate VALUE="y"></TD></TR>
    </TABLE>
    </FORM>
    <?php
            break;
        default:
            // Multiple airnames; emit airname selection form
    ?>
    <FORM class="selector" ACTION="?" METHOD=POST>
    <h3 class='no-margin'>Select Airname:</h3>
    <TABLE CELLPADDING=0 BORDER=0><TR><TD>
    <ul tabindex='0' class='selector listbox no-text-select' data-name='airname'>
    <?php
            foreach($airnames as $row) {
                 echo "  <li data-value=\"$row[0]\">$row[1]</li>\n";
            }
    ?>
    </ul></TD></TR>
    <TR><TD>
        <SCRIPT><!--
           $().ready(function() {
               $("ul.selector").zklistbox().trigger('focus');
           });
        // -->
        </SCRIPT>
    <INPUT TYPE=SUBMIT VALUE=" Next &gt;&gt; ">
    <INPUT TYPE=HIDDEN NAME=airname VALUE="">
    <INPUT TYPE=HIDDEN NAME=action VALUE="adminUsers">
    <INPUT TYPE=HIDDEN NAME=multi VALUE="y">
    </TD></TR></TABLE>
    </FORM>
    <?php
            break;
        }
    }

    public function manageKeys() {
        if($this->requestContext->getRequest()->getPostParam("newKey", false)) {
            $newKey = sha1(uniqid(rand()));
            $this->userDBO->addAPIKey($this->requestContext->getSession()->getUser(), $newKey);
        } else if($this->requestContext->getRequest()->getPostParam("deleteKey", false)) {
            $selKeys = [];
            foreach($this->requestContext->getRequest()->getPostParams() as $key => $value) {
                if(substr($key, 0, 2) == "id" && $value == "on")
                    $selKeys[] = substr($key, 2);
            }
            if(sizeof($selKeys))
                $this->userDBO->deleteAPIKeys($this->requestContext->getSession()->getUser(), $selKeys);
        }

        $keys = $this->userDBO->getAPIKeys($this->requestContext->getSession()->getUser())->asArray();
        $this->setTemplate("apikeys.html");
        $this->addVar("keys", $keys);
    }

    public function changePass() {
        $this->changePass->withContextFrom($this)->processLocal("adminUsers", "changePass");
    }

    private function emitColumnHeader($header, $selected = false) {
        echo "    <TH" . ($selected?" class='initial-sort-col'":"").">$header</TH>\n";
    }

    private function emitFullName($name) {
        return preg_replace('/^(.*)(?= )/',
                    "<span class='given-name'>$1</span>", $name);
    }
    
    public function adminUsers() {
        $seq = $this->requestContext->getRequest()->getRequestParam("seq", '');
        $uid = $this->requestContext->getRequest()->getRequestParam("uid", 0);
        $auName = $this->requestContext->getRequest()->getRequestParam("auName", '');
        $auPass = $this->requestContext->getRequest()->getRequestParam("auPass", '');
        $auGroups = $this->requestContext->getRequest()->getRequestParam("auGroups", '');
        $auExpire = $this->requestContext->getRequest()->getRequestParam("auExpire", '');

        if($seq == "editUser" && $this->requestContext->getRequest()->getMethod() == 'POST') {
            // Commit the changes
            $user = $this->libraryDBO->search(LibraryStore::PASSWD_NAME, 0, 1, $uid);
            if(sizeof($user)) {
                if($this->userDBO->updateUser($uid, $auPass, $auName, $auGroups, $auExpire))
                    echo "<B><FONT CLASS=\"subhead2\">$uid successfully updated</FONT></B>\n";
                else
                    echo "<B><FONT COLOR=\"#ff0000\">Update user failed.  Try again later.</FONT></B>\n";
            } else
                echo "<B><FONT COLOR=\"#ff0000\">Invalid user.  Update failed.</FONT></B>\n";
        } else if($seq == "addUser" && $this->requestContext->getRequest()->getMethod() == 'POST') {
          if($uid) {
             // force dummy password for new user if none supplied
             if(!strlen(trim($auPass)))
                 $auPass = md5(uniqid(rand()));
             if($this->userDBO->insertUser($uid, $auPass, $auName, $auGroups, $auExpire))
               echo "<B><FONT CLASS=\"subhead2\">$uid successfully added</FONT></B>\n";
             else
               echo "<B><FONT COLOR=\"#ff0000\">Add user failed.  Try again later.</FONT></B>\n";
          } else
             $seq = "newUser";
        }
        if($seq == "newUser") {
    ?>
    <FORM ACTION="?" METHOD=POST>
    <TABLE CELLPADDING=2 CELLSPACING=2">
      <TR>
        <TD ALIGN=RIGHT>Login:</TD>
        <TD><INPUT TYPE=TEXT NAME=uid SIZE=32 data-focus autocomplete='new-password'></TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Name:</TD>
        <TD><INPUT TYPE=TEXT NAME=auName SIZE=32 autocomplete='new-password'></TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Password:</TD>
        <TD><INPUT TYPE=PASSWORD NAME=auPass SIZE=15 autocomplete='new-password'></TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Groups:</TD>
        <TD><INPUT TYPE=TEXT NAME=auGroups SIZE=15></TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Expiration:</TD>
        <TD><INPUT TYPE=TEXT NAME=auExpire SIZE=15></TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD><INPUT TYPE=SUBMIT CLASS=submit VALUE=" Add User "></TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD>&nbsp;</TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD>Groups:<BR>
           d = disabled account<BR>
           g = station-only login<BR>
           m = music library editor<BR>
           n = a-file add manager<BR>
           v = vaultkeeper (duplicate any playlist)<BR>
           x = administrator</TD>
      </TR>
    </TABLE>
    <INPUT TYPE=HIDDEN NAME=action VALUE="adminUsers">
    <INPUT TYPE=HIDDEN NAME=subaction VALUE="users">
    <INPUT TYPE=HIDDEN NAME=seq VALUE="addUser">
    </FORM>
    <?php
            return;
        } else if($seq == "selUser") {
            $user = $this->libraryDBO->search(LibraryStore::PASSWD_NAME, 0, 1, $uid);
            if(sizeof($user)) {
                // Emit edit user form
    ?>
    <FORM ACTION="?" METHOD=POST>
    <TABLE CELLPADDING=2 CELLSPACING=2>
      <TR>
        <TD>&nbsp;</TD>
        <TD WIDTH="100%"><h3 class='no-margin'><?php echo $uid;?></h3></TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD>&nbsp;</TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Name:</TD>
        <TD><INPUT TYPE=TEXT NAME=auName VALUE="<?php echo $user[0]["realname"];?>" data-focus SIZE=32 autocomplete='new-password'></TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Password:</TD>
        <TD><INPUT TYPE=PASSWORD NAME=auPass SIZE=15 autocomplete='new-password'></TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Groups:</TD>
        <TD><INPUT TYPE=TEXT NAME=auGroups VALUE="<?php echo $user[0]["groups"];?>" SIZE=15></TD>
      </TR><TR>
        <TD ALIGN=RIGHT>Expiration:</TD>
        <TD><INPUT TYPE=TEXT NAME=auExpire VALUE="<?php echo $user[0]["expires"];?>" SIZE=15></TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD><INPUT TYPE=SUBMIT CLASS=submit VALUE=" Update User "></TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD>&nbsp;</TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD>Groups:<BR>
           d = disabled account<BR>
           g = station-only login<BR>
           m = music library editor<BR>
           n = a-file add manager<BR>
           v = vaultkeeper (duplicate any playlist)<BR>
           x = administrator</TD>
      </TR>
    </TABLE>
    <INPUT TYPE=HIDDEN NAME=uid VALUE="<?php echo $uid;?>">
    <INPUT TYPE=HIDDEN NAME=action VALUE="adminUsers">
    <INPUT TYPE=HIDDEN NAME=subaction VALUE="users">
    <INPUT TYPE=HIDDEN NAME=seq VALUE="editUser">
    </FORM>
    <?php
                return;
            }
        }
    ?>
    <P>
    <FORM ACTION="?" METHOD=POST>
    <INPUT TYPE=SUBMIT CLASS=submit VALUE="  New User  ">
    <INPUT TYPE=HIDDEN NAME=action VALUE="adminUsers">
    <INPUT TYPE=HIDDEN NAME=subaction VALUE="users">
    <INPUT TYPE=HIDDEN NAME=seq VALUE="newUser">
    <INPUT TYPE=HIDDEN id='nameCol' VALUE='1'>
    </FORM>
    </P>
    <?php 
        // Emit the column headers
        echo "<P><TABLE class='sortable-table' style='display: none'>\n  <THEAD><TR>\n";
        $this->emitColumnHeader("User", true);
        $this->emitColumnHeader("Name");
        $this->emitColumnHeader("Groups");
        $this->emitColumnHeader("Expiration");
        $this->emitColumnHeader("Last Login");
        echo "  </TR></THEAD>\n";
    
        // Get and sort the user list
        $users = $this->userDBO->getUsers()->asArray();
    
        // Emit the user list
        foreach($users as $user) {
            if(!strlen($user["name"]))
                continue;
            if($user["name"] == $uid)
                $class = "noQuota";
            else
                $class = "hborder"; 
            echo "  <TR CLASS=\"$class\"><TD><A CLASS=\"nav\" HREF=\"?action=adminUsers&amp;subaction=users&amp;seq=selUser&amp;uid=" . $user["name"] . "\">" . $user["name"] . "</A></TD><TD>" .
                        $this->emitFullName($user["realname"]) . "</TD><TD>" .
                        $user["groups"] . "&nbsp;</TD><TD CLASS='date'>" .
                        $user["expires"] . "&nbsp;</TD><TD CLASS='date'>" .
                        $user["lastlogin"] . "&nbsp;</TD></TR>\n";
        }
        echo "</TABLE>\n";
    }
    
    public function adminAirnames() {
        $seq = $this->requestContext->getRequest()->getRequestParam("seq", '');
        $uid = $this->requestContext->getRequest()->getRequestParam("uid", 0);
        $aid = $this->requestContext->getRequest()->getRequestParam("aid", 0);
    
        if($seq == "editAirname" && $this->requestContext->getRequest()->getMethod() == 'POST') {
           if($uid) {
              // Get the airname
              $result = $this->djDBO->getAirnames(0, $aid);
              $row = $result->fetch();
    
              // Reassign the airname, playlists, and reviews
              $success = $this->djDBO->reassignAirname($aid, $row['name'], $uid) > 0;
    
              if($success) {
                  echo "<B><FONT CLASS=\"subhead2\">".$row["airname"]." successfully updated</FONT></B>\n";
              } else
                  echo "<B><FONT COLOR=\"#ff0000\">Airname user failed.  Try again later.</FONT></B>\n";
           } else
              $seq = "selAirname";
        }
        if($seq == "selAirname") {
            $result = $this->djDBO->getAirnames(0, $aid);
            $row = $result->fetch();
    ?>
    <FORM ACTION="?" METHOD=POST>
    <TABLE CELLPADDING=2 CELLSPACING=2 WIDTH="100%">
      <TR>
        <TD>&nbsp;</TD>
        <TD WIDTH="100%"><h3 class='no-margin'><?php echo $row["airname"];?></h3></TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD>&nbsp;</TD>
      </TR><TR>
        <TD ALIGN=RIGHT>User:</TD>
        <TD><?php echo $row["name"]." (".$row["realname"].")";?></TD>
      </TR><TR>
        <TD ALIGN=RIGHT VALIGN=TOP>Move&nbsp;To:</TD>
        <TD>
          <ul tabindex='0' class='selector listbox no-text-select' data-name='uid'>
    <?php
            $result = $this->userDBO->getUsers();
            while($row = $result->fetch()) {
                echo "        <li data-value=\"".$row["name"]."\">".$row["name"].
                     " (".$row["realname"].")</li>\n";
            }
    ?>
          </ul>
        </TD>
      </TR><TR>
        <TD>&nbsp;</TD>
        <TD><INPUT TYPE=SUBMIT CLASS=submit VALUE=" Move Airname "></TD>
      </TR>
    </TABLE>
    <SCRIPT><!--
    $().ready(function() {
        $("ul.selector").zklistbox().trigger('focus');
    });
    // -->
    </SCRIPT>
    <INPUT TYPE=HIDDEN NAME=uid VALUE="">
    <INPUT TYPE=HIDDEN NAME=aid VALUE="<?php echo $aid;?>">
    <INPUT TYPE=HIDDEN NAME=action VALUE="adminUsers">
    <INPUT TYPE=HIDDEN NAME=subaction VALUE="airnames">
    <INPUT TYPE=HIDDEN NAME=seq VALUE="editAirname">
    </FORM>
    <?php
            return;
        }
    
        // Emit the column headers
        echo "<P><TABLE class='sortable-table' style='display: none'>\n  <THEAD><TR>\n";
        $this->emitColumnHeader("Airname", true);
        $this->emitColumnHeader("User");
        $this->emitColumnHeader("Name");
        echo "  </TR></THEAD>\n";
    
        // Get and sort the airname list
        $users = $this->djDBO->getAirnames()->asArray();
    
        // Emit the airnames list
        foreach($users as $user) {
            if(!$user["name"])
                continue;
            if($user["id"] == $aid)
                $class = "noQuota";
            else
                $class = "hborder"; 
            echo "  <TR CLASS=\"$class\"><TD><A CLASS=\"nav\" HREF=\"?subaction=airnames&amp;action=adminUsers&amp;seq=selAirname&amp;aid=" . $user["id"] . "\">" . $user["airname"] . "</A></TD><TD>" .
                        $user["name"] . "</TD><TD>" .
                        $this->emitFullName($user["realname"]) . "&nbsp;</TD></TR>\n";
        }
        echo "</TABLE>\n";
        echo "<FORM>\n";
        echo "    <INPUT TYPE=HIDDEN id='nameCol' VALUE='2'>\n";
        echo "</FORM>\n";
    }
}
