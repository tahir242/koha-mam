<?php

namespace Tests\Feature;

use App\Enums\AccessLevel;
use App\Models\DigitalAsset;
use App\Models\PublicationOperation;
use App\Models\PublishingPolicy;
use App\Models\User;
use App\Publishing\AssetWorkflow;
use App\Publishing\PublishingPolicyResolver;
use App\Publishing\WorkflowException;
use App\States\Asset\Approved;
use App\States\Asset\PendingApproval;
use App\States\Asset\Processing;
use App\States\Asset\PublicationPending;
use App\States\Asset\Published;
use App\States\Asset\ReadyForReview;
use App\States\Asset\Unpublished;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\ModelStates\Exceptions\TransitionNotFound;
use Tests\TestCase;

class WorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function readyAsset(array $attributes = []): DigitalAsset
    {
        return DigitalAsset::factory()->processed($this->localBackend())->inState(ReadyForReview::class)->create($attributes)->fresh();
    }

    public function test_regular_staff_must_submit_for_approval(): void
    {
        $asset = $this->readyAsset();
        $staff = User::factory()->create();

        app(AssetWorkflow::class)->submit($asset, $staff);

        $this->assertTrue($asset->fresh()->state->equals(PendingApproval::class));
        $this->assertSame($staff->id, $asset->fresh()->submitted_by);
    }

    public function test_regular_staff_cannot_publish_directly(): void
    {
        $this->expectException(AuthorizationException::class);
        app(AssetWorkflow::class)->publish($this->readyAsset(), User::factory()->create());
    }

    public function test_trusted_cataloguer_publishes_directly_when_policy_allows(): void
    {
        PublishingPolicy::create(['name' => 'Trusted', 'role' => 'trusted_cataloguer', 'requires_approval' => false, 'priority' => 100]);
        $asset = $this->readyAsset();

        app(AssetWorkflow::class)->submit($asset, User::factory()->role('trusted_cataloguer')->create());

        $this->assertTrue($asset->fresh()->state->equals(PublicationPending::class));
    }

    public function test_sensitive_resources_always_require_review(): void
    {
        PublishingPolicy::create(['name' => 'Trusted', 'role' => 'trusted_cataloguer', 'requires_approval' => false]);
        $asset = $this->readyAsset(['is_sensitive' => true]);
        $trusted = User::factory()->role('trusted_cataloguer')->create();

        $this->assertTrue(app(PublishingPolicyResolver::class)->requiresApproval($asset, $trusted));

        $this->expectException(WorkflowException::class);
        app(AssetWorkflow::class)->publish($asset, $trusted);
    }

    public function test_media_type_policy_with_higher_priority_wins(): void
    {
        PublishingPolicy::create(['name' => 'Trusted', 'role' => 'trusted_cataloguer', 'requires_approval' => false, 'priority' => 100]);
        PublishingPolicy::create(['name' => 'Video reviewed', 'media_type' => 'video', 'requires_approval' => true, 'priority' => 200]);
        $trusted = User::factory()->role('trusted_cataloguer')->create();
        $resolver = app(PublishingPolicyResolver::class);

        $this->assertTrue($resolver->requiresApproval($this->readyAsset(['media_type' => 'video']), $trusted));
        $this->assertFalse($resolver->requiresApproval($this->readyAsset(['media_type' => 'document']), $trusted));
    }

    public function test_per_asset_override_requires_authorisation(): void
    {
        $asset = $this->readyAsset();

        $this->expectException(AuthorizationException::class);
        app(AssetWorkflow::class)->updateDetails($asset, User::factory()->create(), ['requires_approval_override' => false]);
    }

    public function test_per_asset_override_applies(): void
    {
        $asset = $this->readyAsset();
        $admin = User::factory()->role('administrator')->create();

        app(AssetWorkflow::class)->updateDetails($asset, $admin, ['requires_approval_override' => false]);

        $this->assertFalse(app(PublishingPolicyResolver::class)->requiresApproval($asset->fresh(), $admin));
    }

    public function test_reviewer_approval_triggers_publication(): void
    {
        $asset = $this->readyAsset();
        $workflow = app(AssetWorkflow::class);
        $workflow->submit($asset, User::factory()->create());

        $workflow->approve($asset->fresh(), User::factory()->role('reviewer')->create());

        $this->assertTrue($asset->fresh()->state->equals(PublicationPending::class));
        $this->assertNotNull($asset->fresh()->approved_by);
    }

    public function test_four_eyes_prevents_self_approval(): void
    {
        $reviewer = User::factory()->role('reviewer')->create();
        $asset = $this->readyAsset();
        $workflow = app(AssetWorkflow::class);
        $workflow->submit($asset, $reviewer);

        $this->expectException(WorkflowException::class);
        $workflow->approve($asset->fresh(), $reviewer);
    }

    public function test_four_eyes_applies_to_administrators_too(): void
    {
        $admin = User::factory()->role('administrator')->create();
        $asset = $this->readyAsset();
        $workflow = app(AssetWorkflow::class);
        $workflow->submit($asset, $admin);

        try {
            $workflow->approve($asset->fresh(), $admin);
            $this->fail('An administrator approved their own submission.');
        } catch (WorkflowException $e) {
            $this->assertSame('You cannot approve a resource you submitted yourself.', $e->getMessage());
        }

        $this->assertTrue($asset->fresh()->state->equals(PendingApproval::class));

        $workflow->approve($asset->fresh(), User::factory()->role('reviewer')->create());
        $this->assertTrue($asset->fresh()->state->equals(PublicationPending::class));
    }

    public function test_four_eyes_can_be_turned_off_for_single_person_libraries(): void
    {
        config(['dam.authorization.enforce_four_eyes' => false]);
        $admin = User::factory()->role('administrator')->create();
        $asset = $this->readyAsset();
        $workflow = app(AssetWorkflow::class);
        $workflow->submit($asset, $admin);

        $workflow->approve($asset->fresh(), $admin);
        $this->assertTrue($asset->fresh()->state->equals(PublicationPending::class));
    }

    public function test_cataloguer_cannot_approve(): void
    {
        $asset = $this->readyAsset();
        app(AssetWorkflow::class)->submit($asset, User::factory()->create());

        $this->expectException(AuthorizationException::class);
        app(AssetWorkflow::class)->approve($asset->fresh(), User::factory()->create());
    }

    public function test_rejection_requires_reason_and_allows_resubmission(): void
    {
        $asset = $this->readyAsset();
        $workflow = app(AssetWorkflow::class);
        $staff = User::factory()->create();
        $reviewer = User::factory()->role('reviewer')->create();
        $workflow->submit($asset, $staff);

        try {
            $workflow->reject($asset->fresh(), $reviewer, '  ');
            $this->fail('Empty reason must be rejected');
        } catch (WorkflowException) {
        }

        $workflow->reject($asset->fresh(), $reviewer, 'Wrong edition attached');
        $this->assertTrue($asset->fresh()->state->equals(ReadyForReview::class));
        $this->assertSame('Wrong edition attached', $asset->fresh()->rejection_reason);

        $workflow->submit($asset->fresh(), $staff);
        $this->assertTrue($asset->fresh()->state->equals(PendingApproval::class));
    }

    public function test_unprocessed_assets_cannot_be_published(): void
    {
        $asset = DigitalAsset::factory()->inState(ReadyForReview::class)->create()->fresh();

        $this->expectException(WorkflowException::class);
        app(AssetWorkflow::class)->submit($asset, User::factory()->create());
    }

    public function test_invalid_state_transitions_are_impossible(): void
    {
        $asset = DigitalAsset::factory()->inState(Processing::class)->create()->fresh();

        $this->assertFalse($asset->state->canTransitionTo(Published::class));
        $this->expectException(TransitionNotFound::class);
        $asset->state->transitionTo(Published::class);
    }

    public function test_approved_cannot_jump_to_published_without_koha(): void
    {
        $asset = DigitalAsset::factory()->inState(Approved::class)->create()->fresh();

        $this->assertFalse($asset->state->canTransitionTo(Published::class));
    }

    public function test_marking_published_asset_sensitive_unpublishes_it(): void
    {
        $asset = $this->readyAsset();
        $asset->forceFill(['state' => Published::getMorphClass()])->saveQuietly();
        $reviewer = User::factory()->role('reviewer')->create();

        app(AssetWorkflow::class)->updateDetails($asset->fresh(), $reviewer, ['is_sensitive' => true]);

        $this->assertFalse($asset->fresh()->isPublished());
    }

    private function publishedAsset(array $attributes = []): DigitalAsset
    {
        $asset = $this->readyAsset($attributes);
        $asset->forceFill(['state' => Published::getMorphClass()])->saveQuietly();

        return $asset->fresh();
    }

    public function test_cataloguer_cannot_change_the_public_link_of_a_published_asset(): void
    {
        $asset = $this->publishedAsset(['link_text' => 'Read online']);
        $cataloguer = User::factory()->role('cataloguer')->create();

        try {
            app(AssetWorkflow::class)->updateDetails($asset, $cataloguer, ['link_text' => 'Changed', 'public_note' => 'Changed too']);
            $this->fail('A cataloguer changed the catalogue link of a published asset.');
        } catch (AuthorizationException) {
        }

        $this->assertSame('Read online', $asset->fresh()->link_text);
        $this->assertNull($asset->fresh()->public_note);
        $this->assertSame(0, PublicationOperation::where('digital_asset_id', $asset->id)->count());
    }

    public function test_cataloguer_cannot_change_the_title_of_a_published_asset(): void
    {
        $asset = $this->publishedAsset(['title' => 'Original']);

        $this->expectException(AuthorizationException::class);

        app(AssetWorkflow::class)->updateDetails($asset, User::factory()->role('cataloguer')->create(), ['title' => 'Renamed']);
    }

    public function test_cataloguer_cannot_make_a_restricted_published_asset_public(): void
    {
        $asset = $this->publishedAsset(['access_level' => AccessLevel::Restricted]);

        try {
            app(AssetWorkflow::class)->updateDetails($asset, User::factory()->role('cataloguer')->create(), ['access_level' => 'public']);
            $this->fail('A cataloguer exposed a restricted published asset.');
        } catch (AuthorizationException) {
        }

        $this->assertSame(AccessLevel::Restricted, $asset->fresh()->access_level);
    }

    public function test_cataloguer_may_restrict_a_published_asset(): void
    {
        $asset = $this->publishedAsset(['access_level' => AccessLevel::Public]);

        app(AssetWorkflow::class)->updateDetails($asset, User::factory()->role('cataloguer')->create(), ['access_level' => 'restricted']);

        $this->assertSame(AccessLevel::Restricted, $asset->fresh()->access_level);
    }

    public function test_cataloguer_marking_a_published_asset_sensitive_takes_it_offline(): void
    {
        $asset = $this->publishedAsset();

        app(AssetWorkflow::class)->updateDetails($asset, User::factory()->role('cataloguer')->create(), ['is_sensitive' => true]);

        $fresh = $asset->fresh();
        $this->assertTrue($fresh->is_sensitive);
        $this->assertFalse($fresh->isPublished());
        $this->assertTrue($fresh->state->equals(Unpublished::class));
        $this->assertSame(1, PublicationOperation::where('digital_asset_id', $asset->id)->where('action', PublicationOperation::ACTION_UNLINK)->count());
    }

    public function test_unchanged_form_values_do_not_count_as_public_changes(): void
    {
        $asset = $this->publishedAsset(['title' => 'Same', 'description' => null, 'link_text' => null, 'public_note' => null]);

        app(AssetWorkflow::class)->updateDetails($asset, User::factory()->role('cataloguer')->create(), [
            'title' => 'Same', 'description' => '', 'access_level' => $asset->access_level->value,
            'marc_relationship' => $asset->marc_relationship->value, 'link_text' => '', 'public_note' => '',
        ]);

        $this->assertSame('Same', $asset->fresh()->title);
    }

    public function test_publisher_may_change_the_public_link_of_a_published_asset(): void
    {
        $asset = $this->publishedAsset();

        app(AssetWorkflow::class)->updateDetails($asset, User::factory()->role('trusted_cataloguer')->create(), ['link_text' => 'Watch the lecture']);

        $this->assertSame('Watch the lecture', $asset->fresh()->link_text);
        $this->assertSame(1, PublicationOperation::where('digital_asset_id', $asset->id)->where('action', PublicationOperation::ACTION_LINK)->count());
    }

    public function test_cataloguer_may_still_edit_an_unpublished_asset(): void
    {
        $asset = $this->readyAsset(['title' => 'Draft title']);

        app(AssetWorkflow::class)->updateDetails($asset, User::factory()->role('cataloguer')->create(), ['title' => 'Better title', 'access_level' => 'public']);

        $this->assertSame('Better title', $asset->fresh()->title);
    }
}
