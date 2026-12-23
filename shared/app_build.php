<?php
// shared/app_build.php - Which build of the page is current (2026-12-22): a short hash of every ?v= on index.php's
// scripts and stylesheets, so it changes whenever one of them is updated. index.php puts it in the page
// (<meta name="homeio-build">); js/app-build.js asks app-build.php now and then and reloads an open page that's out of
// date (a phone left on HomeIO otherwise kept running the old code until reloaded by hand).
function homeioBuild() {
    $page = (string)@file_get_contents(dirname(__DIR__) . '/index.php');
    preg_match_all('/\?v=([A-Za-z0-9._-]+)/', $page, $m);
    return substr(md5(implode(',', $m[1])), 0, 12);
}
