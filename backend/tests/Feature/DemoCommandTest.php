<?php

use App\Console\Commands\SeedDemo;
use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Mail\OrderPaidMail;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderPayment;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/*
| php artisan shoplite:demo. Storage is faked; .github/workflows/ci.yml runs the command twice
| against the real SeaweedFS.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
    Storage::fake('s3');
    Mail::fake();
});

/** Runs the command, expects this exit code and returns what it printed. */
function runDemo(int $exit = 0, bool $hidePasswords = false): string
{
    $code = Artisan::call('shoplite:demo', $hidePasswords ? ['--hide-passwords' => true] : []);
    $output = Artisan::output();
    expect($code)->toBe($exit, $output);

    return $output;
}

function demoCustomer(): User
{
    return User::where('email', SeedDemo::CUSTOMER_EMAIL)->sole();
}

/** @return array<string, int> stock by product name */
function stockByName(): array
{
    return Product::query()->orderBy('id')->pluck('stock', 'name')->all();
}

/** @return array<int, array<string, mixed>> every cart row of the demo customer, all columns */
function demoCart(): array
{
    return CartItem::where('user_id', demoCustomer()->id)->orderBy('id')->get()
        ->map(fn (CartItem $line) => $line->getAttributes())->all();
}

/** @return array<int, Order> the demo customer's orders that can still be paid */
function payableOrders(): array
{
    return Order::where('user_id', demoCustomer()->id)->where('status', OrderStatus::Pending)
        ->where('expires_at', '>', now())->get()->all();
}

/** The password printed for this account. */
function printedPassword(string $output, string $email): string
{
    expect(preg_match('/'.preg_quote($email, '/').'  password: (\S+)/', $output, $match))->toBe(1);

    return $match[1];
}

it('creates 12 products with images, two accounts and one order of each kind', function () {
    runDemo();

    expect(Product::count())->toBe(12)
        ->and(Product::where('stock', 0)->count())->toBe(1)
        ->and(Product::whereBetween('stock', [1, 3])->count())->toBe(2)
        ->and(demoCustomer()->role)->toBe(Role::Customer)
        ->and(User::where('email', SeedDemo::ADMIN_EMAIL)->sole()->role)->toBe(Role::Admin)
        ->and(User::count())->toBe(2)
        ->and(Order::where('idempotency_key', SeedDemo::PAID_KEY)->sole()->status)->toBe(OrderStatus::Paid)
        ->and(Order::where('idempotency_key', SeedDemo::CANCELLED_KEY)->sole()->status)->toBe(OrderStatus::Cancelled)
        ->and(payableOrders())->toHaveCount(1)
        ->and(Order::count())->toBe(3);
    foreach (Product::all() as $product) {
        Storage::disk('s3')->assertExists((string) $product->image_key);
    }
    Mail::assertQueued(OrderPaidMail::class, 1);
});

it('takes the stock of the paid and the pending order, and only that', function () {
    runDemo();

    $expected = array_column(SeedDemo::PRODUCTS, 'stock', 'name');
    foreach (Order::whereIn('status', [OrderStatus::Paid, OrderStatus::Pending])->with('items')->get() as $order) {
        foreach ($order->items as $item) {
            $expected[$item->product_name] -= $item->quantity;
        }
    }

    expect(stockByName())->toBe($expected)
        ->and(array_sum($expected))->toBe(array_sum(array_column(SeedDemo::PRODUCTS, 'stock')) - 3);
});

it('changes no product, order or stock when run again within 15 minutes', function () {
    runDemo();
    $before = [stockByName(), Order::orderBy('id')->get()->toArray()];

    $this->travel(14)->minutes();
    runDemo();

    expect([stockByName(), Order::orderBy('id')->get()->toArray()])->toBe($before)
        ->and(User::count())->toBe(2);
    Mail::assertQueued(OrderPaidMail::class, 1);
});

it('adds a new order to pay once the last one has expired', function () {
    runDemo();
    $first = payableOrders()[0]->id;

    $this->travel(16)->minutes();
    $this->artisan('shoplite:cancel-expired-orders')->assertSuccessful();
    expect(payableOrders())->toBe([]);
    runDemo();

    expect(payableOrders())->toHaveCount(1)
        ->and(payableOrders()[0]->id)->not->toBe($first)
        ->and(Order::where('idempotency_key', SeedDemo::PAID_KEY)->count())->toBe(1)
        ->and(Order::where('idempotency_key', SeedDemo::CANCELLED_KEY)->count())->toBe(1)
        ->and(Order::count())->toBe(4);
});

it('adds a new order to pay when the last one is past its deadline but not swept yet', function () {
    runDemo();
    $this->travel(15)->minutes();

    runDemo();

    expect(payableOrders())->toHaveCount(1)->and(Order::count())->toBe(4);
});

it('leaves an empty cart empty', function () {
    runDemo();
    expect(demoCart())->toBe([]);

    $this->travel(16)->minutes();
    runDemo();
    expect(demoCart())->toBe([]);
});

it('keeps the customer\'s own cart exactly as it was and never orders it', function () {
    $own = Product::factory()->create(['name' => 'Own product', 'stock' => 5]);
    $gone = Product::factory()->create(['name' => 'Deleted product', 'stock' => 5]);
    $user = signIn(User::factory()->create(['email' => SeedDemo::CUSTOMER_EMAIL]));
    setCart($own, 3)->assertOk();
    setCart($gone, 1)->assertOk();
    $gone->delete();
    $before = demoCart();
    expect($before)->toHaveCount(2);

    $this->travel(1)->minutes();
    runDemo(); // the first run: three orders
    expect(demoCart())->toBe($before);

    runDemo(); // nothing to add
    expect(demoCart())->toBe($before);

    $this->travel(16)->minutes();
    runDemo(); // one new order to pay
    expect(demoCart())->toBe($before)
        ->and(Order::where('user_id', $user->id)->count())->toBe(4)
        ->and($own->fresh()?->stock)->toBe(5);
    foreach (Order::with('items')->get() as $order) {
        expect($order->items->pluck('product_name')->all())->not->toContain('Own product', 'Deleted product');
    }
});

it('rolls an order back completely when it fails half-way, and a later run completes it', function () {
    $own = Product::factory()->create(['name' => 'Own product', 'stock' => 5]);
    signIn(User::factory()->create(['email' => SeedDemo::CUSTOMER_EMAIL]));
    setCart($own, 2)->assertOk();
    $cart = demoCart();

    // The order is placed (cart used, stock taken), then its payment fails.
    app()->instance(OrderPayment::class, new class extends OrderPayment
    {
        protected function beforeLock(Order $order): void
        {
            throw new RuntimeException('payment broke');
        }
    });
    expect(runDemo(exit: 1))->toContain('payment broke');

    expect(Order::count())->toBe(0)
        ->and(demoCart())->toBe($cart)
        ->and(stockByName())->toBe(['Own product' => 5] + array_column(SeedDemo::PRODUCTS, 'stock', 'name'));
    Mail::assertNothingQueued();

    app()->forgetInstance(OrderPayment::class);
    runDemo();
    expect(Order::count())->toBe(3)->and(demoCart())->toBe($cart)->and(Product::count())->toBe(13);
});

it('never creates a demo product again after an admin edited it, its image included', function (bool $replace) {
    runDemo();
    $mug = Product::where('name', 'Stoneware Mug')->sole();
    $newKey = null;
    if ($replace) {
        $newKey = 'products/11111111-1111-4111-8111-111111111111.webp';
        Storage::disk('s3')->put($newKey, (string) file_get_contents(database_path('seeders/images/lamp.webp')));
    }
    signIn(User::where('email', SeedDemo::ADMIN_EMAIL)->sole());
    $this->patchJson("/api/admin/products/{$mug->id}", ['name' => 'Renamed Mug', 'image_key' => $newKey])->assertOk();

    expect(runDemo())->toContain('Products: created on an earlier run.');

    expect(Product::withTrashed()->count())->toBe(12)
        ->and($mug->refresh()->name)->toBe('Renamed Mug')
        ->and($mug->image_key)->toBe($newKey);
})->with(['image removed' => false, 'image replaced' => true]);

it('creates the products even if someone registered the demo addresses first', function () {
    User::factory()->create(['email' => SeedDemo::CUSTOMER_EMAIL]);
    User::factory()->create(['email' => SeedDemo::ADMIN_EMAIL]);

    runDemo();

    expect(Product::count())->toBe(12)
        ->and(User::where('email', SeedDemo::ADMIN_EMAIL)->sole()->role)->toBe(Role::Admin);
});

it('creates the products once when another first run finishes just before its transaction', function (bool $registered) {
    if ($registered) {
        User::factory()->create(['email' => SeedDemo::ADMIN_EMAIL]);
    }
    // The first transaction this run opens is the products' one; a whole other run comes first.
    // (On one connection, so this shows that the role is read inside it, not that the lock holds.)
    $other = null;
    Event::listen(TransactionBeginning::class, function () use (&$other): void {
        if ($other === null) {
            $other = -1;
            $other = Artisan::call('shoplite:demo', ['--hide-passwords' => true]);
        }
    });

    runDemo();

    expect($other)->toBe(0)->and(Product::count())->toBe(12)->and(Order::count())->toBe(3);
})->with(['new address' => false, 'address registered before' => true]);

it('creates all products or none, and prints no query values when the database refuses', function () {
    // The admin account is saved last in the products' transaction: a name too long for the column.
    User::saving(function (User $user): void {
        if ($user->role === Role::Admin) {
            $user->name = str_repeat('x', 300);
        }
    });

    $output = runDemo(exit: 1, hidePasswords: true);

    expect($output)->toContain('Data too long for column')
        ->not->toContain('insert into')
        ->not->toContain('$2y$')
        ->and(Product::count())->toBe(0)
        ->and(User::count())->toBe(0);
});

it('leaves a deleted demo product deleted', function () {
    runDemo();
    Product::where('name', 'Quiet Wall Clock')->sole()->delete();

    runDemo();

    expect(Product::count())->toBe(11)->and(Product::withTrashed()->count())->toBe(12);
});

it('says why no order can be placed when every demo product is sold out', function () {
    runDemo();
    Product::query()->update(['stock' => 0]);
    $this->travel(16)->minutes();

    expect(runDemo(exit: 1))->toContain('sold out');
    expect(Order::count())->toBe(3);
});

it('refuses to run in production and creates nothing', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(runDemo(exit: 1))->toContain('Nothing was changed');

    expect(User::count())->toBe(0)->and(Product::count())->toBe(0)->and(Order::count())->toBe(0);
});

it('names the storage and creates no account or order when storage is down', function () {
    config(['filesystems.disks.s3.endpoint' => 'http://127.0.0.1:1', 'filesystems.disks.s3.retries' => 0]);
    Storage::forgetDisk('s3');

    expect(runDemo(exit: 1))->toContain('http://127.0.0.1:1')->toContain('storage-setup');

    expect(User::count())->toBe(0)->and(Product::count())->toBe(0)->and(Order::count())->toBe(0);
});

it('prints new random passwords that work', function () {
    $first = runDemo();
    $second = runDemo();
    $password = printedPassword($second, SeedDemo::CUSTOMER_EMAIL);
    $adminPassword = printedPassword($second, SeedDemo::ADMIN_EMAIL);
    expect(strlen($password))->toBe(16)
        ->and($password)->not->toBe($adminPassword)
        ->and($password)->not->toBe(printedPassword($first, SeedDemo::CUSTOMER_EMAIL));

    $login = fn (string $email, string $password) => $this->postJson('/api/login', compact('email', 'password'));
    $login(SeedDemo::CUSTOMER_EMAIL, 'password')->assertUnauthorized();
    $login(SeedDemo::CUSTOMER_EMAIL, printedPassword($first, SeedDemo::CUSTOMER_EMAIL))->assertUnauthorized();
    $login(SeedDemo::CUSTOMER_EMAIL, $password)->assertOk()->assertJsonPath('data.role', 'customer');
    $login(SeedDemo::ADMIN_EMAIL, $adminPassword)->assertOk()->assertJsonPath('data.role', 'admin');
});

it('hides the passwords, and nothing else, with --hide-passwords', function () {
    $shown = runDemo();
    $hidden = runDemo(hidePasswords: true);

    expect($hidden)->toContain(SeedDemo::CUSTOMER_EMAIL.'  password: (hidden)')
        ->toContain(SeedDemo::ADMIN_EMAIL.'  password: (hidden)')
        ->toContain('Demo data is ready.')
        ->and($shown)->not->toContain('(hidden)')
        ->and(preg_match('/password: (?!\(hidden\))/', $hidden))->toBe(0);
});

it('is what db:seed runs, and no account with a known password is seeded', function () {
    $this->artisan('db:seed')->assertSuccessful();

    expect(Product::count())->toBe(12)
        ->and(User::orderBy('email')->pluck('email')->all())->toBe([SeedDemo::ADMIN_EMAIL, SeedDemo::CUSTOMER_EMAIL]);
});
