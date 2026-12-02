<?php

use App\Services\Shopify\AppProxySignature;

// Shopify's own documented example (secret "hush").
const SHOPIFY_DOC_QUERY = 'extra=1&extra=2&shop=shop-name.myshopify.com&path_prefix=%2Fapps%2Fawesome_reviews&timestamp=1317327555&signature=a9718877bea71c2484f91608a7eaea1532bdf71f5c56825065fa4ccabe549ef3';

it('accepts the example from Shopify\'s documentation', function () {
    expect((new AppProxySignature('hush'))->isValid(SHOPIFY_DOC_QUERY))->toBeTrue();
});

it('rejects the example when any parameter is changed', function (string $from, string $to) {
    $tampered = str_replace($from, $to, SHOPIFY_DOC_QUERY);

    expect((new AppProxySignature('hush'))->isValid($tampered))->toBeFalse();
})->with([
    'shop' => ['shop-name', 'other-shop'],
    'timestamp' => ['1317327555', '1317327556'],
    'repeated value' => ['extra=2', 'extra=3'],
    'added customer' => ['&signature=', '&logged_in_customer_id=1&signature='],
]);

it('rejects the example with another secret', function () {
    expect((new AppProxySignature('not-hush'))->isValid(SHOPIFY_DOC_QUERY))->toBeFalse();
});

it('never accepts anything when no secret is configured', function () {
    $query = 'shop=a.myshopify.com&signature='.hash_hmac('sha256', 'shop=a.myshopify.com', '');

    expect((new AppProxySignature(''))->isValid($query))->toBeFalse();
});

it('rejects a missing, empty or repeated signature', function (string $query) {
    expect((new AppProxySignature('hush'))->isValid($query))->toBeFalse();
})->with([
    'missing' => ['shop=shop-name.myshopify.com&timestamp=1'],
    'empty' => ['shop=shop-name.myshopify.com&signature='],
    'repeated' => [SHOPIFY_DOC_QUERY.'&signature=a9718877bea71c2484f91608a7eaea1532bdf71f5c56825065fa4ccabe549ef3'],
]);

it('accepts an upper-case signature and any parameter order', function () {
    $signer = new AppProxySignature('hush');
    $signature = strtoupper($signer->sign(['b' => '2', 'a' => '1']));

    expect($signer->isValid("b=2&signature={$signature}&a=1"))->toBeTrue();
});

it('signs repeated keys and dotted keys the way Shopify does', function () {
    $signer = new AppProxySignature('hush');
    $signature = $signer->sign(['user.name' => 'a b', 'tag' => ['x', 'y']]);

    // PHP's parse_str would turn "user.name" into "user_name" and keep only the last "tag".
    expect($signer->isValid("user.name=a+b&tag=x&tag=y&signature={$signature}"))->toBeTrue()
        ->and($signer->isValid("user_name=a+b&tag=y&signature={$signature}"))->toBeFalse();
});
