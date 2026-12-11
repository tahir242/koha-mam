<?php

namespace Tests\Feature;

use App\Livewire\AssetDetail;
use App\Models\DigitalAsset;
use App\Publishing\AssetWorkflow;
use App\Publishing\EditConflictException;
use App\States\Asset\ReadyForReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** N1: two staff editing the same asset must not overwrite each other's changes. */
class ConcurrentEditTest extends TestCase
{
    use RefreshDatabase;

    private function asset(): DigitalAsset
    {
        return DigitalAsset::factory()->processed($this->localBackend())->inState(ReadyForReview::class)
            ->create(['title' => 'Original title', 'public_note' => null, 'description' => 'Original description'])->fresh();
    }

    public function test_saving_one_field_keeps_a_colleagues_change_to_another(): void
    {
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');

        $tabA = Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset]);
        $tabB = Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset->fresh()]);

        $tabA->set('title', 'Edited in tab A')->call('save')->assertHasNoErrors();
        $tabB->set('public_note', 'Note from tab B')->call('save')->assertHasNoErrors();

        $asset->refresh();
        $this->assertSame('Edited in tab A', $asset->title);
        $this->assertSame('Note from tab B', $asset->public_note);
        // Tab B now shows both changes.
        $tabB->assertSet('title', 'Edited in tab A')->assertSet('conflict', []);
    }

    public function test_changing_the_same_field_is_refused_and_keeps_the_input(): void
    {
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');

        $tabA = Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset]);
        $tabB = Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset->fresh()]);

        $tabA->set('title', 'Title from A')->call('save');
        $tabB->set('title', 'Title from B')->set('public_note', 'Note from B')->call('save')
            ->assertSet('conflict', ['title'])
            ->assertSet('title', 'Title from B')
            ->assertSee('Someone else changed this resource');

        $asset->refresh();
        $this->assertSame('Title from A', $asset->title);
        $this->assertNull($asset->public_note, 'A refused save writes nothing, not even the fields without a conflict.');

        // A second save is still refused until the editor loads the current details.
        $tabB->call('save')->assertSet('conflict', ['title']);
        $this->assertSame('Title from A', $asset->fresh()->title);

        $tabB->call('reloadDetails')
            ->assertSet('title', 'Title from A')
            ->assertSet('public_note', null)
            ->assertSet('conflict', [])
            ->set('title', 'Title from B')->call('save');
        $this->assertSame('Title from B', $asset->fresh()->title);
    }

    public function test_a_save_without_changes_writes_nothing(): void
    {
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');
        $component = Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset]);

        DigitalAsset::whereKey($asset->id)->update(['title' => 'Changed elsewhere']);
        $component->call('save');

        $this->assertSame('Changed elsewhere', $asset->fresh()->title);
    }

    public function test_the_loaded_values_cannot_be_changed_from_the_browser(): void
    {
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset])->set('loaded.title', 'Forged');
    }

    public function test_workflow_names_every_conflicting_field(): void
    {
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');
        $loaded = AssetWorkflow::details($asset);
        DigitalAsset::whereKey($asset->id)->update(['title' => 'Other', 'description' => 'Other description']);

        try {
            app(AssetWorkflow::class)->updateDetails($asset, $user, ['title' => 'Mine', 'description' => 'Mine too'], $loaded);
            $this->fail('Expected a conflict.');
        } catch (EditConflictException $e) {
            $this->assertSame(['title', 'description'], $e->fields);
            $this->assertStringContainsString('the title and description of this resource', $e->getMessage());
        }
    }

    public function test_description_can_be_cleared(): void
    {
        $asset = $this->asset();
        $user = $this->actingAsStaff('reviewer');

        Livewire::actingAs($user)->test(AssetDetail::class, ['asset' => $asset])->set('description', '')->call('save');

        $this->assertNull($asset->fresh()->description);
    }
}
