<?php
// schema_cache.php - The ensure*() functions create or extend tables as needed ("CREATE TABLE IF NOT EXISTS", column
// checks in information_schema). Each remembers it has run for the rest of its process, but every API request is a
// new process, so they ran on nearly every request: about 30 a second, the information_schema ones each making a
// temporary table on disk. A marker file per function, named for the file's modification time, now records that
// it has run: it runs again only when its file changes, or after a reboot (the markers are in the temporary
// directory, which systemd clears for Apache and the services).

function schemaMarker($name, $file) {
    return sys_get_temp_dir() . '/homeio-schema/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) . '-' . @filemtime($file);
}

// Whether $name (a function, usually __FUNCTION__) in $file has already run since $file last changed
function schemaReady($name, $file) {
    return is_file(schemaMarker($name, $file));
}

function schemaMarkReady($name, $file) {
    $marker = schemaMarker($name, $file);
    if (!is_dir(dirname($marker))) @mkdir(dirname($marker), 0777, true);
    @touch($marker);
}
