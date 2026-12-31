<?php

use App\Http\Middleware\AuthenticateAdmin;
use App\Models\Admin;
use App\Models\AllowedOrigin;
use App\Models\EmailTemplate;
use App\Models\Shop\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['jwt.secret' => str_repeat('test-secret-', 4)]);
    AllowedOrigin::create(['origin_url' => '*']);

    // Records behind the {id} routes, so a missing record cannot hide a missing login check
    $template = EmailTemplate::create(['name' => 'T', 'subject' => 'S', 'content_html' => '<p>x</p>']);
    DB::table('email_logs')->insert(['template_id' => $template->id, 'recipient' => 'a@example.com', 'subject' => 'S']);
});

function makeOrder(): Order
{
    return Order::create([
        'order_number' => 'ORD-12345',
        'customer_name' => 'Test Customer',
        'customer_email' => 'customer@example.com',
        'total_amount' => 10,
        'payment_status' => 'unpaid',
        'order_status' => 'pending',
    ]);
}

function makeAdmin(): Admin
{
    return Admin::create([
        'name' => 'Admin',
        'username' => 'admin1',
        'email' => 'admin@example.com',
        'password' => 'test-password',
    ]);
}

dataset('admin endpoints', [
    ['POST', 'v1/shop/delivery-methods'], ['PUT', 'v1/shop/delivery-methods/1'], ['DELETE', 'v1/shop/delivery-methods/1'],
    ['GET', 'v1/shop/admin/stripe-tax-registrations'], ['POST', 'v1/shop/admin/stripe-tax-registrations'],
    ['POST', 'v1/shop/admin/stripe-tax-registrations/bulk'],
    ['GET', 'v1/shop/admin/tax-reports'], ['GET', 'v1/shop/admin/tax-reports/export-csv'],
    ['POST', 'v1/shop/categories'], ['PUT', 'v1/shop/categories/1'], ['DELETE', 'v1/shop/categories/1'],
    ['POST', 'v1/shop/filters'], ['POST', 'v1/shop/filter-groups'],
    ['DELETE', 'v1/shop/filter-groups/1'], ['DELETE', 'v1/shop/filter-values/1'],
    ['POST', 'v1/shop/products'], ['PUT', 'v1/shop/products/1'], ['DELETE', 'v1/shop/products/1'],
    ['POST', 'v1/shop/upload-image'],
    ['GET', 'v1/shop/orders'], ['GET', 'v1/shop/orders/1'], ['DELETE', 'v1/shop/orders/1'],
    ['POST', 'v1/shop/orders/1/approve'], ['POST', 'v1/shop/orders/1/resend-payment-link'],
    ['PUT', 'v1/shop/orders/1/status'], ['PUT', 'v1/shop/orders/1/check-details'],
    ['POST', 'admin/email-templates'], ['GET', 'admin/email-templates/1'], ['PUT', 'admin/email-templates/1'],
    ['PATCH', 'admin/email-templates/1'], ['DELETE', 'admin/email-templates/1'],
    ['POST', 'admin/email-sender/send'], ['POST', 'admin/email-sender/test'], ['DELETE', 'admin/email-history/1'],
    ['POST', 'twilio/send-sms'],
    ['POST', 'auth/admin/register'],
]);

test('admin endpoints reject callers without a login', function (string $method, string $path) {
    $this->json($method, "/api/$path")->assertUnauthorized();
})->with('admin endpoints');

test('admin endpoints reject a normal user token', function (string $method, string $path) {
    // Same primary key as an existing admin, so a guard mix-up would let this through
    makeAdmin();
    $token = JWTAuth::fromUser(User::factory()->create());

    $this->withToken($token)->json($method, "/api/$path")->assertUnauthorized();
})->with('admin endpoints');

test('only the public shop routes are open', function () {
    $open = collect(Route::getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/shop'))
        ->reject(fn ($r) => in_array(AuthenticateAdmin::class, $r->gatherMiddleware()))
        ->map(fn ($r) => $r->methods()[0] . ' ' . substr($r->uri(), 12))
        ->sort()->values()->all();

    expect($open)->toBe([
        'GET categories', 'GET delivery-methods', 'GET filters', 'GET pay/{token}', 'GET pay/{token}/initiate',
        'GET pay/{token}/redirect', 'GET products', 'GET products/{idOrSlug}', 'GET tax-rates',
        'GET verify-checkout-session', 'POST create-checkout-session', 'POST orders',
    ]);
});

test('an admin can still use the admin endpoints', function () {
    $order = makeOrder();
    $this->withToken(JWTAuth::fromUser(makeAdmin()));

    $this->getJson('/api/v1/shop/orders')->assertOk();
    $this->getJson("/api/v1/shop/orders/{$order->id}")->assertOk();
    $this->putJson("/api/v1/shop/orders/{$order->id}/status", ['order_status' => 'processing'])->assertOk();
    $this->get('/api/v1/shop/admin/tax-reports/export-csv')->assertOk();
    $this->postJson('/api/twilio/send-sms')->assertUnprocessable();
    $this->postJson('/api/admin/email-sender/send')->assertUnprocessable();
    $this->postJson('/api/auth/admin/register')->assertUnprocessable();
});

test('customers can still browse and order without a login', function () {
    foreach (['products', 'categories', 'filters', 'delivery-methods', 'tax-rates'] as $path) {
        $this->getJson("/api/v1/shop/$path")->assertOk();
    }

    $this->postJson('/api/v1/shop/orders', [])->assertUnprocessable();
});

test('payment links open by secret token only', function () {
    $order = makeOrder();

    $this->getJson("/api/v1/shop/pay/{$order->payment_token}")->assertOk();
    foreach ([$order->id, $order->order_number] as $guess) {
        $this->getJson("/api/v1/shop/pay/$guess")->assertNotFound();
        $this->postJson("/api/v1/shop/pay/$guess/initiate")->assertNotFound();
        $this->getJson("/api/v1/shop/pay/$guess/redirect")->assertNotFound();
    }
});
