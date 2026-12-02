<?php

it('serves nothing but the kiosk API', function (string $method, string $uri) {
    $this->json($method, $uri)->assertNotFound()->assertJsonStructure(['message']);
})->with([
    'home page' => ['GET', '/'],
    'old register page' => ['GET', '/regist'],
    'old register form' => ['POST', '/regist'],
    'old home page' => ['GET', '/home'],
    'health page' => ['GET', '/up'],
    'private storage download' => ['GET', '/storage/legacy-backup-2026-12-01/README.md'],
    'private storage upload' => ['PUT', '/storage/anything.txt'],
    'unknown api route' => ['GET', '/api/kiosk/v1/anything'],
]);

it('answers in JSON even for browsers', function () {
    $this->get('/', ['Accept' => 'text/html'])
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/json');
});

it('does not allow cross-origin calls', function () {
    $this->withHeaders(['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/kiosk/v1/session')
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});
