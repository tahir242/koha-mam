<?php

namespace Tests\Feature;

use App\Livewire\Admin\StaffRoles;
use App\Livewire\AssetDetail;
use App\Models\DigitalAsset;
use App\Models\User;
use App\Publishing\AssetWorkflow;
use App\States\Asset\Published;
use App\States\Asset\ReadyForReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Usability fixes from the QA pass (U2–U7). */
class StaffUxTest extends TestCase
{
    use RefreshDatabase;

    private function asset(): DigitalAsset
    {
        return DigitalAsset::factory()->processed($this->localBackend())->inState(ReadyForReview::class)->create(['title' => 'Old title'])->fresh();
    }

    public function test_history_says_what_changed(): void
    {
        Queue::fake();
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');

        app(AssetWorkflow::class)->updateDetails($asset, $user, ['title' => 'New title', 'access_level' => 'restricted', 'link_text' => 'Read it']);
        app(AssetWorkflow::class)->submit($asset->fresh(), $user);

        Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset->fresh()])
            ->set('tab', 'history')
            ->assertSee('Details changed')
            ->assertSee('Title: “Old title” → “New title”')
            ->assertSee('Access: Public → Restricted to staff')
            ->assertSee('Status changed to Pending approval')
            ->assertDontSee('Asset record updated')
            ->assertDontSee('Status: Ready for review → Ready for review');
    }

    public function test_history_keeps_write_order_within_the_same_second(): void
    {
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');
        $at = now()->startOfSecond();

        foreach (['First event', 'Second event', 'Third event'] as $text) {
            $entry = activity('asset')->performedOn($asset)->log($text);
            Activity::whereKey($entry->id)->update(['created_at' => $at]);
        }

        Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset])
            ->set('tab', 'history')
            ->assertSeeInOrder(['Third event', 'Second event', 'First event']);
    }

    public function test_staff_can_be_added_before_their_first_sign_in(): void
    {
        $admin = $this->actingAsStaff('administrator');

        Livewire::actingAs($admin)->test(StaffRoles::class)
            ->set('newPatronId', '1234')
            ->set('newUserid', 'jdoe')
            ->set('newRole', 'reviewer')
            ->call('addStaff')
            ->assertHasNoErrors();

        $user = User::where('koha_patron_id', 1234)->firstOrFail();
        $this->assertSame('reviewer', $user->role);
        $this->assertSame(config('dam.koha.instance_id'), $user->koha_instance_id);
        $this->assertNull($user->last_authenticated_at);

        Livewire::actingAs($admin)->test(StaffRoles::class)
            ->set('newPatronId', '1234')->set('newUserid', 'someone')->call('addStaff')
            ->assertHasErrors('newPatronId');

        Livewire::actingAs($admin)->test(StaffRoles::class)
            ->set('newPatronId', 'abc')->set('newUserid', 'bad id')->call('addStaff')
            ->assertHasErrors(['newPatronId', 'newUserid']);

        $this->get(route('admin.staff'))->assertSee('jdoe')->assertSee('Not yet signed in');
    }

    public function test_refused_save_is_explained(): void
    {
        $asset = $this->asset();
        $reviewerOnly = User::factory()->role('reviewer')->create();
        config(['dam.authorization.roles.reviewer.capabilities' => ['media.view_dashboard', 'media.review']]);

        Livewire::actingAs($reviewerOnly)->test(AssetDetail::class, ['asset' => $asset])
            ->set('title', 'Changed')
            ->call('save')
            ->assertDispatched('toast-show', fn ($event, $params) => str_contains(json_encode($params), 'not allowed to change this resource'));

        $this->assertSame('Old title', $asset->fresh()->title);
    }

    public function test_koha_publishing_is_offered_only_to_staff_who_can_publish(): void
    {
        $this->actingAsStaff('cataloguer');
        $this->get('/staff')->assertDontSee('Koha publishing');
        $this->get('/staff/publications')->assertOk()->assertSee('Read-only');
    }

    public function test_publishers_see_koha_publishing_without_the_read_only_note(): void
    {
        $this->actingAsStaff('reviewer');
        $this->get('/staff')->assertSee('Koha publishing');
        $this->get('/staff/publications')->assertOk()->assertDontSee('Read-only');
    }

    public function test_viewer_watermark_is_hidden_from_screen_readers(): void
    {
        $asset = DigitalAsset::factory()->processed($this->localBackend())->inState(Published::class)->create()->fresh();

        $html = $this->get('/view/'.$asset->uuid)->assertOk()->getContent();

        if (str_contains($html, 'class="watermark')) {
            $this->assertDoesNotMatchRegularExpression('/class="watermark[^"]*"(?![^>]*aria-hidden="true")/', $html);
        } else {
            $this->markTestSkipped('Watermark disabled in this configuration.');
        }
    }
}
