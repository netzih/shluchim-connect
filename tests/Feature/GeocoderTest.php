<?php

namespace Tests\Feature;

use App\Filament\Pages\Tenancy\EditOrganization;
use App\Models\Organization;
use App\Models\User;
use App\Services\Geocoder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class GeocoderTest extends TestCase
{
    use RefreshDatabase;

    private function fakeResults(): void
    {
        Http::fake(['geocoding-api.open-meteo.com/*' => Http::response(['results' => [
            ['name' => 'Richmond', 'admin1' => 'Virginia', 'country' => 'United States', 'country_code' => 'US', 'latitude' => 37.55376, 'longitude' => -77.46026, 'timezone' => 'America/New_York'],
            ['name' => 'Richmond', 'admin1' => 'California', 'country' => 'United States', 'country_code' => 'US', 'latitude' => 37.93576, 'longitude' => -122.34775, 'timezone' => 'America/Los_Angeles'],
        ]])]);
    }

    public function test_city_and_state_abbreviation_picks_the_right_city(): void
    {
        $this->fakeResults();

        $place = app(Geocoder::class)->lookup('Richmond, CA');

        $this->assertSame('Richmond, California, US', $place['label']);
        $this->assertSame('America/Los_Angeles', $place['timezone']);
        $this->assertFalse($place['in_israel']);
    }

    public function test_zip_codes_search_within_the_us(): void
    {
        $this->fakeResults();

        app(Geocoder::class)->lookup('94804');

        Http::assertSent(fn (Request $request): bool => $request['name'] === '94804' && $request['countryCode'] === 'US');
    }

    public function test_no_match_returns_null(): void
    {
        Http::fake(['geocoding-api.open-meteo.com/*' => Http::response(['generationtime_ms' => 0.1])]);

        $this->assertNull(app(Geocoder::class)->lookup('Nowhereville, ZZ'));
    }

    public function test_settings_lookup_fills_in_the_location(): void
    {
        $this->fakeResults();
        $organization = Organization::factory()->create(['timezone' => 'UTC', 'latitude' => null, 'longitude' => null]);
        $owner = User::factory()->create();
        $organization->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($organization);
        Filament::bootCurrentPanel();

        Livewire::test(EditOrganization::class)
            ->set('data.location_lookup', 'Richmond, CA')
            ->callAction(TestAction::make('lookUpLocation')->schemaComponent('location_lookup'))
            ->assertSet('data.timezone', 'America/Los_Angeles')
            ->call('save')
            ->assertHasNoErrors();

        $organization->refresh();
        $this->assertSame('Richmond, California, US', $organization->location_name);
        $this->assertEqualsWithDelta(37.93576, $organization->latitude, 0.0001);
        $this->assertSame('America/Los_Angeles', $organization->timezone);
    }
}
