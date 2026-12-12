<?php
/**
 * Zookeeper Online
 *
 * @author Jim Mason <jmason@ibinx.com>
 * @copyright Copyright (C) 1997-2023 Jim Mason <jmason@ibinx.com>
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

use ZK\Engine\RequestContext;
use ZK\Persistence\ChartStore;

class ExportAdd implements Controller {
    public function __construct(
        protected ChartStore $chartDBO,
        protected RequestContext $requestContext,
    ) {}

    public function processRequest() {
        // Ensure there's a date
        $date = $this->requestContext->getRequest()->getRequestParam("date");
        if(!$date || strlen($date) != 10 ||
                        substr($date, 4, 1) != "-" ||
                        substr($date, 7, 1) != "-")
            return;

        // Setup the EOL sequence
        switch($this->requestContext->getRequest()->getRequestParam("os")) {
            case "win":
                $eol = "\r\n";
                break;
            case "mac":
                $eol = "\r";
                break;
            default:
                $eol = "\n";
                break;
        }

        $response = $this->requestContext->getResponse();
        $response->addHeader("Content-type", "application/csv");
        $response->addHeader("Content-disposition", "attachment; filename=add.csv");

        // Get the chart categories
        $cats = $this->chartDBO->getCategories();

        // Get the add records
        $albums = $this->chartDBO->getAdd($date)->asArray();

        // Emit the albums
        $body = '';
        foreach($albums as $row) {
            // Add & pull dates
            $body .= $row["adddate"] . "\t" .
                 $row["pulldate"] . "\t";

            // Categories
            $acats = explode(",", $row["afile_category"]);
            $body .= implode("", array_map(function($cat) use ($cats) {
                return $cat ? $cats[$cat - 1]["code"] : "";
            }, $acats)) . "\t";

            // A-File Number
            $body .= $row["afile_number"] . "\t";

            // Fixup the artist and label names
            $artist = preg_match("/^\[coll\]/i", $row["artist"])?"COLL":$row["artist"];
            $label = str_replace(" Records", "", $row["label"]);
            $label = str_replace(" Recordings", "", $label);

            // Append 7", 10", or 12" to artist name, as appropriate
            switch($row["medium"]) {
            case "S":
                $artist .= " [7\\\"]";
                break;
            case "T":
                $artist .= " [10\\\"]";
                break;
            case "V":
                $artist .= " [12\\\"]";
                break;
            }

            // Emit Artist/Album/Label names
            $body .= $artist . "\t" .
                 $row["album"] . "\t" .
                 $label . "\t" .
                 $row["tag"] . $eol;
        }

        $response->setContent($body);
    }
}
