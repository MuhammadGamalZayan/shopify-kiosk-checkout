<?php

use App\Models\Kiosk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    useTestShop();
    $this->freezeTime();
    $this->kiosk = Kiosk::factory()->create(['branch' => 'Downtown']);
});

/**
 * @param  array<string, string>  $overrides
 */
function proxyUrl(array $overrides = [], string $secret = TEST_SECRET): string
{
    return kioskProxyUrl(test()->kiosk, overrides: $overrides, secret: $secret);
}

it('lets a signed request from an active kiosk through', function () {
    $this->getJson(proxyUrl())
        ->assertOk()
        ->assertExactJson(['data' => [
            'kiosk' => $this->kiosk->name,
            'role' => 'kiosk',
            'branch' => 'Downtown',
            'card_payments' => true,
        ]]);

    expect($this->kiosk->fresh()->last_seen_at)->not->toBeNull();
});

it('refuses a request without a signature (someone who only knows the URL)', function () {
    $this->getJson('/api/kiosk/v1/session?shop='.TEST_SHOP.'&logged_in_customer_id='.$this->kiosk->shopify_customer_id)
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthorized.']);
});

it('refuses a request signed with another secret', function () {
    $this->getJson(proxyUrl(secret: 'guessed-secret'))->assertUnauthorized();
});

it('refuses a signed request whose customer id was changed afterwards', function () {
    $other = Kiosk::factory()->create();
    $url = str_replace(
        'logged_in_customer_id='.$this->kiosk->shopify_customer_id,
        'logged_in_customer_id='.$other->shopify_customer_id,
        proxyUrl(),
    );

    $this->getJson($url)->assertUnauthorized();
});

it('refuses a correctly signed request for another shop', function () {
    $this->getJson(proxyUrl(['shop' => 'someone-else.myshopify.com']))->assertUnauthorized();
});

it('refuses requests whose timestamp is too far from the server clock', function (int $offset) {
    $this->getJson(proxyUrl(['timestamp' => (string) (now()->getTimestamp() + $offset)]))->assertUnauthorized();
})->with([
    'replayed later' => [-301],
    'from the future' => [301],
]);

it('accepts a timestamp inside the allowed clock skew', function () {
    $this->getJson(proxyUrl(['timestamp' => (string) (now()->getTimestamp() - 299)]))->assertOk();
});

it('refuses a visitor who is not signed in', function () {
    $this->getJson(proxyUrl(['logged_in_customer_id' => '']))
        ->assertForbidden()
        ->assertJsonPath('message', 'This account can’t place kiosk orders.');
});

it('refuses a signed-in customer who is not a kiosk', function () {
    $this->getJson(proxyUrl(['logged_in_customer_id' => '123456789']))->assertForbidden();
});

it('refuses a kiosk that has been switched off', function () {
    $this->kiosk->update(['is_active' => false]);

    $this->getJson(proxyUrl())->assertForbidden();
});

it('logs why a request was rejected without telling the caller', function () {
    Log::shouldReceive('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context['reason'] === 'invalid_signature');

    $this->getJson(proxyUrl(secret: 'guessed-secret'))->assertExactJson(['message' => 'Unauthorized.']);
});

it('refuses everything when the app secret is not configured', function () {
    config(['services.shopify.client_secret' => '']);

    $this->getJson(proxyUrl(secret: ''))->assertUnauthorized();
});

it('slows down unsigned requests from one address before checking anything else', function () {
    config(['kiosk.rate_limits.per_ip' => 2]);

    $this->getJson('/api/kiosk/v1/session')->assertUnauthorized();
    $this->getJson('/api/kiosk/v1/session')->assertUnauthorized();
    $this->getJson(proxyUrl())->assertTooManyRequests();
});

it('rate limits each kiosk', function () {
    config(['kiosk.rate_limits.per_kiosk' => 2]);

    $this->getJson(proxyUrl())->assertOk();
    $this->getJson(proxyUrl())->assertOk();
    $this->getJson(proxyUrl())->assertTooManyRequests();
});
