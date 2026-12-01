<?php

/*
 * The router of the local HTTP server that UrlTransferTest downloads from,
 * started with `php -S 127.0.0.1:<port> url-server.php`.
 */

set_time_limit(20);
ignore_user_abort(false);

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$host = $_SERVER['HTTP_HOST'] ?? '';

switch (parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH)) {
    case '/host':
        // The Host header the server received
        $body = is_string($host) ? $host : '';
        header('Content-Length: '.strlen($body));
        echo $body;
        break;

    case '/announced':
        // Announces a large file, and sends a few bytes
        header('Content-Length: 104857600');
        echo str_repeat('x', 16);
        break;

    case '/endless':
        // A body without Content-Length that never ends
        while (! connection_aborted()) {
            echo str_repeat('x', 65536);
            flush();
        }
        break;

    case '/slow':
        sleep(3);
        echo 'late';
        break;

    case '/redirect':
        header('Location: /host', true, 302);
        break;

    default:
        http_response_code(404);
}
