<?php

namespace Tests\E2E;

use App\Classes\Cart as CartHelper;
use App\Helpers\ExtensionHelper;
use App\Livewire\Cart as CartComponent;
use App\Livewire\Products\Checkout;
use App\Livewire\Services\Cancel;
use App\Livewire\Services\Upgrade;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Real end-to-end run: Paymenter (real DB, real jobs/observers/cron) -> FeatherPanel admin API
 * (local panel with mock Wings / Proxmox / FeatherQuilld daemons).
 *
 * Env: FP_URL, FP_KEY_FILE, FP_GAME (json), FP_VDS (json), FP_WEB (json) with the panel ids to use, FP_WEB_PACKAGE (hosting package id).
 * Run: php vendor/bin/phpunit -c phpunit.e2e.xml (see TESTING.md).
 */
class FeatherPanelE2ETest extends TestCase
{
    private static string $run;

    private Server $server;

    private User $customer;

    public static function setUpBeforeClass(): void
    {
        self::$run = 'e2e' . date('His');
    }

    protected function setUp(): void
    {
        parent::setUp();
        // The suspend cron acts on every overdue service in this local DB; retire services left by earlier aborted runs.
        Service::whereIn('status', ['active', 'suspended', 'pending'])->update(['status' => 'cancelled']);
        $this->server = Server::firstOrCreate(['extension' => 'FeatherPanel', 'type' => 'server'], ['name' => 'FeatherPanel (local)', 'enabled' => true]);
        foreach ([
            'host' => [getenv('FP_URL'), false],
            'api_key' => [trim(file_get_contents(getenv('FP_KEY_FILE'))), true],
            'external_id_prefix' => ['pm' . self::$run . '-', false],
            'sso_expires' => ['5', false],
        ] as $key => [$value, $enc]) {
            $this->server->settings()->updateOrCreate(['key' => $key], ['value' => $value, 'encrypted' => $enc]);
        }
        $this->customer = User::firstOrCreate(['email' => 'e2e-customer-' . self::$run . '@example.test'], [
            'first_name' => 'Erika', 'last_name' => 'Tester', 'password' => bcrypt(Str::random(20)), 'email_verified_at' => now(),
        ]);
        config(['settings' => array_merge(collect(config('settings'))->toArray(), ['tos' => false, 'mail_must_verify' => false])]);
    }

    private function fp(string $method, string $path, array $data = []): array
    {
        $r = Http::withToken(trim(file_get_contents(getenv('FP_KEY_FILE'))))->acceptJson()->send($method, rtrim(getenv('FP_URL'), '/') . $path, $data ? ['json' => $data] : []);

        return ['status' => $r->status(), 'data' => $r->json('data')];
    }

    private function log(string $msg): void
    {
        fwrite(STDERR, '[e2e] ' . $msg . "\n");
    }

    private function makeProduct(string $type, string $name, array $settings, int $price = 10): Product
    {
        $category = Category::firstOrCreate(['slug' => 'fp-' . self::$run], ['name' => 'FeatherPanel ' . self::$run, 'description' => 'e2e']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name . '-' . self::$run),
            'description' => $name, 'server_id' => $this->server->id, 'allow_quantity' => 'disabled',
        ]);
        $plan = $product->plans()->create(['name' => 'Monthly', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'month']);
        $plan->prices()->create(['price' => $price, 'currency_code' => 'USD']);
        foreach (['product_type' => $type] + $settings as $k => $v) {
            $product->settings()->create(['key' => $k, 'value' => is_array($v) ? json_encode($v) : (string) $v, 'type' => is_array($v) ? 'array' : 'string']);
        }

        return $product->fresh();
    }

    /** Order through the real Livewire checkout + cart, then pay the invoice through ExtensionHelper::addPayment. */
    private function orderAndPay(Product $product, array $checkoutConfig): Service
    {
        Once::flush();
        $before = (int) \App\Models\Cart::max('id');
        if ($checkoutConfig === []) {
            // Single plan, nothing to ask: the product page adds it to the cart and redirects (real HTTP route).
            $this->actingAs($this->customer)->withSession($this->loginUser($this->customer))->get(route('products.checkout', [$product->category->slug, $product->slug]))->assertRedirect(route('cart'));
        } else {
            $component = Livewire::actingAs($this->customer)->test(Checkout::class, ['category' => $product->category, 'product' => $product->slug]);
            foreach ($checkoutConfig as $k => $v) {
                $component->set('checkoutConfig.' . $k, $v);
            }
            $component->call('checkout')->assertHasNoErrors();
        }
        $cart = \App\Models\Cart::where('id', '>', $before)->latest('id')->firstOrFail();
        $this->assertSame(1, $cart->items()->count(), 'item in cart');
        Once::flush();

        Livewire::withCookies(['cart' => $cart->ulid])->actingAs($this->customer)->test(CartComponent::class)->call('checkout');
        $service = Service::where('user_id', $this->customer->id)->where('product_id', $product->id)->latest('id')->firstOrFail();
        $this->assertSame(Service::STATUS_PENDING, $service->status);
        $invoice = $service->invoices()->where('status', 'pending')->firstOrFail();
        $this->log("ordered {$product->name}: service #{$service->id}, invoice #{$invoice->id} ({$invoice->formattedTotal})");

        ExtensionHelper::addPayment($invoice->id, null, $invoice->remaining, transactionId: 'e2e-' . Str::random(8));
        $service->refresh();
        $this->assertSame(Service::STATUS_ACTIVE, $service->status, 'service active after payment');
        $this->log("paid invoice #{$invoice->id} -> service #{$service->id} active (CreateJob ran)");

        return $service;
    }

    /** Overdue -> real cron suspends; paying the renewal invoice -> RenewServiceService unsuspends. */
    private function suspendViaCronAndRenew(Service $service): void
    {
        $service->update(['expires_at' => now()->subDays(5)]);
        Artisan::call('app:cron-job');
        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status, 'cron suspended the overdue service');
        $this->log("cron suspended service #{$service->id}");
        $this->afterSuspend($service);

        $invoice = $service->invoices()->where('status', 'pending')->latest('id')->first();
        if (!$invoice) {
            $invoice = Invoice::create(['user_id' => $service->user_id, 'currency_code' => 'USD', 'due_at' => now()]);
            $invoice->items()->create(['reference_id' => $service->id, 'reference_type' => Service::class, 'price' => $service->price, 'quantity' => 1, 'description' => 'Renewal']);
        }
        ExtensionHelper::addPayment($invoice->id, null, $invoice->fresh()->remaining, transactionId: 'e2e-renew-' . Str::random(6));
        $service->refresh();
        $this->assertSame(Service::STATUS_ACTIVE, $service->status, 'service active after renewal payment');
        $this->log("renewal invoice #{$invoice->id} paid -> service #{$service->id} unsuspended");
    }

    private $afterSuspendHook;

    private function afterSuspend(Service $service): void
    {
        ($this->afterSuspendHook)($service);
    }

    private function upgradeTo(Service $service, Product $target): void
    {
        $service->product->upgrades()->syncWithoutDetaching([$target->id]);
        $service->refresh();
        Livewire::actingAs($this->customer)->test(Upgrade::class, ['service' => $service])
            ->set('upgrade', $target->id)->call('nextStep')->call('doUpgrade');
        $invoice = Invoice::whereHas('items', fn ($q) => $q->where('reference_type', \App\Models\ServiceUpgrade::class))
            ->where('user_id', $this->customer->id)->where('status', 'pending')->latest('id')->first();
        if ($invoice) {
            ExtensionHelper::addPayment($invoice->id, null, $invoice->remaining, transactionId: 'e2e-upg-' . Str::random(6));
            $this->log("upgrade invoice #{$invoice->id} paid");
        }
        $service->refresh();
        $this->assertSame($target->id, $service->product_id, 'service moved to upgraded product');
        $this->log("service #{$service->id} upgraded to {$target->name} (UpgradeJob ran)");
    }

    private function cancelImmediately(Service $service): void
    {
        Livewire::actingAs($this->customer)->test(Cancel::class, ['service' => $service])
            ->set('type', 'immediate')->set('reason', 'e2e terminate')->call('cancelService');
        $service->refresh();
        $this->assertSame(Service::STATUS_CANCELLED, $service->status);
        $this->log("service #{$service->id} cancelled immediately (TerminateJob ran)");
    }

    private function ext(Service $service): string
    {
        return 'pm' . self::$run . '-' . $service->id;
    }

    public function test_game_server_full_lifecycle(): void
    {
        $cfg = json_decode(getenv('FP_GAME'), true);
        $small = $this->makeProduct('game', 'Game Small', $cfg + ['memory' => 1024, 'swap' => 0, 'disk' => 4096, 'cpu' => 100, 'io' => 500, 'databases' => 1, 'backups' => 1, 'additional_allocations' => 0, 'environment' => '{"MINECRAFT_VERSION":"1.21.4"}']);
        $big = $this->makeProduct('game', 'Game Big', $cfg + ['memory' => 4096, 'swap' => 0, 'disk' => 16384, 'cpu' => 300, 'io' => 500, 'databases' => 3, 'backups' => 5, 'additional_allocations' => 1, 'environment' => '{"MINECRAFT_VERSION":"1.21.4"}'], 20);

        $service = $this->orderAndPay($small, []);
        $s = $this->fp('GET', '/api/admin/servers/external/' . $this->ext($service));
        $this->assertSame(200, $s['status']);
        $this->assertSame(1024, (int) $s['data']['memory']);
        $this->log('panel server #' . $s['data']['id'] . ' ' . $s['data']['uuidShort'] . ' owner ' . $s['data']['owner_id'] . ' mem ' . $s['data']['memory']);
        $vars = $this->fp('GET', '/api/admin/servers/' . $s['data']['id'] . '/variables')['data'];
        $this->assertStringContainsString('1.21.4', json_encode($vars));

        $owner = $this->fp('GET', '/api/admin/users?search=' . urlencode($this->customer->email))['data']['users'][0];
        $this->assertSame($this->customer->email, $owner['email']);

        $this->afterSuspendHook = function (Service $svc) {
            $s = $this->fp('GET', '/api/admin/servers/external/' . $this->ext($svc));
            $this->assertSame(1, (int) $s['data']['suspended'], 'panel server suspended');
            $this->log('panel server suspended=' . $s['data']['suspended']);
        };
        $this->suspendViaCronAndRenew($service);
        $s = $this->fp('GET', '/api/admin/servers/external/' . $this->ext($service));
        $this->assertSame(0, (int) $s['data']['suspended'], 'panel server unsuspended');

        $this->upgradeTo($service, $big);
        $s = $this->fp('GET', '/api/admin/servers/external/' . $this->ext($service));
        $this->assertSame(4096, (int) $s['data']['memory']);
        $this->assertSame(16384, (int) $s['data']['disk']);
        $allocs = $this->fp('GET', '/api/admin/servers/' . $s['data']['id'] . '/allocations')['data']['allocations'] ?? [];
        $this->assertCount(2, $allocs, 'extra port assigned on upgrade');
        $this->log('panel server after upgrade: mem ' . $s['data']['memory'] . ' disk ' . $s['data']['disk'] . ' allocations ' . count($allocs));

        $actions = ExtensionHelper::getActions($service->fresh());
        $this->assertSame('ssoLink', $actions[0]['function']);
        $link = ExtensionHelper::callService($service->fresh(), 'ssoLink');
        $this->assertStringStartsWith(rtrim(getenv('FP_URL'), '/') . '/auth/login?sso_token=', $link);
        $this->log('client actions: ' . json_encode(array_map(fn ($a) => $a['label'] . (isset($a['text']) ? '=' . $a['text'] : ''), $actions)));

        $this->cancelImmediately($service);
        $this->assertSame(404, $this->fp('GET', '/api/admin/servers/external/' . $this->ext($service))['status'], 'panel server deleted');
        $this->log('panel server gone after terminate');
    }

    public function test_vds_full_lifecycle(): void
    {
        $cfg = json_decode(getenv('FP_VDS'), true);
        $small = $this->makeProduct('vds', 'VDS S', $cfg + ['memory' => 1024, 'cpus' => 1, 'cores' => 1, 'disk' => 10, 'ci_user' => 'admin', 'create_wait' => 30]);
        $big = $this->makeProduct('vds', 'VDS L', $cfg + ['memory' => 4096, 'cpus' => 1, 'cores' => 4, 'disk' => 40, 'ci_user' => 'admin', 'create_wait' => 30], 30);

        $service = $this->orderAndPay($small, ['hostname' => 'e2e-' . self::$run . '.example.test']);
        $v = $this->fp('GET', '/api/admin/vm-instances/external/' . $this->ext($service));
        $this->assertSame(200, $v['status'], 'VM exists on panel after activation');
        $vm = $v['data']['instance'];
        $this->assertSame(1024, (int) $vm['memory']);
        $this->log('panel VM #' . $vm['id'] . ' vmid ' . $vm['vmid'] . ' ip ' . $vm['ip_address'] . ' status ' . $vm['status'] . ' hostname ' . $vm['hostname']);

        $this->afterSuspendHook = function (Service $svc) {
            $vm = $this->fp('GET', '/api/admin/vm-instances/external/' . $this->ext($svc))['data']['instance'];
            $this->assertTrue(in_array($vm['suspended'] ?? null, [1, true, '1', 'true'], true) || ($vm['status'] ?? '') === 'suspended', 'VM suspended: ' . json_encode(['suspended' => $vm['suspended'] ?? null, 'status' => $vm['status']]));
            $this->log('panel VM suspended=' . json_encode($vm['suspended'] ?? null) . ' status=' . $vm['status']);
        };
        $this->suspendViaCronAndRenew($service);
        $vm = $this->fp('GET', '/api/admin/vm-instances/external/' . $this->ext($service))['data']['instance'];
        $this->assertFalse(in_array($vm['suspended'] ?? null, [1, true, '1', 'true'], true), 'VM unsuspended');

        $this->upgradeTo($service, $big);
        $vm = $this->fp('GET', '/api/admin/vm-instances/external/' . $this->ext($service))['data']['instance'];
        $this->assertSame(4096, (int) $vm['memory']);
        $this->assertSame(4, (int) $vm['cores']);
        $this->log('panel VM after upgrade: mem ' . $vm['memory'] . ' cores ' . $vm['cores'] . ' disk_gb ' . $vm['disk_gb']);

        $link = ExtensionHelper::callService($service->fresh(), 'ssoLink');
        $this->assertStringContainsString('redirect=%2Fvds%2F' . $vm['id'], $link);

        $this->cancelImmediately($service);
        // Deletion is an async panel task; wait for the runner.
        $gone = false;
        for ($i = 0; $i < 20 && !$gone; $i++) {
            sleep(1);
            $gone = $this->fp('GET', '/api/admin/vm-instances/external/' . $this->ext($service))['status'] === 404;
        }
        $this->assertTrue($gone, 'VM deleted on panel');
        $this->log('panel VM gone after terminate');
    }

    public function test_webhosting_full_lifecycle(): void
    {
        $cfg = json_decode(getenv('FP_WEB'), true);
        $small = $this->makeProduct('web', 'Web Starter', $cfg + ['disk' => 1024, 'cpu_limit' => 1, 'memory_limit' => 256, 'database_limit' => 1, 'mailbox_limit' => 1, 'ssl' => 0]);
        $big = $this->makeProduct('web', 'Web Business', $cfg + ['hosting_package_id' => getenv('FP_WEB_PACKAGE'), 'ssl' => 0], 25);

        $domain = 'shop-' . self::$run . '.example.test';
        $service = $this->orderAndPay($small, ['domain' => $domain]);
        $w = $this->fp('GET', '/api/admin/webspaces/external/' . $this->ext($service));
        $this->assertSame(200, $w['status']);
        $ws = $w['data']['webspace'] ?? $w['data'];
        $this->assertContains($domain, $ws['domains']);
        $this->assertSame(1024, (int) $ws['disk']);
        $this->log('panel WebSpace ' . $ws['uuid'] . ' domains ' . json_encode($ws['domains']) . ' status ' . $ws['status'] . ' disk ' . $ws['disk']);

        $this->afterSuspendHook = function (Service $svc) {
            $w = $this->fp('GET', '/api/admin/webspaces/external/' . $this->ext($svc))['data'];
            $ws = $w['webspace'] ?? $w;
            $this->assertSame('suspended', $ws['status']);
            $this->log('panel WebSpace status=' . $ws['status']);
        };
        $this->suspendViaCronAndRenew($service);
        $w = $this->fp('GET', '/api/admin/webspaces/external/' . $this->ext($service))['data'];
        $this->assertNotSame('suspended', ($w['webspace'] ?? $w)['status']);

        $this->upgradeTo($service, $big);
        $w = $this->fp('GET', '/api/admin/webspaces/external/' . $this->ext($service))['data'];
        $ws = $w['webspace'] ?? $w;
        $pkg = $this->fp('GET', '/api/admin/hosting-packages/' . getenv('FP_WEB_PACKAGE'))['data'];
        $pkg = $pkg['package'] ?? $pkg;
        $this->assertSame((int) $pkg['disk'], (int) $ws['disk']);
        $this->assertSame((int) $pkg['mailbox_limit'], (int) $ws['mailbox_limit']);
        $this->log('panel WebSpace after upgrade: disk ' . $ws['disk'] . ' mailboxes ' . $ws['mailbox_limit'] . ' dbs ' . $ws['database_limit']);

        $this->cancelImmediately($service);
        $this->assertSame(404, $this->fp('GET', '/api/admin/webspaces/external/' . $this->ext($service))['status']);
        $this->log('panel WebSpace gone after terminate');
    }
}
