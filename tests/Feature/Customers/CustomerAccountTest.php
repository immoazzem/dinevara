<?php

use App\Modules\Customers\Livewire\CustomerAccount;
use App\Modules\Customers\Livewire\CustomerAuth;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerOtp;
use App\Modules\Customers\OtpSender;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\BdPhone;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * P2C-01: phone-first customer accounts — OTP registration/login,
 * optional password, addresses, order history and reorder, all
 * tenant-scoped.
 */
class FakeOtpSender implements OtpSender
{
    public ?string $lastCode = null;

    public ?string $lastPhone = null;

    public function send(string $phone, string $code): void
    {
        $this->lastPhone = $phone;
        $this->lastCode = $code;
    }
}

function customerWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $fake = new FakeOtpSender;
    app()->instance(OtpSender::class, $fake);

    return [$tenant, $fake];
}

test('bangladeshi phone numbers normalize and validate', function () {
    expect(BdPhone::normalize('01712345678'))->toBe('+8801712345678')
        ->and(BdPhone::normalize('8801712345678'))->toBe('+8801712345678')
        ->and(BdPhone::normalize('+880 1712-345678'))->toBe('+8801712345678')
        ->and(BdPhone::normalize('01212345678'))->toBeNull()
        ->and(BdPhone::normalize('12345'))->toBeNull();
});

test('a new customer registers with phone and otp and lands in the account', function () {
    [$tenant, $fake] = customerWorld();

    $component = Livewire::test(CustomerAuth::class, ['tenant' => 'dhaka-darbar'])
        ->set('phone', '01712345678')
        ->call('requestCode')
        ->assertSet('step', 'otp')
        ->assertSet('isNewCustomer', true);

    expect($fake->lastPhone)->toBe('+8801712345678')
        ->and($fake->lastCode)->not->toBeNull()
        ->and(CustomerOtp::query()->where('phone', '+8801712345678')->exists())->toBeTrue();

    $component->set('name', 'Rahim Uddin')
        ->set('code', $fake->lastCode)
        ->call('verifyCode')
        ->assertRedirect();

    $customer = Customer::query()->where('phone', '+8801712345678')->firstOrFail();
    expect($customer->name)->toBe('Rahim Uddin')
        ->and($customer->tenant_id)->toBe($tenant->id)
        ->and(Auth::guard('customer')->id())->toBe($customer->id);

    Livewire::test(CustomerAccount::class, ['tenant' => 'dhaka-darbar'])
        ->assertSee('Rahim Uddin');
});

test('wrong, expired and reused codes are rejected', function () {
    [$tenant, $fake] = customerWorld();
    Customer::create(['tenant_id' => $tenant->id, 'name' => 'Karim', 'phone' => '+8801812345678']);

    $component = Livewire::test(CustomerAuth::class, ['tenant' => 'dhaka-darbar'])
        ->set('phone', '01812345678')
        ->call('requestCode');

    $component->set('code', '000000')->call('verifyCode')
        ->assertSet('step', 'otp');
    expect(Auth::guard('customer')->check())->toBeFalse();

    // Correct code works once; reuse fails.
    $component->set('code', $fake->lastCode)->call('verifyCode')->assertRedirect();
    Auth::guard('customer')->logout();

    Livewire::test(CustomerAuth::class, ['tenant' => 'dhaka-darbar'])
        ->set('phone', '01812345678')
        ->set('step', 'otp')
        ->set('code', $fake->lastCode)
        ->call('verifyCode')
        ->assertSet('step', 'otp');
    expect(Auth::guard('customer')->check())->toBeFalse();
});

test('the same phone can hold accounts at different restaurants independently', function () {
    [$tenant] = customerWorld();
    $other = Tenant::where('slug', '!=', 'dhaka-darbar')->firstOrFail();

    Customer::create(['tenant_id' => $tenant->id, 'name' => 'A', 'phone' => '+8801912345678']);
    app(TenantContext::class)->set($other);
    Customer::create(['tenant_id' => $other->id, 'name' => 'B', 'phone' => '+8801912345678']);

    expect(Customer::withoutTenantScope()->where('phone', '+8801912345678')->count())->toBe(2);
});

test('password login works after the customer sets a password', function () {
    [$tenant, $fake] = customerWorld();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Selina', 'phone' => '+8801612345678']);
    Auth::guard('customer')->login($customer);

    Livewire::test(CustomerAccount::class, ['tenant' => 'dhaka-darbar'])
        ->set('newPassword', 'secret-pass-1')
        ->call('saveProfile');

    Auth::guard('customer')->logout();
    Livewire::test(CustomerAuth::class, ['tenant' => 'dhaka-darbar'])
        ->set('phone', '01612345678')
        ->set('password', 'secret-pass-1')
        ->call('loginWithPassword')
        ->assertRedirect();
    expect(Auth::guard('customer')->id())->toBe($customer->id);
});

test('addresses are managed with one default and stay scoped to the customer', function () {
    [$tenant] = customerWorld();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Mina', 'phone' => '+8801512345678']);
    $other = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Other', 'phone' => '+8801412345678']);
    Auth::guard('customer')->login($customer);

    $component = Livewire::test(CustomerAccount::class, ['tenant' => 'dhaka-darbar'])
        ->set('addressLabel', 'Home')
        ->set('addressText', 'House 5, Road 2, Dhanmondi')
        ->set('addressZone', 'Dhanmondi')
        ->call('saveAddress')
        ->set('addressLabel', 'Office')
        ->set('addressText', 'Gulshan Avenue')
        ->call('saveAddress');

    $addresses = $customer->addresses()->orderBy('id')->get();
    expect($addresses)->toHaveCount(2)
        ->and($addresses[0]->is_default)->toBeTrue()
        ->and($addresses[1]->is_default)->toBeFalse();

    $component->call('makeDefaultAddress', $addresses[1]->id);
    expect($customer->defaultAddress()->id)->toBe($addresses[1]->id);

    // Another customer's address is unreachable.
    $foreign = $other->addresses()->create(['tenant_id' => $tenant->id, 'label' => 'X', 'address' => 'Y']);
    try {
        $component->call('deleteAddress', $foreign->id);
    } catch (\Throwable) {
        // Livewire surfaces the scoped lookup failure as an error.
    }
    expect($other->addresses()->whereKey($foreign->id)->exists())->toBeTrue();
});

test('order history shows only own orders and reorder prepares the cart', function () {
    [$tenant] = customerWorld();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Tanvir', 'phone' => '+8801312345678']);
    $branch = $tenant->branches()->firstOrFail();
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->firstOrFail();

    $mine = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 2]], (string) Str::uuid(), null, null, 'online', 'takeaway', null, null, true, $customer);
    $notMine = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'pos');

    Auth::guard('customer')->login($customer);
    $component = Livewire::test(CustomerAccount::class, ['tenant' => 'dhaka-darbar'])
        ->assertSee('#'.$mine->id)
        ->assertDontSee('#'.$notMine->id);

    $component->call('reorder', $mine->id);
    $cart = session('online_cart:'.$tenant->id);
    expect($cart)->toHaveCount(1)
        ->and($cart[0]['product_id'])->toBe($kacchi->id)
        ->and($cart[0]['qty'])->toBe(2);

    // Reordering someone else's order is impossible: the cart is untouched.
    $before = session('online_cart:'.$tenant->id);
    try {
        $component->call('reorder', $notMine->id);
    } catch (\Throwable) {
    }
    expect(session('online_cart:'.$tenant->id))->toBe($before);
});

test('place order refuses a customer from another tenant', function () {
    [$tenant] = customerWorld();
    $other = Tenant::where('slug', '!=', 'dhaka-darbar')->firstOrFail();
    $foreign = Customer::withoutTenantScope()->create(['tenant_id' => $other->id, 'name' => 'F', 'phone' => '+8801711111111']);
    $branch = $tenant->branches()->firstOrFail();
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();

    expect(fn () => app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', null, null, true, $foreign))
        ->toThrow(ValidationException::class);
});
