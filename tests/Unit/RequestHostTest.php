<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Support\RequestHost;

it('normalizes request hosts', function (string $url, string $expected) {
    $request = Request::create($url, 'GET');

    expect(RequestHost::fromRequest($request))->toBe($expected);
})->with([
    'lowercase host' => ['http://EXAMPLE.COM/path', 'example.com'],
    'host with port' => ['http://example.com:8080/path', 'example.com'],
    'host with trailing dot' => ['http://example.com./path', 'example.com'],
    'mixed case host with port and trailing dot' => ['http://Example.COM.:8080/path', 'example.com'],
]);

it('normalizes request hosts derived from trusted proxies', function () {
    Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_HOST);

    try {
        $request = Request::create(
            'http://internal.test/path',
            'GET',
            server: [
                'REMOTE_ADDR' => '127.0.0.1',
                'HTTP_HOST' => 'internal.test',
                'HTTP_X_FORWARDED_HOST' => 'External.Example.COM.:8443',
            ],
        );

        expect(RequestHost::fromRequest($request))->toBe('external.example.com');
    } finally {
        Request::setTrustedProxies([], 0);
    }
});
