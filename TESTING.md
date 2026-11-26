# Testing

## Unit tests (no panel needed)

These run with HTTP mocked through `Http::fake`. There are 14 tests covering:
- create, suspend, unsuspend, upgrade and terminate for game servers, VDS and web hosting;
- finding or creating the panel user;
- idempotency;
- a VDS that is still being created;
- API errors, SSO and Test connection.

In a Paymenter checkout with dev dependencies and a test database:

```bash
cp -r extensions/Servers/FeatherPanel <paymenter>/extensions/Servers/
cp -r tests/Feature/FeatherPanel <paymenter>/tests/Feature/
cd <paymenter> && composer dump-autoload && php vendor/bin/phpunit tests/Feature/FeatherPanel
```

## End-to-end (real FeatherPanel)

`tests/E2E/FeatherPanelE2ETest.php` drives Paymenter's real code paths for each product type. In order:
1. checkout and cart;
2. paying the invoice, which creates the service;
3. the overdue cron, which suspends it;
4. a renewal payment, which unsuspends it;
5. an upgrade invoice, which upgrades it;
6. an immediate cancellation, which terminates it.

After every step it checks the result through the FeatherPanel admin API.

> **Use a throwaway Paymenter install.** The test works on the configured database and does not roll back. On start it also cancels every active service so the suspend cron only touches its own services.

`mocks/mock-nodes.mjs` stands in for Wings, Proxmox and Quilld, so you don't need real nodes:

```bash
node mocks/mock-nodes.mjs 47211 47212 47213 ./mocks.log   # wings, proxmox, quilld
```

In the panel, set up the following:
- **Game:** a node pointing at the Wings mock, plus a location, a realm, a spell and a few allocations.
- **VDS:** a VM node pointing at the Proxmox mock (template vmid 9000), a template and some IPs. You also need the panel's async runner.
- **Web:** a web node pointing at the Quilld mock, a webplate and a hosting package.

Then, in the Paymenter root:

```bash
cp tests/E2E/FeatherPanelE2ETest.php <paymenter>/tests/E2E/ && cp phpunit.e2e.xml <paymenter>/
cd <paymenter>
FP_URL=http://127.0.0.1:8000 FP_KEY_FILE=/path/to/api-key.txt \
FP_GAME='{"location_ids":[1],"realm_id":1,"spell_id":1}' \
FP_VDS='{"vm_node_id":1,"template_id":1}' \
FP_WEB='{"web_node_id":1,"webplate_id":1}' FP_WEB_PACKAGE=1 \
php vendor/bin/phpunit -c phpunit.e2e.xml
```

Last result against FeatherPanel `develop` (v1.5.6), Paymenter v1.5.9: `OK (3 tests, 53 assertions)`.
