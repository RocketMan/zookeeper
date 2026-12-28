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

use Psr\Container\ContainerInterface;

use ZK\Controllers\Controller;
use ZK\Controllers\SSOCommon;
use ZK\Controllers\Turnstile;
use ZK\Engine\Config;
use ZK\Engine\RequestContext;
use ZK\Engine\TemplateFactory;
use ZK\Engine\Zookeeper;
use ZK\Persistence\UserStore;

use ZK\UI\UICommon as UI;

use JSMin\JSMin;

class MenuEntry {
    private const FIELDS = [ 'access', 'action', 'label', 'implementation', 'subactions' ];

    private $entry;

    public function __construct($entry) {
        $this->entry = $entry;
    }

    public function __get($var) {
        $index = array_search($var, self::FIELDS);
        return $index !== false ? $this->entry[$index] : null;
    }
}

class RequestState {
    public string $action;
    public string $subaction;
    public bool $ssoUser;
    public ?string $dn;
}

class UIController implements Controller {
    protected $menu;

    public function __construct(
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFact,
        protected SSOCommon $ssoCommon,
        protected ContainerInterface $container,
        protected Turnstile $turnstile,
        protected Editor $editor,
        protected Config $config,
        protected UserStore $userDBO,
    ) {
        // UI configuration
        $this->menu = $config->withConfigFrom('ui_config', 'menu');
        $customMenu = $config->get('custom_menu');
        if ($customMenu)
            $this->menu = $this->menu->merge($customMenu);
    }

    /**
     * return menu item that matches the specified action
     */
    protected function match($action) {
        return $this->menu->iterate(function($entry) use($action) {
            $item = new MenuEntry($entry);
            $itemAction = $item->action;
            if($itemAction == $action || substr($itemAction, -1) == '%' &&
                    substr($itemAction, 0, -1) == substr($action, 0, strlen($itemAction)-1))
                return $item;
        });
    }

    /**
     * dispatch action to the appropriate menu item/command target
     */
    public function dispatch($action, $subaction): MenuItem {
        $item = $this->match($action);

        // If no action was selected or if action is unauthorized,
        // default to the first one
        if(!$item || !$this->requestContext->getSession()->isAuth($item->access))
            $item = new MenuEntry($this->menu->default());

        $implClass = $item->implementation;
        $menuItem = $this->container->get($implClass)->withSubactions($item->subactions);
        $menuItem->process($action, $subaction);
        return $menuItem;
    }

    /**
     * indicate whether the specified action is authorized for the session
     */
    public function isActionAuth($action) {
        $item = $this->match($action);
        return !$item || $this->requestContext->getSession()->isAuth($item->access);
    }

    /**
     * compose the menu for the current session
     */
    public function composeMenu($action) {
        $result = [];
        $active = false;
        $this->menu->iterate(function($entry) use(&$result, &$active, $action) {
            $item = new MenuEntry($entry);
            $itemAction = $item->action;
            if($item->label && $this->requestContext->getSession()->isAuth($item->access)) {
                $baseAction = substr($itemAction, -1) == '%'?
                            substr($itemAction, 0, -1):$itemAction;
                $selected = $itemAction == $action ||
                        substr($itemAction, -1) == '%' &&
                        substr($itemAction, 0, -1) ==
                                substr($action, 0, strlen($itemAction) - 1);
                $active |= $selected;
                $result[] = [ 'action' => $baseAction,
                              'label' => $item->label,
                              'selected' => $selected ];
            }
        });

        if(!$active && count($result) &&
                $this->requestContext->getSession()->isAuth("u") &&
                $action == "loginValidate")
            $result[0]['selected'] = true;

        return $result;
    }

    public function processRequest() {
        $state = new RequestState();
        $state->action = $this->requestContext->getRequest()->getRoutingParam('action');
        $state->subaction = $this->requestContext->getRequest()->getRoutingParam('subaction');

        // preProcessRequest can side-effect $state
        if (!$this->preProcessRequest($state))
            return;

        $isJson = substr($this->requestContext->getRequest()->getServerParam('HTTP_ACCEPT', ''), 0, 16) === 'application/json';
        $response = $this->requestContext->getResponse();
        $response->addHeader("X-Powered-By", Zookeeper::UA);
        $response->addHeader("Cache-Control", "no-cache");
        if ($isJson) {
            $response->addHeader("Content-Type", "application/json");
            ob_start();
            $this->dispatch($state->action, $state->subaction);
            $data = ob_get_contents();
            ob_end_clean();
            if (!$response->getContent() && $data)
                $response->setContent($data);
        } else {
            ob_start();
            $menuItem = $this->emitMain($state);
            $data = ob_get_contents();
            ob_end_clean();

            $this->templateFact->setContext($this->composeMenu($state->action), $menuItem, $data, $state->action, $state->subaction);
            $template = $this->templateFact->load('index.html');
            $response->setContent($template->render($menuItem ? $menuItem->getTemplateVars() : []));
        }
    }

    protected function preProcessRequest($state): bool {
        // Validate the requested action is authorized
        if(!empty($state->action) &&
                !$this->isActionAuth($state->action) &&
                $state->action != "loginValidate" &&
                $state->action != "logout") {
            $state->action = "invalidAction";
        }

        // Turnstile validation
        if(!$this->turnstile->validate()) {
            // preset the test cookie to avoid an additional redirect
            $this->requestContext->getResponse()->setCookie('testcookie', 'testcookie');
            $rq = [
                'target' => 'turnstile',
                'checkCookie' => 1,
                'location' => $this->requestContext->getRequest()->getRequestTarget(),
            ];
            $this->requestContext->getResponse()->doHttpRedirect($this->requestContext->getRequest()->getBaseUrl(), $rq);
            return false;
        }

        // Setup/teardown a session
        switch($state->action) {
        case "loginValidate":
            if(!$this->requestContext->getSession()->isAuth("u") &&
                    ($user = $this->requestContext->getRequest()->getRequestParam("user")) &&
                    ($pass = $this->requestContext->getRequest()->getRequestParam("password")))
                if (!$this->doLogin($user, $pass))
                    return false;
            break;
        case "ssoOptions":
            if($this->doSSOOptions($state))
                return false;
            break;
        case "login":
            if($this->checkCookiesEnabled())
                return false;
            break;
        case "logout":
            $this->doLogout($state);
            break;
        case "find":
            // redirect full-text search URLs from v2.x
            $params = [
                'action' => 'search',
                's' => 'all',
                'n' => $this->requestContext->getRequest()->getRequestParam('search', ''),
            ];

            $this->requestContext->getResponse()->doHttpRedirect(
                $this->requestContext->getRequest()->getBaseUrl(),
                $params,
                301, // 301 Moved Permanently
            );

            return false;
        case "viewDJReviews":
            // redirect DJ review URLs from v2.x
            $params = [
                'action' => 'viewRecent',
                'subaction' => 'viewDJ',
                'seq' => 'selUser',
                'viewuser' => $this->requestContext->getRequest()->getRequestParam('n', ''),
            ];

            $this->requestContext->getResponse()->doHttpRedirect(
                $this->requestContext->getRequest()->getBaseUrl(),
                $params,
                301, // 301 Moved Permanently
            );

            return false;
        case "viewList":
        case "viewListById":
        case "viewDJ":
            // redirect playlist URLs from v2.x
            $params = array_merge(
                $this->requestContext->getRequest()->getQueryParams(),
                $this->requestContext->getRequest()->getPostParams()
            );
            $params["subaction"] = $params["action"];
            $params["action"] = "";

            $this->requestContext->getResponse()->doHttpRedirect(
                $this->requestContext->getRequest()->getBaseUrl(),
                $params,
                301, // 301 Moved Permanently
            );

            return false;
        case "viewDate":
            // redirect playlist URLs from the legacy date picker
            $pid = $this->requestContext->getRequest()->getRequestParam("playlist");
            $params = [
                'subaction' => $pid ? 'viewListById' : 'viewList',
            ];
            if ($pid)
                $params['playlist'] = $pid;

            $this->requestContext->getResponse()->doHttpRedirect(
                $this->requestContext->getRequest()->getBaseUrl(),
                $params,
                301, // 301 Moved Permanently
            );

            return false;
        }

        return true;
    }

    protected function emitMain($state): ?MenuItem {
        switch($state->action) {
        case "login":
            $this->emitLogin();
            break;
        case "loginHelp":
            $this->emitLoginHelp();
            break;
        case "invalidSession":
        case "ssoInvalidDomain":
        case "ssoInvalidAssertion":
        case "ssoError":
        case "cookiesDisabled":
            $this->emitLogin($state);
            break;
        case "ssoOptions":
            $this->doSSOOptionsPage();
            break;
        case "logout":
            $this->emitLogout($state);
            break;
        case "loginValidate":
            if(!$this->emitLoginValidate())
                break;
            // login validation successful
            // fall through...
        case "invalidAction":
            // user is not authorized for requested action
            // treat as unknown action and display home page
            // fall through...
        default:
            // dispatch action
            return $this->dispatch($state->action, $state->subaction);
        }

        return null;
    }

    protected function emitLogin($invalid="") {
        $displayLoginForm = false;
?>
    <FORM ACTION="?" METHOD=POST>
    <TABLE CELLPADDING=2>
<?php 
        switch ($invalid) {
        case "badCredentials":
            if($this->requestContext->getSession()->isAuth("g"))
                echo "  <TR><TD>&nbsp;</TD><TD><B><FONT CLASS=\"error\">This login can be used only at the station.</FONT></B></TD></TR>\n";
            else if($this->requestContext->getSession()->isAuth("d"))
                echo "  <TR><TD>&nbsp;</TD><TD><B><FONT CLASS=\"error\">This login is disabled.  Please contact the <A HREF=\"mailto:".$this->config->get('email.md')."\">Music Director</A>.</FONT></B></TD></TR>\n";
            else
                echo "  <TR><TD>&nbsp;</TD><TD><B><FONT CLASS=\"error\">Invalid User or Password</FONT></B></TD></TR>\n";
            $displayLoginForm = true;
            break;
        case "invalidSession":
            echo "  <TR><TD>&nbsp;</TD><TD><B><FONT CLASS=\"error\">Your session has expired.  You must login again.</FONT></B></TD></TR>\n";
            break;
        case "ssoInvalidDomain":
            echo "  <TR><TD>&nbsp;</TD><TD><B><FONT CLASS=\"error\">Google login is supported only for ".htmlentities($this->config->get('station'))." accounts.</FONT></B></TD></TR>\n";
            break;
        case "ssoInvalidAssertion":
            echo "  <TR><TD>&nbsp;</TD><TD><B><FONT CLASS=\"error\">Google authentication was not successful.</FONT></B></TD></TR>\n";
            break;
        case "ssoError":
            echo "  <TR><TD>&nbsp;</TD><TD><B><FONT CLASS=\"error\">There was a problem accessing Google authentication.  Please try again later.</FONT></B></TD></TR>\n";
            break;
        case "cookiesDisabled":
            echo "  <TR><TD>&nbsp;</TD><TD><P><B><FONT CLASS=\"error\">You must enable cookies to login to Zookeeper Online.</FONT></B></P>".
            "<P>Enable cookies in your browser for the website '".
            $this->requestContext->getSession()->getClientScheme()."://".$this->requestContext->getRequest()->getUri()->getHost().
            "/' and try again.</P>".
            "<P>For information on how we use cookies, see the ".
            "<A HREF='PRIVACY.md' TARGET='_blank'>Privacy Policy</A>.</TD></TR>\n";
            break;
        case "":
            echo "  <TR><TD></TD><TD CLASS=\"sub\">AUTHORIZED USE ONLY!<BR>\n";
            $displayLoginForm = true;
            break;
        }

        if(!$displayLoginForm) {
            echo "</TABLE></FORM>\n";
            return;
        }
?>
      <TR><TD COLSPAN=2>&nbsp;</TD></TR>
      <TR><TD>&nbsp;</TD><TD>Enter your user name and password to login</TD></TR>
      <TR><TD ALIGN=RIGHT>User:</TD>
          <TD><INPUT TYPE=TEXT NAME=user CLASS=input onChange="this.value=this.value.toLowerCase();"></TD></TR>
      <TR><TD ALIGN=RIGHT>Password:</TD>
          <TD><INPUT TYPE=PASSWORD NAME=password CLASS=input></TD></TR>
      <TR><TD>&nbsp;</TD>
          <TD><INPUT TYPE=SUBMIT class="submit" VALUE="  OK  "></TD></TR>
<?php if(!empty($this->config->get('sso.client_id'))) { ?>
      <TR><TD>&nbsp;</TD>
          <TD><DIV STYLE="margin-left:50px;margin-top:10px;">&mdash; or &mdash;</DIV></TD></TR>
      <TR><TD>&nbsp;</TD>
          <TD><A HREF="ssoLogin.php"><IMG SRC="img/google-signin.png" ALT="Sign in with Google" WIDTH=154 HEIGHT=24 BORDER=0></A></TD></TR>
<?php } ?>
    </TABLE>
    <INPUT TYPE=HIDDEN NAME=action VALUE="loginValidate">
    <INPUT TYPE=HIDDEN NAME=location VALUE="<?php echo $this->requestContext->getRequest()->getRequestParam('location', ''); ?>">
    </FORM>
<?php
        UI::setFocus("user");
    }
    
    protected function emitLoginHelp() {
        $station = htmlentities($this->config->get('station'));
    ?>
    <h2>login help</h2>
    <P>Google single sign-on provides integrated access to your existing
    Zookeeper Online account.  Select the 'Login' link
    and enter your <?php echo $station; ?> Google account credentials
    if challenged.</P>
    <P>If you do not yet have a <?php echo $station; ?> Google account, contact the
    <A HREF="mailto:<?php echo $this->config->get('email.pd'); ?>">Program Director</A>.</P>
    <h2>classic login</h2>
    <P>If you need immediate access but do not yet have a <?php echo $station; ?> Google account,
    go to the <A HREF="?action=login">classic login</A> page and enter your
    existing Zookeeper Online user name and password.
    <B>Classic login may be deprecated or restricted in future.</B></P>
<?php 
    }

    protected function emitLoginValidate() {
        if($this->requestContext->getSession()->isAuth("u")) {
            if($this->requestContext->getSession()->isAuth("g"))
                echo "   <P><B>IMPORTANT:  This login can be used ONLY at the station.</B></P>\n";
            $this->editor->emitQueueHook($this->requestContext->getSession());
        } else if($this->requestContext->getRequest()->getRequestParam('user')) {
            $this->emitLogin("badCredentials");
            return false;
        }
        return true;
    }
    
    protected function emitLogout($state) {
        $dn = $this->requestContext->getSession()->getDN() ?: $state->dn;
        echo "<h2>$dn logged out</h2>\n";

        if($state->ssoUser) {
            $logoutURI = $this->config->get('sso.logout_uri');
            $logoutURI = str_replace("{base_url}", urlencode($this->requestContext->getRequest()->getBaseUrl()."?action=logout"), $logoutURI);

            echo "<script><!--\n";
            echo "\$().ready(function(){";
            echo "window.location.replace(\"$logoutURI\");";
            echo "}); // -->\n</script>\n";
        }
    }

    protected function checkCookiesEnabled() {
        if ($this->requestContext->getRequest()->getRequestParam("checkCookie", 0)) {
            if ($this->requestContext->getRequest()->getCookie("testcookie")) {
                // the cookie test was successful!

                // clear the test cookie
                $this->requestContext->getResponse()->deleteCookie("testcookie");
                return false;
            } else {
                // cookies are not enabled; alert user
                $rq = [ "action" => "cookiesDisabled" ];
            }
        } else {
            // send a test cookie
            $this->requestContext->getResponse()->setCookie("testcookie", "testcookie");
            $rq = [
                "action" => "login",
                "checkCookie" => 1,
                "location" => $this->requestContext->getRequest()->getRequestParam('location', ''),
            ];
        }

        // do the redirection
        $this->requestContext->getResponse()->doHttpRedirect($this->requestContext->getRequest()->getBaseUrl(), $rq);
        return true;
    }

    protected function doLogin($user, $password): bool {
        $access = '';
        if($this->userDBO->validatePassword($user, $password, 1, $access)) {
            if($this->requestContext->getRequest()->checkLocal())
                $access .= 'l';

            // Restrict guest accounts to local subnet only
            if($this->requestContext->getSession()->checkAccess('d', $access) ||
                   $this->requestContext->getSession()->checkAccess('g', $access) &&
                        !$this->requestContext->getSession()->checkAccess('l', $access)) {
                return true;
            }
    
            // Create a session
            $sessionID = md5(uniqid(rand()));
            $this->requestContext->getSession()->create($sessionID, $user, $access);

            $location = $this->requestContext->getRequest()->getRequestParam('location', '');
            if ($location) {
                $this->requestContext->getResponse()->doHttpRedirect($location, []);
                return false;
            }
        }

        return true;
    }
    
    protected function doLogout($state) {
        $state->ssoUser = $this->requestContext->getSession()->isAuth("u") &&
            !$this->requestContext->getSession()->isAuth("U");

        $host = $this->requestContext->getRequest()->getUri()->getHost();
        if ($state->ssoUser)
            $this->requestContext->getResponse()->setCookie("dn", base64_encode($this->requestContext->getSession()->getDN()));
        else if ($dn = $this->requestContext->getRequest()->getCookie("dn")) {
            $state->dn = base64_decode($dn);
            $this->requestContext->getResponse()->deleteCookie("dn");
        }
    
        // Kill the session
        $this->requestContext->getSession()->invalidate();
    }
    
    protected function doSSOOptions($state) {
        $success = false;
        $access = '';
        switch($this->requestContext->getRequest()->getRequestParam("account")) {
        case "old":
            if ($this->userDBO->validatePassword(
                    $this->requestContext->getRequest()->getRequestParam("user"),
                    $this->requestContext->getRequest()->getRequestParam("password"),
                    0,
                    $access
                ) && !$this->requestContext->getSession()->checkAccess('d', $access)
                  && !$this->requestContext->getSession()->checkAccess('g', $access)
            ) {
                $row = $this->userDBO->getSsoOptions($this->requestContext->getRequest()->getRequestParam("ssoOptions"));
                if ($row) {
                    $account = $row['account'];
                    $location = $row['url'];
                    $this->userDBO->assignAccount($this->requestContext->getRequest()->getRequestParam("user"), $account);
                    $success = true;
                }
            }
            break;
        case "new":
            $row = $this->userDBO->getSsoOptions($this->requestContext->getRequest()->getRequestParam("ssoOptions"));
            if($row) {
                $account = $row['account'];
                $location = $row['url'];
                $user = $this->userDBO->createNewAccount($row['fullname'], $account);
                $success = true;
            }
            break;
        default:
            break;
        }
    
        if($success) {
            // show the login succeeded page
            $this->userDBO->teardownSsoOptions($this->requestContext->getRequest()->getRequestParam("ssoOptions"));
            $this->ssoCommon->setupSSOByAccount($account);
            $state->action = "loginValidate";
            if($location) {
                $rq = array(
                    "action" => '',
                    "access" => $access
                );
                $this->requestContext->getResponse()->doHttpRedirect($location, $rq);
                return true;
            }
        }
    
        return false;
    }
    
    protected function doSSOOptionsPage() {
        $success = false;
        $row = $this->userDBO->getSsoOptions($this->requestContext->getRequest()->getRequestParam("ssoOptions"));
        if($row)
            $success = true;
        if(!$success) {
            $this->emitLogin("ssoError");
            return;
        }
    ?>
    <P CLASS="subhead2">This is your first login with Google.  Please choose an option:</P>
    <DIV style="margin-left:20px;">
    <FORM ACTION="?" METHOD=POST>
      <P><INPUT TYPE="radio" NAME="account" VALUE="old" ID="oldRadio" onClick="showOld();">I already have a Zookeeper account and wish to use it</P>
      <DIV ID="oldSect" style="display:none;margin-left:50px;">
<?php if($this->requestContext->getRequest()->getRequestParam("user")) { ?>
          <P><FONT CLASS="error">Invalid user or password</FONT></P>
<?php } ?>
          <P>Enter your existing Zookeeper login</P>
          <TABLE>
              <TR><TD ALIGN=RIGHT>User:</TD>
                  <TD><INPUT TYPE=TEXT NAME=user CLASS=input onChange="this.value=this.value.toLowerCase();"></TD></TR>
              <TR><TD ALIGN=RIGHT>Password:</TD>
                  <TD><INPUT TYPE=PASSWORD NAME=password CLASS=input></TD></TR>
              <TR><TD>&nbsp;</TD>
                  <TD><INPUT TYPE=SUBMIT class="submit" VALUE="  Continue  "></TD></TR>
          </TABLE>
      </DIV>
      <P><INPUT TYPE="radio" NAME="account" VALUE="new" onClick="showNew();">I would like to create a new Zookeeper account</P>
      <DIV ID="newSect" style="display:none;margin-left:50px;">
         <INPUT TYPE=SUBMIT class="submit" VALUE="  Continue  ">
      </DIV>
      <INPUT TYPE="hidden" NAME="action" VALUE="ssoOptions">
      <INPUT TYPE="hidden" NAME="ssoOptions" VALUE="<?php echo $this->requestContext->getRequest()->getRequestParam("ssoOptions"); ?>">
    </FORM>
    </DIV>
    <SCRIPT><!--
    <?php ob_start([JSMin::class, 'minify']); ?>
    function showOld() {
        document.getElementById("oldSect").style.display = "block";
        document.getElementById("newSect").style.display = "none"; }
    function showNew() {
        document.getElementById("oldSect").style.display = "none";
        document.getElementById("newSect").style.display = "block"; }
<?php if($this->requestContext->getRequest()->getRequestParam("user")) { ?>
    $().ready(function() {
        document.getElementById("oldRadio").checked = true;
        showOld();
    });
<?php } ?>
    <?php ob_end_flush(); ?>
    // -->
    </SCRIPT>
<?php 
    }
}
