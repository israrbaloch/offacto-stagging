<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\Language;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CompanySettingsCredentialSerializationTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_settings_inertia_props_exclude_encrypted_credentials(): void
    {
        [$user, $company] = $this->workspace();
        $this->seedCredentials($company);

        $response = $this->actingAs($user)->get('/company/settings?section=integrations');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Company/Settings/Index')
            ->has('companySettings')
            ->missing('companySettings.mollie_test_key')
            ->missing('companySettings.mollie_live_key')
            ->missing('companySettings.postbode_test_token')
            ->missing('companySettings.peppol_test_token')
            ->missing('companySettings.whatsapp_api_access_token')
            ->missing('companySettings.creditsafe_live_api_key')
            ->where('integrations.mollie_test_key_set', true)
            ->where('integrations.postbode_test_token_set', true)
            ->where('integrations.peppol_test_token_set', true)
            ->where('integrations.whatsapp_api_access_token_set', true)
            ->where('integrations.creditsafe_live_api_key_set', true)
        );
    }

    public function test_company_settings_json_response_excludes_encrypted_credentials(): void
    {
        [$user, $company] = $this->workspace();
        $this->seedCredentials($company);

        $response = $this->actingAs($user)
            ->withHeader('Accept', 'application/json')
            ->patch('/company/settings/branding', [
                'invoice_template' => 'modern',
                'document_font' => 'inter',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.invoice_template', 'modern')
            ->assertJsonMissingPath('data.mollie_test_key')
            ->assertJsonMissingPath('data.mollie_live_key')
            ->assertJsonMissingPath('data.postbode_test_token')
            ->assertJsonMissingPath('data.peppol_test_token')
            ->assertJsonMissingPath('data.whatsapp_api_access_token')
            ->assertJsonMissingPath('data.creditsafe_live_api_key');
    }

    public function test_company_setting_model_serialization_hides_encrypted_credentials(): void
    {
        [$user, $company] = $this->workspace();
        $settings = $this->seedCredentials($company);

        $serialized = $settings->toArray();

        $this->assertArrayNotHasKey('mollie_test_key', $serialized);
        $this->assertArrayNotHasKey('postbode_test_token', $serialized);
        $this->assertArrayNotHasKey('peppol_test_token', $serialized);
        $this->assertArrayNotHasKey('whatsapp_api_access_token', $serialized);
        $this->assertArrayNotHasKey('creditsafe_live_api_key', $serialized);
    }

    public function test_blank_integration_secrets_retain_existing_credentials_and_new_values_still_update(): void
    {
        [$user, $company] = $this->workspace();
        $settings = $this->seedCredentials($company);
        $original = $settings->mollie_test_key;

        $this->actingAs($user)->patch('/company/settings/integrations', [
            'integrations_mode' => 'test',
            'postbode_api_version' => 'v2',
            'mollie_test_key' => '',
            'mollie_live_key' => '',
            'postbode_test_token' => '',
            'postbode_live_token' => '',
            'peppol_test_token' => '',
            'peppol_live_token' => '',
            'whatsapp_api_access_token' => '',
            'creditsafe_test_api_key' => '',
            'creditsafe_live_api_key' => '',
        ])->assertRedirect();

        $settings->refresh();
        $this->assertSame($original, $settings->mollie_test_key);

        $this->actingAs($user)->patch('/company/settings/integrations', [
            'integrations_mode' => 'test',
            'postbode_api_version' => 'v2',
            'mollie_test_key' => 'replacement-test-credential',
        ])->assertRedirect();

        $settings->refresh();
        $this->assertSame('replacement-test-credential', $settings->mollie_test_key);
        $raw = DB::table('company_settings')->where('id', $settings->id)->value('mollie_test_key');
        $this->assertNotSame('replacement-test-credential', $raw);
    }

    private function seedCredentials(Company $company): CompanySetting
    {
        $company->ensureDefaults();
        $settings = $company->fresh()->companySetting;
        $settings->update([
            'mollie_test_key' => 'test-credential-value',
            'mollie_live_key' => 'live-credential-value',
            'postbode_test_token' => 'postbode-test-value',
            'peppol_test_token' => 'peppol-test-value',
            'whatsapp_api_access_token' => 'whatsapp-access-value',
            'creditsafe_live_api_key' => 'creditsafe-live-value',
        ]);

        return $settings->refresh();
    }

    /** @return array{0: User, 1: Company} */
    private function workspace(): array
    {
        Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $company = Company::create([
            'user_id' => $user->id,
            'first_name' => 'Test',
            'surname' => 'Owner',
            'language' => Language::query()->value('id'),
            'email' => 'owner@example.test',
            'phone' => '+32000000000',
            'vat_number' => 'BE0123456749',
            'company_name' => 'Test Company',
            'street' => 'Main Street',
            'house' => '1',
            'postal_code' => '1000',
            'city' => 'Brussels',
            'is_active' => true,
        ]);
        $company->ensureDefaults();
        $user->setActiveCompanyId($company->id);

        return [$user, $company->fresh()];
    }
}
