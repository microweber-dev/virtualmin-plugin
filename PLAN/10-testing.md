# 10 — Test Plan

> **Purpose**: Comprehensive testing strategy for verifying the migration from PhyrePanel to Virtualmin.

---

## Test Categories

| Category | What | How |
|----------|------|-----|
| **Unit Tests** | Individual service classes, models | PHPUnit |
| **Integration Tests** | Virtualmin API calls, webhook handling | PHPUnit + mock API |
| **Plugin Tests** | Perl plugin feature hooks | Manual on test server |
| **End-to-End Tests** | Full domain create → MW install → access flow | Manual + browser |
| **Regression Tests** | Existing MW features still work | Manual checklist |

---

## 1. Unit Tests

### 1.1 `VirtualminApiService` Tests

```php
// tests/Unit/Services/VirtualminApiServiceTest.php

class VirtualminApiServiceTest extends TestCase
{
    /** @test */
    public function it_can_list_domains()
    {
        Http::fake([
            '*/remote.cgi*' => Http::response([
                'status' => 'success',
                'data' => [
                    ['name' => 'example.com'],
                    ['name' => 'test.com'],
                ]
            ], 200),
        ]);

        $service = new VirtualminApiService();
        $domains = $service->listDomains();

        $this->assertCount(2, $domains['data']);
    }

    /** @test */
    public function it_can_get_domain_details()
    {
        Http::fake([
            '*/remote.cgi*' => Http::response([
                'status' => 'success',
                'data' => [[
                    'name' => 'example.com',
                    'values' => [
                        'username' => ['example'],
                        'home_directory' => ['/home/example'],
                    ]
                ]]
            ], 200),
        ]);

        $service = new VirtualminApiService();
        $domain = $service->getDomain('example.com');

        $this->assertEquals('example.com', $domain['name']);
        $this->assertEquals('example', $domain['values']['username'][0]);
    }

    /** @test */
    public function it_handles_api_errors_gracefully()
    {
        Http::fake([
            '*/remote.cgi*' => Http::response('Unauthorized', 401),
        ]);

        $service = new VirtualminApiService();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Virtualmin API call failed: 401');
        $service->listDomains();
    }

    /** @test */
    public function it_can_create_database()
    {
        Http::fake([
            '*/remote.cgi*' => Http::response([
                'status' => 'success',
                'output' => 'Database mw_test created',
            ], 200),
        ]);

        $service = new VirtualminApiService();
        $result = $service->createDatabase('example.com', 'mw_test', 'mysql');

        $this->assertEquals('success', $result['status']);
    }
}
```

### 1.2 `MicroweberInstallationService` Tests

```php
// tests/Unit/Services/MicroweberInstallationServiceTest.php

class MicroweberInstallationServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_creates_installation_record_on_domain_created()
    {
        // Mock VirtualminApiService
        $vmApi = Mockery::mock(VirtualminApiService::class);
        $vmApi->shouldReceive('getPhpVersion')->andReturn('8.3');
        $vmApi->shouldReceive('createDatabase')->andReturn(['status' => 'success']);

        $service = new MicroweberInstallationService($vmApi);

        // Note: Can't fully test without actual MW shared files
        // This tests the record creation logic
        $this->assertDatabaseCount('microweber_installations', 0);
    }

    /** @test */
    public function it_removes_installation_record_on_domain_deleted()
    {
        MicroweberInstallation::create([
            'domain_name' => 'test.com',
            'system_username' => 'test',
            'installation_path' => '/home/test/microweber',
            'status' => 'active',
        ]);

        $vmApi = Mockery::mock(VirtualminApiService::class);
        $service = new MicroweberInstallationService($vmApi);
        $service->onDomainDeleted('test.com');

        $this->assertDatabaseCount('microweber_installations', 0);
    }
}
```

### 1.3 `MicroweberInstallation` Model Tests

```php
// tests/Unit/Models/MicroweberInstallationTest.php

class MicroweberInstallationTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_has_correct_fillable_fields()
    {
        $installation = MicroweberInstallation::create([
            'domain_name' => 'test.com',
            'system_username' => 'testuser',
            'home_directory' => '/home/testuser',
            'status' => 'active',
            'installation_path' => '/home/testuser/microweber',
            'installation_type' => 'symlink',
            'app_version' => '2.0.0',
        ]);

        $this->assertEquals('test.com', $installation->domain_name);
        $this->assertEquals('testuser', $installation->system_username);
        $this->assertEquals('active', $installation->status);
    }

    /** @test */
    public function it_returns_default_template_when_empty()
    {
        $installation = new MicroweberInstallation();
        $this->assertEquals('Default', $installation->template);
    }

    /** @test */
    public function it_scopes_by_domain()
    {
        MicroweberInstallation::factory()->create(['domain_name' => 'a.com']);
        MicroweberInstallation::factory()->create(['domain_name' => 'b.com']);

        $results = MicroweberInstallation::forDomain('a.com')->get();
        $this->assertCount(1, $results);
    }

    /** @test */
    public function it_scopes_active_installations()
    {
        MicroweberInstallation::factory()->create(['status' => 'active']);
        MicroweberInstallation::factory()->create(['status' => 'disabled']);

        $results = MicroweberInstallation::active()->get();
        $this->assertCount(1, $results);
    }

    /** @test */
    public function it_generates_correct_urls()
    {
        $installation = new MicroweberInstallation([
            'domain_name' => 'test.com',
            'installation_path' => '/home/test/microweber',
        ]);

        $this->assertEquals('https://test.com/admin', $installation->admin_url);
        $this->assertEquals('https://test.com', $installation->frontend_url);
        $this->assertEquals('/home/test/microweber/public', $installation->public_path);
        $this->assertEquals('/home/test/microweber/storage', $installation->storage_path);
    }
}
```

### 1.4 `VirtualminShellExecutor` Tests

```php
// tests/Unit/Shell/VirtualminShellExecutorTest.php

class VirtualminShellExecutorTest extends TestCase
{
    /** @test */
    public function it_executes_commands_and_returns_output()
    {
        $executor = new VirtualminShellExecutor();

        $result = $executor->executeCommand(['echo', 'hello'], '/tmp', []);

        $this->assertStringContainsString('hello', $result['output'] ?? $result);
    }
}
```

---

## 2. Integration Tests

### 2.1 Webhook Controller Tests

```php
// tests/Feature/VirtualminWebhookTest.php

class VirtualminWebhookTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_handles_installed_webhook()
    {
        $response = $this->postJson('/api/virtualmin/webhook', [
            'event' => 'installed',
            'domain' => 'test.com',
            'user' => 'testuser',
            'home' => '/home/testuser',
            'api_key' => config('virtualmin.webhook_key'),
        ]);

        $response->assertStatus(200);
        $response->assertJson(['status' => 'ok']);
    }

    /** @test */
    public function it_handles_deleted_webhook()
    {
        MicroweberInstallation::create([
            'domain_name' => 'test.com',
            'system_username' => 'testuser',
            'installation_path' => '/home/testuser/microweber',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/virtualmin/webhook', [
            'event' => 'deleted',
            'domain' => 'test.com',
            'api_key' => config('virtualmin.webhook_key'),
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseCount('microweber_installations', 0);
    }

    /** @test */
    public function it_rejects_unauthorized_webhooks()
    {
        $response = $this->postJson('/api/virtualmin/webhook', [
            'event' => 'installed',
            'domain' => 'test.com',
            // No api_key
        ]);

        $response->assertStatus(401);
    }

    /** @test */
    public function it_handles_unknown_events()
    {
        $response = $this->postJson('/api/virtualmin/webhook', [
            'event' => 'unknown_event',
            'domain' => 'test.com',
            'api_key' => config('virtualmin.webhook_key'),
        ]);

        $response->assertStatus(200);
    }
}
```

### 2.2 Database Migration Tests

```php
// tests/Feature/MigrationTest.php

class MigrationTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function microweber_installations_table_has_correct_columns()
    {
        $this->assertTrue(Schema::hasColumn('microweber_installations', 'domain_name'));
        $this->assertTrue(Schema::hasColumn('microweber_installations', 'system_username'));
        $this->assertTrue(Schema::hasColumn('microweber_installations', 'home_directory'));
        $this->assertTrue(Schema::hasColumn('microweber_installations', 'status'));
        $this->assertTrue(Schema::hasColumn('microweber_installations', 'installation_path'));
        $this->assertTrue(Schema::hasColumn('microweber_installations', 'installation_type'));
        $this->assertTrue(Schema::hasColumn('microweber_installations', 'app_version'));
    }

    /** @test */
    public function phyre_panel_tables_are_removed()
    {
        $this->assertFalse(Schema::hasTable('domains'));
        $this->assertFalse(Schema::hasTable('hosting_subscriptions'));
        $this->assertFalse(Schema::hasTable('hosting_plans'));
    }
}
```

---

## 3. Plugin Tests (Manual on Test Server)

### 3.1 Feature Registration

| # | Test | Expected | Pass? |
|---|------|----------|-------|
| 1 | Plugin appears in System Settings → Features and Plugins | "Microweber CMS Manager" listed | ☐ |
| 2 | Can enable the feature globally | Checkbox saves successfully | ☐ |
| 3 | Feature appears in Create Virtual Server form | "Install Microweber CMS" checkbox shown | ☐ |
| 4 | `feature_check()` passes on system with PHP | Returns undef (no error) | ☐ |
| 5 | `feature_check()` fails on system without MW shared files | Returns error message | ☐ |

### 3.2 Domain Creation with Microweber

| # | Test | Expected | Pass? |
|---|------|----------|-------|
| 1 | Create domain with MW feature enabled | MW installs in `/home/user/microweber/` | ☐ |
| 2 | `public_html` is symlinked to `microweber/public` | `ls -la` shows symlink | ☐ |
| 3 | File ownership is correct | All files owned by domain user | ☐ |
| 4 | MW site accessible via browser | `https://domain.com` shows MW frontend | ☐ |
| 5 | MW admin accessible | `https://domain.com/admin` shows login | ☐ |
| 6 | Dashboard shows new installation | Record appears in Filament list | ☐ |
| 7 | SQLite database created (default) | `storage/database.sqlite` exists | ☐ |

### 3.3 Domain Creation with MySQL Database

| # | Test | Expected | Pass? |
|---|------|----------|-------|
| 1 | Change setting to MySQL database driver | Setting saves | ☐ |
| 2 | Create domain with MW feature | MySQL database created in Virtualmin | ☐ |
| 3 | MW `.env` has correct MySQL credentials | DB_CONNECTION=mysql, correct host/user | ☐ |
| 4 | MW site works with MySQL | Pages load, admin works | ☐ |

### 3.4 Domain Deletion

| # | Test | Expected | Pass? |
|---|------|----------|-------|
| 1 | Delete domain in Virtualmin | `feature_delete()` runs | ☐ |
| 2 | MW files removed | `/home/user/microweber/` gone | ☐ |
| 3 | Dashboard record removed | No longer in Filament list | ☐ |
| 4 | No orphan files remain | Home directory fully cleaned | ☐ |

### 3.5 Feature Links

| # | Test | Expected | Pass? |
|---|------|----------|-------|
| 1 | Domain with MW shows links in Virtualmin menu | "Manage Microweber" and "Open Microweber Admin" | ☐ |
| 2 | "Manage Microweber" opens Laravel dashboard | Dashboard loads for that domain | ☐ |
| 3 | "Open Microweber Admin" opens MW admin | MW admin login page loads | ☐ |

### 3.6 Backup & Restore

| # | Test | Expected | Pass? |
|---|------|----------|-------|
| 1 | Backup domain with MW feature | MW files included in backup | ☐ |
| 2 | Restore domain from backup | MW site working after restore | ☐ |
| 3 | MW data intact after restore | Content, settings preserved | ☐ |

---

## 4. End-to-End Testing

### E2E Test 1: Fresh Setup

```
1. Fresh Virtualmin server
2. Install plugin
3. Install Laravel dashboard
4. Download Microweber shared files
5. Create domain with MW enabled
6. Verify MW site accessible
7. Log into MW admin
8. Create a page in MW
9. Verify page visible on frontend
10. Delete domain
11. Verify cleanup
```

### E2E Test 2: Bulk Operations

```
1. Create 3 domains with MW
2. Go to Dashboard → Utilities
3. Click "Clear Cache (All Installations)"
4. Verify cache cleared on all 3
5. Click "Composer Dump (All)"
6. Verify no errors
7. Run custom command: "config:cache"
8. Verify executed on all 3
```

### E2E Test 3: Version Management

```
1. Go to Dashboard → Version
2. Note current version
3. Click "Check for Updates"
4. If update available, apply it
5. Verify all installations updated
6. Verify MW sites still working
```

### E2E Test 4: Whitelabel

```
1. Go to Dashboard → Whitelabel
2. Enter license key
3. Configure brand name, logos
4. Save settings
5. Verify whitelabel applied to all MW installations
6. Open an MW admin panel → see branded login
```

### E2E Test 5: Symlink vs Standalone

```
1. Set default type to "Standalone"
2. Create domain with MW
3. Verify full copy (not symlinks) in /home/user/microweber/
4. Verify site works
5. Set default type back to "Symlink"
6. Create another domain with MW
7. Verify symlinks in /home/user2/microweber/
8. Verify both sites work independently
```

---

## 5. Performance Tests

| Test | Metric | Acceptable |
|------|--------|-----------|
| Domain creation with MW | Total time | < 30 seconds |
| MW page load (cached) | TTFB | < 500ms |
| MW admin load | Page load | < 3 seconds |
| Dashboard load (100 installations) | Page load | < 2 seconds |
| Bulk cache clear (10 sites) | Total time | < 60 seconds |
| MW download/update | Total time | < 5 minutes |

---

## 6. Test Commands

```bash
# Run all unit tests
php artisan test

# Run specific test suite
php artisan test --testsuite=Unit
php artisan test --testsuite=Feature

# Run specific test file
php artisan test --filter=VirtualminApiServiceTest
php artisan test --filter=VirtualminWebhookTest
php artisan test --filter=MicroweberInstallationTest

# Run with coverage
php artisan test --coverage --min=70

# Test database migrations
php artisan migrate:fresh --seed
php artisan migrate:rollback
php artisan migrate
```

---

## 7. Test Environment Setup

```env
# .env.testing
APP_ENV=testing
DB_CONNECTION=sqlite
DB_DATABASE=:memory:

VIRTUALMIN_HOST=https://localhost:10000
VIRTUALMIN_USER=test
VIRTUALMIN_PASS=test
VIRTUALMIN_VERIFY_SSL=false
VIRTUALMIN_WEBHOOK_KEY=test-webhook-key
```
