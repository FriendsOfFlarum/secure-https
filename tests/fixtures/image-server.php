<?php

/*
 * This file is part of fof/secure-https.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Router for `php -S`, used by ImageFetcherTransportTest.

header('Content-Type: image/png');

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/endless.png') {
    echo "\x89PNG\r\n\x1a\n";
    $chunk = str_repeat('x', 65536);

    while (!connection_aborted()) {
        echo $chunk;
        flush();
        usleep(1000);
    }

    return;
}

echo "\x89PNG\r\n\x1a\nhost=".$_SERVER['HTTP_HOST'];
