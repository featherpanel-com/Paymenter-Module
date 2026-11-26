<?php

namespace Tests\Feature\FeatherPanel;

use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use Exception;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Paymenter\Extensions\Servers\FeatherPanel\FeatherPanel;
use Tests\TestCase;

/**
 * Mocked-HTTP tests for the FeatherPanel server extension.
 * Copy to tests/Feature/FeatherPanel/ in a Paymenter checkout and run:
 *   php artisan test tests/Feature/FeatherPanel
 */
class FeatherPanelExtensionTest extends TestCase
{
    private const HOST = 'https://panel.test';

    /** @var array<string, callable|array> */
    private array $routes = [];

    /** @var array<int, array{method:string,path:string,body:array,query:array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->routes = [];
        $this->calls = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $url = parse_url($request->url());
            $path = $url['path'] ?? '/';
            parse_str($url['query'] ?? '', $query);
            $method = strtoupper($request->method());
            $body = json_decode($request->body() ?: '[]', true) ?: [];
            $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body, 'query' => $query];
            $this->assertSame('Bearer fp-test-key', $request->header('Authorization')[0] ?? null);

            foreach ($this->routes as $pattern => $handler) {
                [$m, $p] = explode(' ', $pattern, 2);
                if ($m === $method && preg_match('#^' . $p . '$#', $path, $mm)) {
                    $out = is_callable($handler) ? $handler($body, $query, $mm) : $handler;
                    [$status, $data] = $out;

                    return Http::response($status >= 400
                        ? ['success' => false, 'message' => $data['message'] ?? 'error', 'error_message' => $data['message'] ?? 'error', 'error_code' => $data['code'] ?? 'ERR', 'data' => $data['data'] ?? null]
                        : ['success' => true, 'message' => 'ok', 'data' => $data], $status);
                }
            }

            return Http::response(['success' => false, 'message' => 'unmocked ' . $method . ' ' . $path, 'error_code' => 'UNMOCKED'], 599);
        });
    }

    private function ext(array $config = []): FeatherPanel
    {
        return new FeatherPanel(array_merge(['host' => self::HOST . '/', 'api_key' => 'fp-test-key', 'external_id_prefix' => 'paymenter-'], $config));
    }

    private function service(int $id = 42): Service
    {
        $user = new User(['email' => 'jane@example.com', 'first_name' => 'Jane', 'last_name' => 'Doe']);
        $user->id = 7;
        $product = new Product(['name' => 'Gold']);
        $service = new Service;
        $service->id = $id;
        $service->setRelation('user', $user);
        $service->setRelation('product', $product);

        return $service;
    }

    private function calls(string $method, string $pathRegex): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === $method && preg_match('#^' . $pathRegex . '$#', $c['path'])));
    }

    private function userRoutes(bool $exists): void
    {
        $this->routes['GET /api/admin/users'] = fn ($b, $q) => [200, ['users' => $exists ? [
            ['id' => 3, 'uuid' => 'u-3', 'email' => 'other-jane@example.com'],
            ['id' => 5, 'uuid' => 'u-5', 'email' => 'JANE@example.com'],
        ] : [], 'pagination' => ['has_next' => false]]];
        $this->routes['PUT /api/admin/users'] = [201, ['user_id' => 9, 'uuid' => 'u-9']];
    }

    private function gameSettings(array $extra = []): array
    {
        return array_merge([
            'product_type' => 'game', 'location_ids' => ['1'], 'node_id' => '', 'realm_id' => '1', 'spell_id' => '2',
            'memory' => '2048', 'swap' => '0', 'disk' => '10240', 'cpu' => '200', 'io' => '500', 'threads' => '',
            'databases' => '2', 'backups' => '3', 'additional_allocations' => '1',
            'environment' => '{"MINECRAFT_VERSION":"1.21.4"}', 'skip_scripts' => '0', 'oom_killer' => '1',
        ], $extra);
    }

    private function gameCatalogRoutes(): void
    {
        $this->routes['GET /api/admin/spells/2'] = [200, ['spell' => ['id' => 2, 'startup' => 'java -jar {{SERVER_JARFILE}}', 'docker_images' => '{"Java 21":"img:21"}', 'default_docker_image' => '']]];
        $this->routes['GET /api/admin/spells/2/variables'] = [200, ['variables' => [
            ['env_variable' => 'SERVER_JARFILE', 'default_value' => 'server.jar'],
            ['env_variable' => 'MINECRAFT_VERSION', 'default_value' => 'latest'],
            ['env_variable' => 'MOTD', 'default_value' => 'hi'],
        ]]];
        $this->routes['GET /api/admin/nodes'] = [200, ['nodes' => [
            ['id' => 10, 'location_id' => 2, 'maintenance_mode' => 0],
            ['id' => 11, 'location_id' => 1, 'maintenance_mode' => 1],
            ['id' => 12, 'location_id' => 1, 'maintenance_mode' => 0],
        ], 'pagination' => ['has_next' => false]]];
        $this->routes['GET /api/admin/allocations'] = fn ($b, $q) => [200, ['allocations' => (int) $q['node_id'] === 12
            ? [['id' => 100, 'port' => 25565, 'server_id' => null], ['id' => 101, 'port' => 25566, 'server_id' => null]]
            : []]];
    }

    public function test_test_config_ok_and_error(): void
    {
        $this->routes['GET /api/admin/users'] = [200, ['users' => []]];
        $this->routes['GET /api/admin/locations'] = [200, ['locations' => []]];
        $this->assertTrue($this->ext()->testConfig());

        $this->routes = ['GET /api/admin/users' => [401, ['message' => 'Invalid API key', 'code' => 'INVALID_API_KEY']]];
        $result = $this->ext()->testConfig();
        $this->assertIsString($result);
        $this->assertStringContainsString('Invalid API key', $result);
    }

    public function test_game_create_creates_user_picks_node_and_sends_variables(): void
    {
        $this->userRoutes(false);
        $this->gameCatalogRoutes();
        $found = false;
        $this->routes['GET /api/admin/servers/external/paymenter-42'] = function () use (&$found) {
            return $found ? [200, ['id' => 55, 'uuid' => 'srv-uuid', 'uuidShort' => 'abcd1234', 'node_id' => 12]] : [404, ['message' => 'not found']];
        };
        $this->routes['PUT /api/admin/servers'] = function () use (&$found) {
            $found = true;

            return [201, ['server_id' => 55]];
        };
        $this->routes['POST /api/admin/servers/55/allocations'] = [200, []];

        $result = $this->ext()->createServer($this->service(), $this->gameSettings(), ['MOTD' => 'From config option']);

        $this->assertSame(55, $result['server']);
        $this->assertSame(self::HOST . '/server/abcd1234', $result['link']);

        $userCreate = $this->calls('PUT', '/api/admin/users')[0]['body'];
        $this->assertSame('jane@example.com', $userCreate['email']);
        $this->assertMatchesRegularExpression('/^[a-z0-9_]+_[a-z0-9]{5}$/', $userCreate['username']);
        $this->assertGreaterThanOrEqual(8, strlen($userCreate['password']));

        $body = $this->calls('PUT', '/api/admin/servers')[0]['body'];
        $this->assertSame('paymenter-42', $body['external_id']);
        $this->assertSame(9, $body['owner_id']);
        $this->assertSame(12, $body['node_id'], 'node in location 1 that is not in maintenance');
        $this->assertSame(100, $body['allocation_id']);
        $this->assertSame('img:21', $body['image']);
        $this->assertSame(['SERVER_JARFILE' => 'server.jar', 'MINECRAFT_VERSION' => '1.21.4', 'MOTD' => 'From config option'], $body['variables']);
        $this->assertSame(2048, $body['memory']);
        $this->assertSame(2, $body['database_limit']);
        $this->assertSame(3, $body['backup_limit']);
        $this->assertSame(2, $body['allocation_limit']);
        $this->assertTrue($body['oom_killer']);
        $this->assertSame(['allocation_id' => 101], $this->calls('POST', '/api/admin/servers/55/allocations')[0]['body']);
    }

    public function test_game_create_is_idempotent_and_reuses_existing_user(): void
    {
        $this->userRoutes(true);
        $this->routes['GET /api/admin/servers/external/paymenter-42'] = [200, ['id' => 55, 'uuid' => 'srv', 'uuidShort' => 'abcd1234']];

        $result = $this->ext()->createServer($this->service(), $this->gameSettings(), []);

        $this->assertSame(55, $result['server']);
        $this->assertCount(0, $this->calls('PUT', '/api/admin/servers'));
        $this->assertCount(0, $this->calls('PUT', '/api/admin/users'));
    }

    public function test_game_create_fails_without_free_allocations(): void
    {
        $this->userRoutes(true);
        $this->gameCatalogRoutes();
        $this->routes['GET /api/admin/servers/external/paymenter-42'] = [404, []];
        $this->routes['GET /api/admin/allocations'] = [200, ['allocations' => []]];

        $this->expectExceptionMessage('No node has 2 free allocation(s)');
        $this->ext()->createServer($this->service(), $this->gameSettings(), []);
    }

    public function test_game_suspend_unsuspend_upgrade_terminate(): void
    {
        $server = ['id' => 55, 'uuid' => 'srv', 'uuidShort' => 'abcd1234', 'node_id' => 12];
        $this->routes['GET /api/admin/servers/external/paymenter-42'] = [200, $server];
        $this->routes['POST /api/admin/servers/55/suspend'] = [200, []];
        $this->routes['POST /api/admin/servers/55/unsuspend'] = [200, []];
        $this->routes['PATCH /api/admin/servers/55'] = [200, []];
        $this->routes['GET /api/admin/servers/55/allocations'] = [200, ['allocations' => [['id' => 100]]]];
        $this->routes['GET /api/admin/allocations'] = [200, ['allocations' => [['id' => 102, 'server_id' => null], ['id' => 103, 'server_id' => null]]]];
        $this->routes['POST /api/admin/servers/55/allocations'] = [200, []];
        $this->routes['DELETE /api/admin/servers/55'] = [200, []];

        $ext = $this->ext();
        $settings = $this->gameSettings();
        $this->assertTrue($ext->suspendServer($this->service(), $settings, []));
        $this->assertTrue($ext->unsuspendServer($this->service(), $settings, []));
        $this->assertTrue($ext->upgradeServer($this->service(), $this->gameSettings(['memory' => '4096', 'additional_allocations' => '2']), []));
        $this->assertTrue($ext->terminateServer($this->service(), $settings, []));

        $patch = $this->calls('PATCH', '/api/admin/servers/55')[0]['body'];
        $this->assertSame(4096, $patch['memory']);
        $this->assertSame(3, $patch['allocation_limit']);
        $this->assertCount(2, $this->calls('POST', '/api/admin/servers/55/allocations'), 'tops up to 1 + 2 allocations');
        $this->assertCount(1, $this->calls('DELETE', '/api/admin/servers/55'));
    }

    public function test_terminate_missing_resource_is_a_no_op_but_suspend_fails(): void
    {
        $this->routes['GET /api/admin/servers/external/paymenter-42'] = [404, []];
        $this->assertTrue($this->ext()->terminateServer($this->service(), $this->gameSettings(), []));
        $this->assertCount(0, $this->calls('DELETE', '/api/admin/servers/.*'));

        $this->expectExceptionMessage('Service not found on the panel');
        $this->ext()->suspendServer($this->service(), $this->gameSettings(), []);
    }

    private function vdsSettings(array $extra = []): array
    {
        return array_merge(['product_type' => 'vds', 'vm_node_id' => '1', 'template_id' => '3', 'memory' => '2048', 'cpus' => '1', 'cores' => '2', 'disk' => '20', 'ci_user' => 'admin', 'create_wait' => '5'], $extra);
    }

    public function test_vds_create_waits_for_creation_and_returns_credentials(): void
    {
        $this->userRoutes(true);
        $this->routes['GET /api/admin/vm-instances/external/paymenter-42'] = [404, ['message' => 'not found']];
        $this->routes['PUT /api/admin/vm-instances'] = [202, ['creation_id' => 'c0ffee']];
        $polls = 0;
        $this->routes['GET /api/admin/vm-instances/creation-status/c0ffee'] = function () use (&$polls) {
            $polls++;

            return [200, $polls < 2 ? ['status' => 'cloning'] : ['status' => 'active', 'instance' => ['id' => 77, 'ip_address' => '10.0.0.5'], 'ci_user' => 'admin']];
        };

        $result = $this->ext()->createServer($this->service(), $this->vdsSettings(), ['hostname' => 'My-Box.example.com']);

        $body = $this->calls('PUT', '/api/admin/vm-instances')[0]['body'];
        $this->assertSame('paymenter-42', $body['external_id']);
        $this->assertSame('u-5', $body['user_uuid']);
        $this->assertSame(3, $body['template_id']);
        $this->assertSame('my-box.example.com', $body['hostname']);
        $this->assertSame(20, $body['disk']);
        $this->assertSame(77, $result['server']);
        $this->assertSame('10.0.0.5', $result['ip']);
        $this->assertSame($body['ci_password'], $result['password']);
        $this->assertSame(self::HOST . '/vds/77', $result['link']);
    }

    public function test_vds_create_retry_while_pending_does_not_create_twice(): void
    {
        $this->userRoutes(true);
        $this->routes['GET /api/admin/vm-instances/external/paymenter-42'] = [404, ['message' => 'creating', 'code' => 'CREATION_IN_PROGRESS', 'data' => ['creation_id' => 'c0ffee']]];

        $result = $this->ext()->createServer($this->service(), $this->vdsSettings(), []);

        $this->assertSame('creating', $result['status']);
        $this->assertSame('c0ffee', $result['creation_id']);
        $this->assertCount(0, $this->calls('PUT', '/api/admin/vm-instances'));

        $this->expectExceptionMessage('still being created');
        $this->ext()->terminateServer($this->service(), $this->vdsSettings(), []);
    }

    public function test_vds_lifecycle_and_disk_grow_only(): void
    {
        $vm = ['id' => 77, 'memory' => 2048, 'cpus' => 1, 'cores' => 2, 'disk_gb' => 20, 'vm_type' => 'qemu', 'status' => 'running', 'ip_address' => '10.0.0.5'];
        $this->routes['GET /api/admin/vm-instances/external/paymenter-42'] = [200, ['instance' => $vm]];
        foreach (['suspend', 'unsuspend', 'resize-disk'] as $a) {
            $this->routes['POST /api/admin/vm-instances/77/' . $a] = [200, []];
        }
        $this->routes['PATCH /api/admin/vm-instances/77'] = [200, []];
        $this->routes['DELETE /api/admin/vm-instances/77'] = [202, ['task_id' => 't1']];

        $ext = $this->ext();
        $this->assertTrue($ext->suspendServer($this->service(), $this->vdsSettings(), []));
        $this->assertTrue($ext->unsuspendServer($this->service(), $this->vdsSettings(), []));
        $this->assertTrue($ext->upgradeServer($this->service(), $this->vdsSettings(['memory' => '4096', 'cores' => '4', 'disk' => '40']), []));
        $this->assertTrue($ext->upgradeServer($this->service(), $this->vdsSettings(['disk' => '10']), []));
        $this->assertTrue($ext->terminateServer($this->service(), $this->vdsSettings(), []));

        $suspend = $this->calls('POST', '/api/admin/vm-instances/77/suspend')[0]['body'];
        $this->assertSame('payment_overdue', $suspend['reason_category'], 'FP requires a moderation reason on suspend');
        $this->assertNotEmpty($suspend['reason']);
        $this->assertSame(['memory' => 4096, 'cores' => 4], $this->calls('PATCH', '/api/admin/vm-instances/77')[0]['body']);
        $resizes = $this->calls('POST', '/api/admin/vm-instances/77/resize-disk');
        $this->assertCount(1, $resizes, 'disk never shrinks');
        $this->assertSame(['disk' => 'scsi0', 'size' => '40G'], $resizes[0]['body']);
        $this->assertCount(1, $this->calls('DELETE', '/api/admin/vm-instances/77'));
    }

    private function webSettings(array $extra = []): array
    {
        return array_merge(['product_type' => 'web', 'web_node_id' => '1', 'webplate_id' => '4', 'hosting_package_id' => '', 'disk' => '2048', 'cpu_limit' => '1', 'memory_limit' => '512', 'bandwidth_limit_gb' => '', 'database_limit' => '2', 'mailbox_limit' => '5', 'ssl' => '1'], $extra);
    }

    public function test_web_create_with_domain_and_package_limits(): void
    {
        $this->userRoutes(true);
        $this->routes['GET /api/admin/webspaces/external/paymenter-42'] = [404, []];
        $this->routes['GET /api/admin/hosting-packages/6'] = [200, ['id' => 6, 'disk' => 5120, 'cpu_limit' => 2, 'memory_limit' => 1024, 'bandwidth_limit_gb' => 200, 'database_limit' => 5, 'mailbox_limit' => 10]];
        $this->routes['PUT /api/admin/webspaces'] = [201, ['webspace' => ['uuid' => 'ws-uuid', 'uuidShort' => 'ws000001', 'domains' => ['shop.example.com']]]];

        $result = $this->ext()->createServer($this->service(), $this->webSettings(['hosting_package_id' => '6']), ['domain' => 'Shop.Example.com']);

        $body = $this->calls('PUT', '/api/admin/webspaces')[0]['body'];
        $this->assertSame('paymenter-42', $body['external_id']);
        $this->assertSame(['shop.example.com'], $body['domains']);
        $this->assertSame(5, $body['owner_id']);
        $this->assertSame(6, $body['hosting_package_id']);
        $this->assertSame(5120, $body['disk']);
        $this->assertSame(200, $body['bandwidth_limit_gb']);
        $this->assertTrue($body['ssl']);
        $this->assertSame('ws-uuid', $result['server']);
        $this->assertSame(self::HOST . '/webspace/ws000001', $result['link']);
    }

    public function test_web_lifecycle(): void
    {
        $this->routes['GET /api/admin/webspaces/external/paymenter-42'] = [200, ['webspace' => ['uuid' => 'ws-uuid', 'uuidShort' => 'ws000001', 'status' => 'installed', 'domains' => ['a.example.com']]]];
        $this->routes['POST /api/admin/webspaces/ws-uuid/suspend'] = [200, []];
        $this->routes['POST /api/admin/webspaces/ws-uuid/unsuspend'] = [200, []];
        $this->routes['PATCH /api/admin/webspaces/ws-uuid'] = [200, []];
        $this->routes['DELETE /api/admin/webspaces/ws-uuid'] = [200, []];

        $ext = $this->ext();
        $this->assertTrue($ext->suspendServer($this->service(), $this->webSettings(), []));
        $this->assertTrue($ext->unsuspendServer($this->service(), $this->webSettings(), []));
        $this->assertTrue($ext->upgradeServer($this->service(), $this->webSettings(['disk' => '8192', 'mailbox_limit' => '20']), []));
        $this->assertTrue($ext->terminateServer($this->service(), $this->webSettings(), []));

        $patch = $this->calls('PATCH', '/api/admin/webspaces/ws-uuid')[0]['body'];
        $this->assertSame(8192, $patch['disk']);
        $this->assertSame(20, $patch['mailbox_limit']);
        $this->assertNull($patch['bandwidth_limit_gb']);
    }

    public function test_actions_and_sso_link(): void
    {
        $this->userRoutes(true);
        $this->routes['GET /api/admin/servers/external/paymenter-42'] = [200, ['id' => 55, 'uuid' => 'srv', 'uuidShort' => 'abcd1234', 'status' => 'running', 'suspended' => 0, 'allocation_id' => 100]];
        $this->routes['GET /api/admin/allocations/100'] = [200, ['allocation' => ['ip' => '1.2.3.4', 'ip_alias' => null, 'port' => 25565]]];
        $this->routes['POST /api/admin/users/u-5/sso-token'] = [200, ['token' => 'tok/+=', 'expires_in' => 5]];

        $actions = $this->ext()->getActions($this->service(), $this->gameSettings(), []);
        $this->assertSame('ssoLink', $actions[0]['function']);
        $this->assertSame(['type' => 'text', 'label' => 'Status', 'text' => 'running'], $actions[1]);
        $this->assertSame('1.2.3.4:25565', $actions[2]['text']);

        $url = $this->ext()->ssoLink($this->service(), $this->gameSettings(), []);
        $this->assertSame(self::HOST . '/auth/login?sso_token=tok%2F%2B%3D&redirect=%2Fserver%2Fabcd1234', $url);
        $this->assertSame(['expires_in' => 5], $this->calls('POST', '/api/admin/users/u-5/sso-token')[0]['body']);
    }

    public function test_api_errors_surface_panel_message(): void
    {
        $this->userRoutes(true);
        $this->routes['GET /api/admin/webspaces/external/paymenter-42'] = [404, []];
        $this->routes['PUT /api/admin/webspaces'] = [400, ['message' => 'Web hosting infrastructure is not ready', 'code' => 'HOSTING_NOT_READY']];

        try {
            $this->ext()->createServer($this->service(), $this->webSettings(), ['domain' => 'x.example.com']);
            $this->fail('expected exception');
        } catch (Exception $e) {
            $this->assertStringContainsString('Web hosting infrastructure is not ready', $e->getMessage());
            $this->assertSame('HOSTING_NOT_READY', $e->errorCode);
        }
    }

    public function test_product_config_switches_by_type(): void
    {
        $this->routes['GET /api/admin/vm-nodes'] = [200, ['vm_nodes' => [['id' => 1, 'name' => 'pve']], 'pagination' => ['has_next' => false]]];
        $this->routes['GET /api/admin/vm-nodes/1/templates'] = [200, ['templates' => [['id' => 3, 'name' => 'Debian 12', 'guest_type' => 'qemu']]]];
        $fields = collect($this->ext()->getProductConfig(['product_type' => 'vds', 'vm_node_id' => 1]))->keyBy('name');
        $this->assertSame([1 => 'pve'], $fields['vm_node_id']['options']);
        $this->assertSame([3 => 'Debian 12 (qemu)'], $fields['template_id']['options']);

        $this->routes['GET /api/admin/web-nodes'] = [200, ['web_nodes' => [['id' => 2, 'name' => 'web1']]]];
        $this->routes['GET /api/admin/webplates'] = [200, ['webplates' => [['id' => 4, 'name' => 'PHP 8.4']]]];
        $this->routes['GET /api/admin/hosting-packages'] = [200, ['packages' => [['id' => 6, 'name' => 'Starter']]]];
        $fields = collect($this->ext()->getProductConfig(['product_type' => 'web']))->keyBy('name');
        $this->assertSame(['' => 'None (use the limits below)', 6 => 'Starter'], $fields['hosting_package_id']['options']);

        $this->assertSame('domain', $this->ext()->getCheckoutConfig(null, [], ['product_type' => 'web'])[0]['name']);
        $this->assertSame([], $this->ext()->getCheckoutConfig(null, [], ['product_type' => 'game']));
    }
}
