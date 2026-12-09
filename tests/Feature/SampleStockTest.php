<?php

namespace Tests\Feature;

use App\Models\Buyer;
use App\Models\Mill;
use App\Models\RiceVariety;
use App\Models\Sample;
use App\Models\SampleDispatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Available quantity of a sample, and active / inactive samples. */
class SampleStockTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->employee()->create();
    }

    private function confirmedOrder(Sample $sample, float $maund): SampleDispatch
    {
        return SampleDispatch::factory()->confirmed()->create([
            'sample_id' => $sample->id, 'dispatch_date' => now()->subDays(2), 'confirmation_date' => now()->subDay(),
            'confirmed_quantity' => $maund, 'confirmed_quantity_unit' => 'maund', 'packing_type' => '40 kg',
        ]);
    }

    private function load(SampleDispatch $dispatch, float $maund, string $truck = 'TLE-1')
    {
        return $this->actingAs($this->user)->post(route('loadings.store', $dispatch), [
            'truck_number' => $truck, 'loading_date' => now()->toDateString(), 'quantity' => $maund, 'packing_type' => '40 kg',
        ]);
    }

    public function test_a_sample_is_saved_with_its_available_quantity_and_a_future_date(): void
    {
        $mill = Mill::factory()->create();
        $variety = RiceVariety::factory()->create();

        $this->actingAs($this->user)->post(route('samples.store'), ['samples' => [[
            'mill_id' => $mill->id, 'rice_variety_id' => $variety->id, 'collection_date' => now()->addWeek()->toDateString(),
            'lot_quantity' => 2000, 'lot_unit' => 'bag', 'lot_bag_kg' => 40,
        ]]])->assertSessionHasNoErrors();

        $sample = Sample::firstOrFail();
        $this->assertSame(now()->addWeek()->toDateString(), $sample->collection_date->toDateString());
        $this->assertSame('2,000 bags × 40 kg', $sample->lotLabel());
        $this->assertSame(2000.0, $sample->lotMaund());
        $this->assertTrue($sample->is_active);

        $this->get(route('samples.show', $sample))->assertOk()->assertSee('Offered by the mill')->assertSee('Make inactive');
    }

    public function test_bags_need_a_bag_size_and_an_empty_quantity_saves_nothing_extra(): void
    {
        $mill = Mill::factory()->create();
        $variety = RiceVariety::factory()->create();
        $row = ['mill_id' => $mill->id, 'rice_variety_id' => $variety->id, 'collection_date' => now()->toDateString()];

        $this->actingAs($this->user)->post(route('samples.store'), ['samples' => [[...$row, 'lot_quantity' => 100, 'lot_unit' => 'bag']]])
            ->assertSessionHasErrors(['samples.0.lot_bag_kg' => 'Choose the bag size.']);

        $this->post(route('samples.store'), ['samples' => [[...$row, 'lot_quantity' => '', 'lot_unit' => 'bag', 'lot_bag_kg' => 40]]])->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], array_values(Sample::firstOrFail()->only(['lot_quantity', 'lot_unit', 'lot_bag_kg'])));
    }

    public function test_a_sample_becomes_inactive_when_its_whole_quantity_is_loaded(): void
    {
        $sample = Sample::factory()->create(['collection_date' => now()->subDays(5), 'lot_quantity' => 2000, 'lot_unit' => 'bag', 'lot_bag_kg' => 40]);
        $order = $this->confirmedOrder($sample, 1000); // sold 1000 of 2000 maund

        $this->load($order, 1000)->assertSessionHasNoErrors();
        $this->assertTrue($sample->fresh()->is_active); // half loaded: still active

        $second = $this->confirmedOrder($sample, 1000);
        $this->load($second, 600, 'TLE-2');
        $this->assertTrue($sample->fresh()->is_active);
        $this->load($second, 400, 'TLE-3');

        $sample->refresh();
        $this->assertFalse($sample->is_active);
        $this->assertSame('sold_out', $sample->deactivated_reason);
        $this->assertDatabaseHas('activities', ['subject_type' => 'sample', 'subject_id' => $sample->id, 'event' => 'deactivated']);

        // Still in the register, but not offered for dispatch.
        $this->get(route('samples.index'))->assertSee($sample->sample_number)->assertSee('Inactive · fully loaded');
        $this->getJson(route('lookup.samples', ['q' => $sample->sample_number]))->assertJsonCount(0, 'data');

        // A truck removed: not fully loaded any more, so active again.
        $admin = User::factory()->admin()->create();
        $truck = $second->loadings()->latest('id')->first();
        $truck->forceFill(['status' => 'pending'])->save();
        $this->actingAs($admin)->delete(route('loadings.destroy', $truck));
        $this->assertTrue($sample->fresh()->is_active);
    }

    public function test_samples_without_a_quantity_never_switch_off_by_themselves(): void
    {
        $sample = Sample::factory()->create(['collection_date' => now()->subDays(5)]);
        $this->load($this->confirmedOrder($sample, 500), 500)->assertSessionHasNoErrors();

        $this->assertTrue($sample->fresh()->is_active);
    }

    public function test_a_sample_can_be_switched_off_and_on_by_hand_and_inactive_samples_cannot_be_dispatched(): void
    {
        $sample = Sample::factory()->create(['collection_date' => now()->subDay()]);
        $buyer = Buyer::factory()->create();

        $this->actingAs($this->user)->patch(route('samples.active', $sample), ['active' => 0])->assertSessionHas('success');
        $sample->refresh();
        $this->assertFalse($sample->is_active);
        $this->assertSame('manual', $sample->deactivated_reason);
        $this->get(route('samples.show', $sample))->assertSee('Make active')->assertDontSee(route('dispatches.create', ['sample_ids' => [$sample->id]]), false);

        $this->post(route('dispatches.store'), ['dispatches' => [[
            'sample_ids' => [$sample->id], 'buyer_id' => $buyer->id, 'dispatch_date' => now()->toDateString(),
        ]]])->assertSessionHasErrors('dispatches.0.sample_ids');
        $this->assertSame(0, SampleDispatch::count());

        $this->get(route('samples.index', ['active' => 'no']))->assertSee($sample->sample_number);
        $this->get(route('samples.index', ['active' => 'yes']))->assertDontSee($sample->sample_number);

        $this->patch(route('samples.active', $sample), ['active' => 1]);
        $this->assertTrue($sample->fresh()->is_active);
        $this->post(route('dispatches.store'), ['dispatches' => [[
            'sample_ids' => [$sample->id], 'buyer_id' => $buyer->id, 'dispatch_date' => now()->addDays(2)->toDateString(), // future date allowed
        ]]])->assertSessionHasNoErrors();
        $this->assertSame(1, SampleDispatch::count());
    }

    public function test_the_offline_app_receives_the_active_flag_and_quantity(): void
    {
        $sample = Sample::factory()->create(['collection_date' => now(), 'lot_quantity' => 500, 'lot_unit' => 'maund', 'is_active' => false, 'deactivated_reason' => 'manual']);

        $record = collect($this->actingAs($this->user)->getJson(route('sync.snapshot'))->json('samples'))->firstWhere('uuid', $sample->uuid);

        $this->assertFalse($record['is_active']);
        $this->assertSame(500, (int) $record['lot_quantity']);
        $this->assertSame('maund', $record['lot_unit']);
    }

    public function test_a_dispatch_dated_tomorrow_can_be_confirmed_or_rejected_from_the_popup(): void
    {
        [$a, $b] = SampleDispatch::factory()->count(2)->create(['dispatch_date' => now()->addDay()]);
        $popup = fn (SampleDispatch $d, array $answer) => $this->actingAs($this->user)
            ->from(route('dispatches.show', $d))
            ->put(route('dispatches.respond.update', $d), $answer + [
                'respond_dispatch_id' => $d->id,
                'rejection_date' => now()->toDateString(), // the hidden field the popup always sends
            ]);

        $popup($a, ['status' => 'confirmed', 'confirmed_quantity' => 5, 'rate' => 15000, 'packing_type' => '20 kg', 'confirmation_date' => now()->addDay()->toDateString()])
            ->assertSessionHasNoErrors();
        $this->assertTrue($a->fresh()->isConfirmed());

        $popup($b, ['status' => 'rejected'])->assertSessionHasNoErrors();
        $this->assertSame(now()->addDay()->toDateString(), $b->fresh()->rejection_date->toDateString());
    }

    public function test_a_form_error_toast_says_what_is_wrong_and_the_table_shows_active_or_inactive(): void
    {
        $dispatch = SampleDispatch::factory()->create(['dispatch_date' => now()]);
        $this->actingAs($this->user)->from(route('dispatches.show', $dispatch))
            ->put(route('dispatches.respond.update', $dispatch), ['status' => 'confirmed', 'confirmed_quantity' => 5, 'rate' => 100, 'packing_type' => '20 kg', 'confirmation_date' => now()->subDays(3)->toDateString()]);
        $this->get(route('dispatches.show', $dispatch))->assertSee('The confirmation date cannot be before the dispatch date.')->assertDontSee('Please check the highlighted field.');

        Sample::factory()->create(['collection_date' => now()]);
        Sample::factory()->create(['collection_date' => now(), 'is_active' => false, 'deactivated_reason' => 'manual']);
        $this->get(route('samples.index'))->assertSee('<th>Status</th>', false)->assertSee('>Active</span>', false)->assertSee('>Inactive</span>', false);
    }

    public function test_saving_any_form_goes_back_to_its_list(): void
    {
        $mill = Mill::factory()->create();
        $variety = RiceVariety::factory()->create();
        $buyer = Buyer::factory()->create();
        $as = $this->actingAs($this->user);

        $as->post(route('buyers.store'), ['name' => 'Ahmed Traders', 'city' => 'Lahore'])->assertRedirect(route('buyers.index'));
        $as->put(route('buyers.update', $buyer), ['name' => $buyer->name, 'city' => $buyer->city, 'phone' => '0300'])->assertRedirect(route('buyers.index'));
        $as->post(route('mills.store'), ['name' => 'Noor Mills', 'city' => 'Kasur'])->assertRedirect(route('mills.index'));
        $as->put(route('mills.update', $mill), ['name' => $mill->name, 'city' => $mill->city])->assertRedirect(route('mills.index'));

        $as->post(route('samples.store'), ['samples' => [['mill_id' => $mill->id, 'rice_variety_id' => $variety->id, 'collection_date' => now()->toDateString()]]])
            ->assertRedirect(route('samples.index'));
        $sample = Sample::firstOrFail();
        $as->put(route('samples.update', $sample), ['mill_id' => $mill->id, 'rice_variety_id' => $variety->id, 'collection_date' => now()->toDateString()])
            ->assertRedirect(route('samples.index'));

        $as->post(route('dispatches.store'), ['dispatches' => [['sample_ids' => [$sample->id], 'buyer_id' => $buyer->id, 'dispatch_date' => now()->toDateString()]]])
            ->assertRedirect(route('dispatches.index', ['status' => 'pending']));

        $order = $this->confirmedOrder(Sample::factory()->create(['collection_date' => now()->subDays(3)]), 500);
        $this->load($order, 100)->assertRedirect(route('loading.index'));
        $truck = $order->loadings()->first();
        $this->actingAs(User::factory()->admin()->create())->put(route('loadings.update', $truck), ['truck_number' => 'TLE-9', 'loading_date' => now()->toDateString(), 'quantity' => 100])
            ->assertRedirect(route('loading.index'));
    }
}
