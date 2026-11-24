<?php

/*
| Router for the network listener (php -S 0.0.0.0:<port> -t <project>/public <this file>).
| Static files in the document root are served directly; everything else goes to Laravel's front controller.
| (Laravel's own server.php assumes the working directory is /public, which a child process does not have.)
*/

$public = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: realpath(getcwd().'/public');
$path = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

if ($path !== '/' && is_file($public.$path) && ! str_ends_with($path, '.php')) {
    return false;
}

chdir($public);
$_SERVER['SCRIPT_FILENAME'] = $public.DIRECTORY_SEPARATOR.'index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require $public.DIRECTORY_SEPARATOR.'index.php';
