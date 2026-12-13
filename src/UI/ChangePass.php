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

use ZK\Engine\RequestContext;
use ZK\Persistence\UserStore;

use ZK\UI\UICommon as UI;

class ChangePass extends MenuItem {
    public function __construct(
        protected RequestContext $requestContext,
        protected TemplateFactoryUI $templateFactory,
        protected UserStore $userDBO,
    ) {
        parent::__construct($requestContext, $templateFactory);
    }

    public function processLocal($action, $subaction) {
        $message = "Change Password";
        $form = true;
        $password = $this->requestContext->getRequest()->getRequestParam("oldPass");
        if($this->requestContext->getRequest()->getPostParam("validate")) {
            if($this->userDBO->validatePassword($this->requestContext->getSession()->getUser(), $password, 0)) {
                $newPass = $this->requestContext->getRequest()->getRequestParam("newPass");
                if($newPass) {
                    if($newPass == $this->requestContext->getRequest()->getRequestParam("newPass2")) {
                        // Update password
                        if($this->userDBO->updateUser($this->requestContext->getSession()->getUser(), $newPass)) {
                            $message = "<B>Your password has been changed.</B>\n";
                            $form = false;
                        } else
                            $message = "<B><FONT CLASS=\"error\">Password update failed.  Try again later.</FONT></B>\n";
                    } else
                        $message = "<B><FONT CLASS=\"error\">New Passwords do not match.</FONT></B>\n";
                } else
                    $message = "<B><FONT CLASS=\"error\">New Password must not be blank.</FONT></B>\n";
            } else {
                $message = "<B><FONT CLASS=\"error\">Old Password is not valid.</FONT></B>\n";
                $password = "";
            }
        }

        $this->setTemplate("changepass.html");
        $this->addVar("message", $message);
        $this->addVar("form", $form);
        $this->addVar("password", $password);
    }
}
