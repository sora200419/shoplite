<?php

namespace App\Console\Commands;

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Exceptions\StorageUnavailable;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderCancellation;
use App\Support\OrderPayment;
use App\Support\OrderPlacement;
use App\Support\ProductCatalog;
use App\Support\ProductImages;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use RuntimeException;
use Throwable;

/**
 * Fills a local shop with something to show: 12 products with images, a customer, an admin and
 * three orders (paid, cancelled, waiting for payment). Only for local and test environments.
 *
 * Safe to run again: the products are created once, together with the accounts, and the paid
 * and cancelled orders are recognised by their fixed Idempotency-Key, so none of them is created
 * twice, no stock is reset and an admin's edits stay.
 * Every run gives both accounts a new random password, printed once and stored nowhere else, and
 * makes sure the customer has an unexpired order to pay.
 */
class SeedDemo extends Command
{
    protected $signature = 'shoplite:demo {--hide-passwords : Do not print the new passwords (for CI logs)}';

    protected $description = 'Create demo products, accounts and orders (local only, safe to run again)';

    public const CUSTOMER_EMAIL = 'demo@shoplite.test';

    public const ADMIN_EMAIL = 'demo-admin@shoplite.test';

    public const PAID_KEY = 'demo-order-paid';

    public const CANCELLED_KEY = 'demo-order-cancelled';

    /**
     * Image file (database/seeders/images/{file}.webp) => product. The images are the project's
     * own drawings. The last part of the image key is the position here, so only add at the end.
     *
     * @var array<string, array{name: string, description: string, price_cents: int, stock: int}>
     */
    public const PRODUCTS = [
        'mug' => ['name' => 'Stoneware Mug', 'description' => 'A heavy 350 ml mug with a wide handle. Dishwasher safe.', 'price_cents' => 1450, 'stock' => 40],
        'lamp' => ['name' => 'Folding Desk Lamp', 'description' => 'Warm light on a two-joint arm that folds flat behind a monitor.', 'price_cents' => 4900, 'stock' => 18],
        'notebook' => ['name' => 'Dotted Notebook', 'description' => '160 dotted pages, a pen loop and an elastic band.', 'price_cents' => 1200, 'stock' => 60],
        'bottle' => ['name' => 'Insulated Bottle', 'description' => 'Keeps 500 ml cold for a day or hot for a morning.', 'price_cents' => 2600, 'stock' => 32],
        'tote' => ['name' => 'Canvas Tote Bag', 'description' => 'Undyed cotton canvas with long handles and an inside pocket.', 'price_cents' => 1800, 'stock' => 25],
        'plant' => ['name' => 'Rubber Plant in Clay Pot', 'description' => 'Easy to keep: bright room, water once a week.', 'price_cents' => 3200, 'stock' => 3],
        'clock' => ['name' => 'Quiet Wall Clock', 'description' => 'A 30 cm clock with a sweeping movement, so it never ticks.', 'price_cents' => 3900, 'stock' => 14],
        'headphones' => ['name' => 'Over-Ear Headphones', 'description' => 'Closed-back headphones with soft cushions and a 2 m cable.', 'price_cents' => 8900, 'stock' => 0],
        'backpack' => ['name' => 'Day Backpack', 'description' => '18 litres, a padded 14-inch laptop sleeve and one front pocket.', 'price_cents' => 6400, 'stock' => 12],
        'candle' => ['name' => 'Cedar Candle', 'description' => 'Soy wax with cedar and orange peel. Burns for about 40 hours.', 'price_cents' => 2200, 'stock' => 28],
        'umbrella' => ['name' => 'Compact Umbrella', 'description' => 'Folds to 28 cm and opens with one button.', 'price_cents' => 2400, 'stock' => 2],
        'teapot' => ['name' => 'Two-Cup Teapot', 'description' => 'Glazed clay with a steel strainer. Holds 600 ml.', 'price_cents' => 3600, 'stock' => 16],
    ];

    public function handle(
        ProductImages $images,
        ProductCatalog $catalog,
        OrderPlacement $placement,
        OrderPayment $payment,
        OrderCancellation $cancellation,
    ): int {
        if (! app()->environment('local', 'testing')) {
            $this->error('shoplite:demo creates accounts for showing the app, so it runs only with APP_ENV=local or testing. Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $customer = $this->createProductsAndAccounts($images, $catalog);

            $this->orderOnce($customer, self::PAID_KEY, 2, function (Order $order) use ($customer, $payment): void {
                $payment->pay($customer, $order, 'demo-payment');
            }, $placement);
            $this->orderOnce($customer, self::CANCELLED_KEY, 1, function (Order $order) use ($cancellation): void {
                $cancellation->cancel($order, CancelReason::Customer);
            }, $placement);
            $this->ensurePendingOrder($customer, $placement);
        } catch (StorageUnavailable|FilesystemException $e) {
            // The cause (class and first line only) goes to the log: SDK errors can carry request details.
            if ($e instanceof FilesystemException) {
                $images->unavailable($e);
            }
            $this->error('Could not store the demo images at '.config('filesystems.disks.s3.endpoint').'. Is the s3 service running, and has `php artisan shoplite:storage-setup` been run? Then run this again; it continues where it stopped.');

            return self::FAILURE;
        } catch (Throwable $e) {
            // A QueryException's message holds all the query's values (here a password hash); the driver's names at most a duplicate one.
            $cause = $e instanceof QueryException ? ($e->getPrevious() ?? new RuntimeException('database error')) : $e;
            $this->error('Demo data is incomplete: '.$e::class.': '.strtok($cause->getMessage(), "\n"));
            $this->line('Fix the cause and run this again; it continues where it stopped.');

            return self::FAILURE;
        }

        $this->info('Demo data is ready.');

        return self::SUCCESS;
    }

    /** The fixed storage key of a demo image, in the format App\Support\ProductImages issues. */
    public static function imageKey(string $file): string
    {
        $position = array_search($file, array_keys(self::PRODUCTS), true);

        return sprintf('products/5e0d0000-0000-4000-8000-%012d.webp', (int) $position + 1);
    }

    /**
     * The products and both accounts are created in one transaction, so the admin shows that all
     * products were created, whatever an admin has edited or deleted since. (Registering its
     * address gives a customer, not an admin.) The account's row is locked before its role is read,
     * so a second run at the same time waits, then finds an admin and creates no products.
     *
     * @return User the customer
     */
    private function createProductsAndAccounts(ProductImages $images, ProductCatalog $catalog): User
    {
        foreach (array_keys(self::PRODUCTS) as $file) {
            $key = self::imageKey($file);
            // On every run: the storage volume may have been emptied since.
            if (! Storage::disk('s3')->fileExists($key)) {
                $bytes = file_get_contents(database_path("seeders/images/{$file}.webp"));
                if ($bytes === false) {
                    throw new RuntimeException("The demo image {$file}.webp cannot be read.");
                }
                Storage::disk('s3')->put($key, $bytes, ['ContentType' => 'image/webp']);
            }
        }

        foreach (array_keys(self::PRODUCTS) as $file) {
            $images->checkUploaded(self::imageKey($file));
        }

        [$customer, $new] = DB::transaction(function (): array {
            // Creates the row or leaves it as it is, and locks it exclusively either way (INSERT ...
            // ON DUPLICATE KEY UPDATE). An INSERT IGNORE would take a shared lock on an existing
            // row, and simultaneous runs would deadlock on the next line. A new row is an ordinary
            // customer's until the end.
            User::query()->upsert([[
                'name' => 'Demo Admin',
                'email' => self::ADMIN_EMAIL,
                'password' => Hash::make(Str::random(40)),
                'role' => Role::Customer->value,
            ]], ['email'], ['email']);
            $admin = User::query()->where('email', self::ADMIN_EMAIL)->lockForUpdate()->sole();
            $new = $admin->role !== Role::Admin;

            foreach ($new ? self::PRODUCTS : [] as $file => $data) {
                $product = new Product;
                $product->fill(['name' => $data['name'], 'description' => $data['description'], 'price_cents' => $data['price_cents']]);
                $product->stock = $data['stock'];
                $product->image_key = self::imageKey($file);
                $product->save();
            }
            $customer = $this->account(self::CUSTOMER_EMAIL, 'Demo Customer', Role::Customer);
            $this->account(self::ADMIN_EMAIL, 'Demo Admin', Role::Admin);

            return [$customer, $new];
        }, 3);

        if ($new) {
            $catalog->changed();
        }
        $this->line('Products: '.($new ? count(self::PRODUCTS).' created.' : 'created on an earlier run.'));

        return $customer;
    }

    /** Creates the account, or gives an existing one a new password; prints it once. */
    private function account(string $email, string $name, Role $role): User
    {
        $password = Str::password(16, symbols: false);

        $user = User::firstOrNew(['email' => $email]);
        $user->name = $name;
        $user->password = $password;
        $user->role = $role;
        $user->save();

        $this->line("{$role->value}: {$email}  password: ".($this->option('hide-passwords') ? '(hidden)' : $password));

        return $user;
    }

    /**
     * Places one order under a fixed key and finishes it, unless that key already has an order.
     *
     * @param  Closure(Order): void  $finish
     */
    private function orderOnce(User $user, string $key, int $products, Closure $finish, OrderPlacement $placement): void
    {
        $created = $this->withOwnCartKept($user, function () use ($user, $key, $products, $finish, $placement): bool {
            if (Order::query()->where('user_id', $user->id)->where('idempotency_key', $key)->exists()) {
                return false;
            }
            $finish($this->place($user, $key, $products, $placement));

            return true;
        });

        $this->line("Order {$key}: ".($created ? 'created.' : 'already there.'));
    }

    /** One order the customer can still pay: a new one (new key) when the last has expired or was used. */
    private function ensurePendingOrder(User $user, OrderPlacement $placement): void
    {
        $created = $this->withOwnCartKept($user, function () use ($user, $placement): bool {
            $open = Order::query()->where('user_id', $user->id)
                ->where('status', OrderStatus::Pending)->where('expires_at', '>', now())->exists();
            if ($open) {
                return false;
            }
            $this->place($user, 'demo-pending-'.Str::uuid(), 1, $placement);

            return true;
        });

        $this->line('Order waiting for payment: '.($created
            ? 'created; it expires in '.config('shoplite.order_ttl_minutes').' minutes.'
            : 'already there.'));
    }

    /**
     * Runs $work in one transaction, with the customer's cart emptied for it and put back exactly
     * as it was. Placing an order turns the WHOLE cart into the order, so without this the
     * customer's own products would be ordered. If anything fails, everything rolls back.
     *
     * The user row is locked first (App\Support\Cart::set takes the same lock), so the cart
     * cannot change meanwhile and a second run of this command waits, then sees the orders.
     *
     * @param  Closure(): bool  $work
     */
    private function withOwnCartKept(User $user, Closure $work): bool
    {
        return DB::transaction(function () use ($user, $work): bool {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $own = CartItem::query()->where('user_id', $user->id)->orderBy('id')->lockForUpdate()->get()
                ->map(fn (CartItem $line): array => $line->getAttributes())->all();
            CartItem::query()->where('user_id', $user->id)->delete();

            $done = $work();

            CartItem::query()->insert($own);

            return $done;
        }, 3);
    }

    /** Puts one each of $count demo products (those with the most stock) in the empty cart and orders it. */
    private function place(User $user, string $key, int $count, OrderPlacement $placement): Order
    {
        $products = Product::query()
            ->whereIn('image_key', array_map(self::imageKey(...), array_keys(self::PRODUCTS)))
            ->where('stock', '>', 0)
            ->orderByDesc('stock')->orderBy('id')
            ->limit($count)
            ->get();
        if ($products->isEmpty()) {
            throw new RuntimeException('Every demo product is sold out, deleted or has another image, so no demo order can be placed. Add stock on the admin page.');
        }

        foreach ($products as $product) {
            $line = new CartItem;
            $line->user_id = $user->id;
            $line->product_id = $product->id;
            $line->quantity = 1;
            $line->save();
        }

        return $placement->place($user, $key)['order'];
    }
}
