<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Buyer;
use App\Models\Loading;
use App\Models\Mill;
use App\Models\RiceVariety;
use App\Models\Sample;
use App\Models\SampleDispatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClearTestDataTest extends TestCase
{
    use RefreshDatabase;

    private function seedRecords(): array
    {
        $admin = User::factory()->admin()->create(['email' => 'owner@example.com']);
        $employee = User::factory()->employee()->create(['email' => 'staff@example.com']);
        $variety = RiceVariety::factory()->create(['name' => '1121']);
        $dispatch = SampleDispatch::factory()->confirmed()->create();
        Loading::factory()->create(['sample_dispatch_id' => $dispatch->id]);
        Sample::factory()->count(3)->create(['rice_variety_id' => $variety->id]);
        DB::table('reference_sequences')->insert(['key' => 'sample', 'value' => 400]);

        return [$admin, $employee, $variety];
    }

    public function test_cancelled_unless_clear_is_typed(): void
    {
        $this->seedRecords();

        $this->artisan('app:clear-test-data')->expectsQuestion('Type CLEAR to delete all of this (anything else cancels)', 'yes')
            ->expectsOutput('Cancelled. Nothing was changed.')->assertSuccessful();

        $this->assertSame(4, Sample::count());
        $this->assertSame(2, User::count());
    }

    public function test_everything_is_removed_except_admins_and_varieties_and_numbering_restarts_at_285(): void
    {
        [$admin, $employee, $variety] = $this->seedRecords();

        $this->artisan('app:clear-test-data')
            ->expectsOutputToContain('staff@example.com')
            ->expectsQuestion('Type CLEAR to delete all of this (anything else cancels)', 'CLEAR')
            ->expectsOutputToContain('Next sample number: SMP-0285')
            ->assertSuccessful();

        foreach ([Sample::class, SampleDispatch::class, Loading::class, Mill::class, Buyer::class, Activity::class] as $model) {
            $this->assertSame(0, $model::count(), $model);
        }
        $this->assertSame([$admin->id], User::pluck('id')->all());
        $this->assertSame([$variety->id], RiceVariety::where('name', '1121')->pluck('id')->all());
        $this->assertGreaterThan(0, RiceVariety::count());

        // The next sample really gets SMP-0285.
        $mill = Mill::factory()->create();
        $this->actingAs($admin)->post(route('samples.store'), ['samples' => [[
            'mill_id' => $mill->id, 'rice_variety_id' => $variety->id, 'collection_date' => now()->toDateString(),
        ]]])->assertSessionHasNoErrors();
        $this->assertSame('SMP-0285', Sample::firstOrFail()->sample_number);
    }

    public function test_other_users_can_be_kept(): void
    {
        $this->seedRecords();

        $this->artisan('app:clear-test-data', ['--keep-users' => true])
            ->expectsQuestion('Type CLEAR to delete all of this (anything else cancels)', 'CLEAR')->assertSuccessful();

        $this->assertSame(2, User::count());
        $this->assertSame(0, Sample::count());
    }
}
