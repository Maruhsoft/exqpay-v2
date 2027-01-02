<?php

declare(strict_types=1);

use Exqpay\Http\Request;
use Exqpay\Http\RequestTooLargeException;
use Exqpay\Http\Response;

$handler = require dirname(__DIR__) . '/bootstrap/app.php';

try {
    $request = Request::fromGlobals();
    if ($request->method === 'GET' && $request->path === '/') {
        $landing = file_get_contents(__DIR__ . '/index.html');
        $response = is_string($landing)
            ? new Response(200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-cache'], $landing)
            : Response::failure('NOT_FOUND', 'The public landing page is unavailable.', 404, [], $request->requestId);
    } else {
        $response = $handler($request);
    }
} catch (RequestTooLargeException) {
    $response = Response::failure(
        'REQUEST_TOO_LARGE',
        'The request body exceeds the allowed size.',
        413
    );
} catch (InvalidArgumentException) {
    $response = Response::failure(
        'INVALID_REQUEST',
        'The request could not be parsed.',
        400
    );
}

$response->send();
