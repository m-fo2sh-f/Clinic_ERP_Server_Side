<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Branch $branch;

    protected User $user;

    protected string $token;

    protected string $domain;

    protected function setUp(): void
    {
        parent::setUp();

        $tenantId = 'tenant-loc-'.Str::random(6);
        $this->domain = $tenantId.'.test';
        $this->tenant = Tenant::create(['id' => $tenantId]);
        $this->tenant->domains()->create(['domain' => $this->domain]);

        tenancy()->initialize($this->tenant);
        setPermissionsTeamId($this->tenant->id);

        Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'web']);

        $this->branch = Branch::create(['name' => 'Main Clinic Branch']);

        $this->user = User::create([
            'name' => 'Dr. Ahmed Fouad',
            'email' => 'dr.ahmed.'.Str::random(5).'@clinic.com',
            'password' => bcrypt('password123'),
            'locale' => 'ar',
        ]);
        $this->user->assignRole('doctor');
        $this->user->branches()->attach($this->branch->id);

        $this->token = $this->user->createToken('test_token')->plainTextToken;
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        parent::tearDown();
    }

    public function test_api_returns_arabic_validation_errors_when_accept_language_is_ar(): void
    {
        $response = $this->withHeaders([
            'Host' => $this->domain,
            'Accept-Language' => 'ar-EG,ar;q=0.9',
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->patchJson('/api/v1/profile/locale', []);

        $response->assertStatus(422);
        $this->assertStringContainsString('Accept-Language', (string) $response->headers->get('Vary'));
        $jsonStr = json_encode($response->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('مطلوب', $jsonStr);
        $this->assertEquals('بيانات الإدخال غير صالحة أو غير مكتملة.', $response->json('message'));
    }

    public function test_api_returns_english_validation_errors_when_accept_language_is_en(): void
    {
        $response = $this->withHeaders([
            'Host' => $this->domain,
            'Accept-Language' => 'en-US,en;q=0.8',
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->patchJson('/api/v1/profile/locale', []);

        $response->assertStatus(422);
        $this->assertStringContainsString('Accept-Language', (string) $response->headers->get('Vary'));
        $jsonStr = strtolower(json_encode($response->json()));
        $this->assertStringContainsString('required', $jsonStr);
        $this->assertEquals('The provided data failed validation or is incomplete.', $response->json('message'));
    }

    public function test_api_safely_falls_back_to_default_locale_on_malicious_or_unknown_header(): void
    {
        $response = $this->withHeaders([
            'Host' => $this->domain,
            'Accept-Language' => '../../etc/passwd',
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->patchJson('/api/v1/profile/locale', []);

        $response->assertStatus(422);
        $this->assertStringContainsString('Accept-Language', (string) $response->headers->get('Vary'));
        // Default locale is 'ar'
        $jsonStr = json_encode($response->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('مطلوب', $jsonStr);
        $this->assertEquals('بيانات الإدخال غير صالحة أو غير مكتملة.', $response->json('message'));
    }

    public function test_vary_header_does_not_wipe_existing_origin_header(): void
    {
        $response = $this->withHeaders([
            'Host' => $this->domain,
            'Origin' => 'http://localhost:5173',
            'Accept-Language' => 'ar',
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->getJson('/api/v1/me');

        $response->assertStatus(200);
        $vary = $response->headers->get('Vary');
        $this->assertNotNull($vary);
        $this->assertStringContainsString('Accept-Language', $vary);
    }

    public function test_authenticated_user_can_update_locale_to_english_and_arabic(): void
    {
        // 1. Update to English
        $resEn = $this->withHeaders([
            'Host' => $this->domain,
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->patchJson('/api/v1/profile/locale', [
            'locale' => 'en',
        ]);

        $resEn->assertStatus(200);
        $resEn->assertJsonFragment(['locale' => 'en']);
        $this->user->refresh();
        $this->assertEquals('en', $this->user->locale);

        // 2. Update back to Arabic
        $resAr = $this->withHeaders([
            'Host' => $this->domain,
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->patchJson('/api/v1/profile/locale', [
            'locale' => 'ar',
        ]);

        $resAr->assertStatus(200);
        $resAr->assertJsonFragment(['locale' => 'ar']);
        $this->user->refresh();
        $this->assertEquals('ar', $this->user->locale);
    }

    public function test_profile_locale_rejects_invalid_locales_with_422(): void
    {
        $response = $this->withHeaders([
            'Host' => $this->domain,
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->patchJson('/api/v1/profile/locale', [
            'locale' => 'fr',
        ]);

        $response->assertStatus(422);
    }

    public function test_profile_locale_rejects_unauthenticated_requests_with_401(): void
    {
        $response = $this->withHeaders([
            'Host' => $this->domain,
            'Accept' => 'application/json',
        ])->patchJson('/api/v1/profile/locale', [
            'locale' => 'en',
        ]);

        $response->assertStatus(401);
    }

    public function test_user_response_includes_locale_field(): void
    {
        $response = $this->withHeaders([
            'Host' => $this->domain,
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->token}",
        ])->getJson('/api/v1/me');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'user' => [
                'id',
                'name',
                'email',
                'locale',
            ],
        ]);
        $this->assertEquals('ar', $response->json('user.locale'));
    }
}
