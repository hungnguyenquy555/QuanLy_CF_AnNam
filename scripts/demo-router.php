<?php

/**
 * Front door of the demo shop, started by "php artisan cafe:open-demo".
 *
 * Uploaded pictures come from the demo's own folder. public/storage is a link to the real shop's uploads, so nothing is
 * ever sent through it. Windows opens one file under many spellings ("storage::$INDEX_ALLOCATION/x", "storage./x"), so only
 * plain names are looked up as files; every other address goes to the application.
 */
$public = realpath($_SERVER['DOCUMENT_ROOT']);
$path = rawurldecode((string) parse_url('http://demo'.$_SERVER['REQUEST_URI'], PHP_URL_PATH));

if (preg_match('#^(?:/[\w@-](?:[\w.@-]*[\w@-])?)+$#D', $path) === 1) {
    $isUpload = stripos($path, '/storage/') === 0;
    $folder = $isUpload ? realpath(getenv('LARAVEL_STORAGE_PATH').'/app/public') : $public;
    $file = realpath($folder.($isUpload ? substr($path, 8) : $path));
    $found = $folder !== false && $file !== false && is_file($file) && str_starts_with($file, $folder.DIRECTORY_SEPARATOR);
    if ($found && ! $isUpload) {
        return false;
    }
    if ($found) {
        header('Content-Type: '.(mime_content_type($file) ?: 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        readfile($file);

        return true;
    }
    if ($isUpload || ($file !== false && is_file($file))) {
        http_response_code(404);

        return true;
    }
}

require $public.'/index.php';
