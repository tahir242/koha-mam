<?php

namespace App\Publishing;

use App\Enums\AccessLevel;
use App\Enums\Capability;
use App\Enums\MarcRelationship;
use App\Enums\PublicationStatus;
use App\Enums\VersionStatus;
use App\Jobs\IngestAssetVersion;
use App\Jobs\ProcessAssetVersion;
use App\Jobs\ProcessPublicationOperation;
use App\Media\MediaTypeRegistry;
use App\Models\AssetVersion;
use App\Models\DigitalAsset;
use App\Models\PublicationOperation;
use App\Models\User;
use App\States\Asset\Approved;
use App\States\Asset\Archived;
use App\States\Asset\PendingApproval;
use App\States\Asset\ProcessingFailed;
use App\States\Asset\PublicationFailed;
use App\States\Asset\PublicationPending;
use App\States\Asset\Published;
use App\States\Asset\ReadyForReview;
use App\States\Asset\Unpublished;
use App\States\Asset\Validating;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Server-side implementation of every lifecycle action. Each method checks
 * the actor's capability and the asset's current state; the state machine
 * itself rejects any transition not declared in AssetState::config().
 */
class AssetWorkflow
{
    public function __construct(private readonly PublishingPolicyResolver $policies) {}

    /** Submit for publication; publishes directly when policy allows. */
    public function submit(DigitalAsset $asset, User $user): void
    {
        $this->authorize($user, Capability::Submit);
        $this->assertState($asset, [ReadyForReview::class, Unpublished::class], 'submitted');
        $this->assertPublishable($asset);

        if (! $this->policies->requiresApproval($asset, $user)) {
            $this->publish($asset, $user);

            return;
        }

        DB::transaction(function () use ($asset, $user) {
            $asset->forceFill(['submitted_by' => $user->id, 'submitted_at' => now(), 'rejection_reason' => null, 'approved_by' => null, 'approved_at' => null])->save();
            $asset->state->transitionTo(PendingApproval::class);
        });

        $this->log($asset, $user, 'submitted', 'Submitted for approval');
    }

    public function approve(DigitalAsset $asset, User $user, ?string $note = null): void
    {
        $this->authorize($user, Capability::Approve);
        $this->assertState($asset, [PendingApproval::class], 'approved');

        // Applies to every role: administrators may skip approval only through an explicit publishing policy.
        if (config('dam.authorization.enforce_four_eyes') && $asset->submitted_by === $user->id) {
            throw new WorkflowException('You cannot approve a resource you submitted yourself.');
        }

        $this->assertPublishable($asset);

        DB::transaction(function () use ($asset, $user) {
            $asset->forceFill(['approved_by' => $user->id, 'approved_at' => now(), 'rejection_reason' => null])->save();
            $asset->state->transitionTo(Approved::class);
        });

        $this->log($asset, $user, 'approved', 'Approved for publication', ['note' => $note]);
        $this->requestPublication($asset, $user);
    }

    public function reject(DigitalAsset $asset, User $user, string $reason): void
    {
        $this->authorize($user, Capability::Review);
        $this->assertState($asset, [PendingApproval::class, Approved::class], 'rejected');

        $reason = trim($reason);

        if ($reason === '') {
            throw new WorkflowException('A reason is required when rejecting a resource.');
        }

        DB::transaction(function () use ($asset, $reason) {
            $asset->forceFill(['rejection_reason' => mb_substr($reason, 0, 2000), 'approved_by' => null, 'approved_at' => null])->save();
            $asset->state->transitionTo(ReadyForReview::class);
        });

        $this->log($asset, $user, 'rejected', 'Rejected', ['reason' => $reason]);
    }

    /** Direct publication by a user whom policy allows to skip approval. */
    public function publish(DigitalAsset $asset, User $user): void
    {
        $this->authorize($user, Capability::Publish);

        if ($asset->state instanceof Approved) {
            $this->requestPublication($asset, $user);

            return;
        }

        $this->assertState($asset, [ReadyForReview::class, Unpublished::class], 'published');

        if ($this->policies->requiresApproval($asset, $user)) {
            throw new WorkflowException('This resource requires approval before it can be published.');
        }

        $this->assertPublishable($asset);
        $asset->forceFill(['approved_by' => $user->id, 'approved_at' => now()])->save();
        $this->requestPublication($asset, $user);
    }

    public function retryPublication(DigitalAsset $asset, User $user): void
    {
        $this->authorize($user, Capability::Publish);
        $this->assertState($asset, [PublicationFailed::class], 'retried');
        $this->requestPublication($asset, $user);
    }

    public function unpublish(DigitalAsset $asset, User $user, ?string $reason = null): void
    {
        $this->authorize($user, Capability::Unpublish);
        $this->assertState($asset, [Published::class, PublicationPending::class, PublicationFailed::class], 'unpublished');

        DB::transaction(fn () => $this->takeOffline($asset, $user));

        $this->log($asset, $user, 'unpublished', 'Unpublished', ['reason' => $reason]);
    }

    /**
     * End public access and queue removal of the Koha link. Callers check
     * permission: unpublish() needs media.unpublish, while marking a resource
     * sensitive is a protective edit open to anyone who may edit it.
     */
    private function takeOffline(DigitalAsset $asset, User $user): void
    {
        // Public access ends immediately; the Koha link is removed asynchronously.
        $asset->forceFill(['unpublished_at' => now()])->save();
        $asset->state->transitionTo(Unpublished::class);
        $this->enqueue($asset, PublicationOperation::ACTION_UNLINK, $user);
    }

    public function archive(DigitalAsset $asset, User $user): void
    {
        $this->authorize($user, Capability::Delete);
        $this->assertState($asset, [ReadyForReview::class, ProcessingFailed::class, Unpublished::class, PublicationFailed::class], 'archived');
        $asset->state->transitionTo(Archived::class);
        $this->log($asset, $user, 'archived', 'Archived');
    }

    public function restore(DigitalAsset $asset, User $user): void
    {
        $this->authorize($user, Capability::Delete);
        $this->assertState($asset, [Archived::class], 'restored');
        $asset->state->transitionTo(ReadyForReview::class);
        $this->log($asset, $user, 'restored', 'Restored from archive');
    }

    /** Re-run processing for the latest failed version. */
    public function retryProcessing(DigitalAsset $asset, User $user): void
    {
        $this->authorize($user, Capability::Edit);
        $version = $asset->versions()->where('status', VersionStatus::Failed->value)->first()
            ?? throw new WorkflowException('There is no failed version to retry.');

        $hasOriginal = $version->files()->where('role', 'original')->exists();

        if (! $hasOriginal && ! $version->quarantine_path) {
            throw new WorkflowException('The uploaded file was destroyed (for example after a failed malware scan). Please upload it again.');
        }

        if ($asset->state instanceof ProcessingFailed) {
            $asset->state->transitionTo(Validating::class);
        }

        $version->forceFill(['status' => $hasOriginal ? VersionStatus::Processing : VersionStatus::Received, 'processing_error' => null, 'processing_progress' => 0])->save();

        // A crashed worker can leave the unique-job lock behind; an explicit
        // retry must never be swallowed by it.
        foreach ([ProcessAssetVersion::class, IngestAssetVersion::class] as $job) {
            Cache::lock("laravel_unique_job:{$job}:{$version->id}")->forceRelease();
        }

        $hasOriginal
            ? ProcessAssetVersion::dispatch($version->id)->onQueue(app(MediaTypeRegistry::class)->queueFor($asset->media_type))
            : IngestAssetVersion::dispatch($version->id);

        $this->log($asset, $user, 'processing_retried', 'Processing retried', ['version' => $version->version_number]);
    }

    /** Switch a published asset to a processed replacement version (URL unchanged). */
    public function activateVersion(DigitalAsset $asset, AssetVersion $version, User $user): void
    {
        $this->authorize($user, Capability::Publish);

        if ($version->digital_asset_id !== $asset->id || $version->status !== VersionStatus::Ready || ! $version->is_viewable) {
            throw new WorkflowException('Only a successfully processed version of this resource can be activated.');
        }

        if ($asset->is_sensitive && ! $user->hasCapability(Capability::Approve)) {
            throw new WorkflowException('Replacing a sensitive resource requires a reviewer.');
        }

        DB::transaction(function () use ($asset, $version) {
            $previous = $asset->current_version_id;
            $asset->forceFill(['current_version_id' => $version->id])->save();
            $version->forceFill(['activated_at' => now()])->save();

            if ($previous && $previous !== $version->id) {
                AssetVersion::whereKey($previous)->update(['status' => VersionStatus::Superseded->value]);
            }
        });

        $this->log($asset, $user, 'version_activated', "Activated version {$version->version_number}");
    }

    /**
     * Update staff-editable details. Changes that affect the managed 856
     * of a published asset enqueue a link refresh.
     */
    /** Editable details, by field, with their labels for messages. */
    public const DETAIL_FIELDS = [
        'title' => 'title',
        'description' => 'description',
        'access_level' => 'access level',
        'is_sensitive' => 'sensitive flag',
        'requires_approval_override' => 'approval rule',
        'marc_relationship' => 'catalogue relationship',
        'link_text' => 'link text',
        'public_note' => 'public note',
    ];

    /**
     * The editable details as stored, in the shape updateDetails() takes:
     * enums as their values, empty text as null.
     *
     * @return array<string, mixed>
     */
    public static function details(DigitalAsset $asset): array
    {
        return [
            'title' => $asset->title,
            'description' => self::blankToNull($asset->description),
            'access_level' => $asset->access_level->value,
            'is_sensitive' => (bool) $asset->is_sensitive,
            'requires_approval_override' => $asset->requires_approval_override,
            'marc_relationship' => $asset->marc_relationship->value,
            'link_text' => self::blankToNull($asset->link_text),
            'public_note' => self::blankToNull($asset->public_note),
        ];
    }

    /** Whether two detail values are the same once empty text counts as no value. */
    public static function sameDetail(mixed $a, mixed $b): bool
    {
        return self::blankToNull($a) === self::blankToNull($b);
    }

    private static function blankToNull(mixed $value): mixed
    {
        return is_string($value) && trim($value) === '' ? null : $value;
    }

    /**
     * Change the given details. Only the keys in $data are written.
     *
     * Pass $expected (the values the editor loaded, for the same keys) to guard
     * against lost updates: the row is locked and, if any of those fields was
     * changed by someone else in the meantime, nothing is saved and an
     * EditConflictException names the fields.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $expected
     */
    public function updateDetails(DigitalAsset $asset, User $user, array $data, ?array $expected = null): void
    {
        $this->authorize($user, Capability::Edit);

        if ($expected === null) {
            $this->applyDetails($asset, $user, $data);

            return;
        }

        DB::transaction(function () use ($asset, $user, $data, $expected) {
            DigitalAsset::whereKey($asset->getKey())->lockForUpdate()->firstOrFail();
            $asset->refresh();

            $current = self::details($asset);
            $conflicts = [];
            foreach (array_keys($data) as $field) {
                if (array_key_exists($field, $expected) && ! self::sameDetail($current[$field] ?? null, $expected[$field])) {
                    $conflicts[] = self::DETAIL_FIELDS[$field] ?? $field;
                }
            }

            if ($conflicts !== []) {
                throw new EditConflictException($conflicts);
            }

            $this->applyDetails($asset, $user, $data);
        });
    }

    /** @param  array<string, mixed>  $data */
    private function applyDetails(DigitalAsset $asset, User $user, array $data): void
    {
        if (array_key_exists('requires_approval_override', $data)
            && $data['requires_approval_override'] !== $asset->requires_approval_override
            && ! $user->hasCapability(Capability::ManageSettings)
            && ! ($data['requires_approval_override'] === true && $user->hasCapability(Capability::Approve))) {
            throw new AuthorizationException('You are not allowed to change the approval rule for this resource.');
        }

        if (array_key_exists('is_sensitive', $data) && $asset->is_sensitive && ! $data['is_sensitive'] && ! $user->hasCapability(Capability::Approve)) {
            throw new AuthorizationException('Only a reviewer can remove the sensitive flag.');
        }

        $asset->fill([
            'title' => $data['title'] ?? $asset->title,
            'description' => array_key_exists('description', $data) ? self::blankToNull($data['description']) : $asset->description,
            'access_level' => isset($data['access_level']) ? AccessLevel::from($data['access_level']) : $asset->access_level,
            'is_sensitive' => $data['is_sensitive'] ?? $asset->is_sensitive,
            'requires_approval_override' => array_key_exists('requires_approval_override', $data) ? $data['requires_approval_override'] : $asset->requires_approval_override,
            'marc_relationship' => isset($data['marc_relationship']) ? MarcRelationship::from($data['marc_relationship']) : $asset->marc_relationship,
            'link_text' => array_key_exists('link_text', $data) ? ($data['link_text'] ?: null) : $asset->link_text,
            'public_note' => array_key_exists('public_note', $data) ? ($data['public_note'] ?: null) : $asset->public_note,
            'updated_by' => $user->id,
        ]);

        // On an approved or published resource, anything that puts content in
        // front of the public, or changes what the catalogue and the viewer
        // show, is a publishing decision. Taking content out of public view
        // (restricting it, marking it sensitive) stays open to editors.
        if ($this->isLive($asset) && $this->exposesChange($asset) && ! $user->hasCapability(Capability::Publish)) {
            throw new AuthorizationException('This resource is published. Only staff who can publish may change what the catalogue and the public viewer show. Ask a reviewer to make this change.');
        }

        $marcChanged = $asset->isDirty(['access_level', 'marc_relationship', 'link_text', 'public_note']);
        $newlySensitive = $asset->isDirty('is_sensitive') && $asset->is_sensitive;

        $unpublished = DB::transaction(function () use ($asset, $user, $marcChanged, $newlySensitive) {
            $asset->save();

            // A live resource newly marked sensitive leaves public view until re-approved.
            if ($newlySensitive && $asset->state->equals(Published::class, PublicationPending::class, PublicationFailed::class)) {
                $this->takeOffline($asset, $user);

                return true;
            }

            if ($marcChanged && $asset->isPublished()) {
                $this->enqueue($asset, PublicationOperation::ACTION_LINK, $user);
            }

            return false;
        });

        if ($unpublished) {
            $this->log($asset, $user, 'unpublished', 'Unpublished', ['reason' => 'Marked as sensitive']);
        }
    }

    /** Approved, being published, published, or waiting for a publication retry. */
    private function isLive(DigitalAsset $asset): bool
    {
        return $asset->state->equals(Approved::class, PublicationPending::class, Published::class, PublicationFailed::class);
    }

    /** Whether the pending (unsaved) changes widen or alter what the public sees. */
    private function exposesChange(DigitalAsset $asset): bool
    {
        foreach (['title', 'description', 'link_text', 'public_note'] as $field) {
            // The form sends '' for an empty field that the database holds as null.
            if ($asset->isDirty($field) && (string) $asset->getOriginal($field) !== (string) $asset->getAttribute($field)) {
                return true;
            }
        }

        if ($asset->isDirty('marc_relationship')) {
            return true;
        }

        return $asset->isDirty('access_level') && $asset->access_level === AccessLevel::Public;
    }

    /** Create the outbox entry for linking the asset in Koha. */
    public function requestPublication(DigitalAsset $asset, User $user): void
    {
        DB::transaction(function () use ($asset, $user) {
            $asset->state->transitionTo(PublicationPending::class);
            $this->enqueue($asset, PublicationOperation::ACTION_LINK, $user);
        });

        $this->log($asset, $user, 'publication_requested', 'Publication to Koha requested');
    }

    private function enqueue(DigitalAsset $asset, string $action, User $user): PublicationOperation
    {
        // Older open operations for this asset are superseded by the newest intent.
        PublicationOperation::where('digital_asset_id', $asset->id)
            ->where('status', PublicationStatus::Pending->value)
            ->update(['status' => PublicationStatus::Superseded->value, 'completed_at' => now()]);

        $operation = PublicationOperation::create([
            'digital_asset_id' => $asset->id,
            'koha_instance_id' => $asset->koha_instance_id,
            'biblio_id' => $asset->biblio_id,
            'item_id' => $asset->item_id,
            'action' => $action,
            'status' => PublicationStatus::Pending,
            'available_at' => now(),
            'requested_by' => $user->id,
        ]);

        ProcessPublicationOperation::dispatch($operation->id)->afterCommit();

        return $operation;
    }

    private function assertPublishable(DigitalAsset $asset): void
    {
        $version = $asset->currentVersion;

        if (! $version || $version->status !== VersionStatus::Ready || ! $version->is_viewable) {
            throw new WorkflowException('Only successfully processed, viewable resources can be published.');
        }
    }

    /**
     * @param  list<class-string>  $states
     */
    private function assertState(DigitalAsset $asset, array $states, string $verb): void
    {
        if (! $asset->state->equals(...$states)) {
            throw new WorkflowException("A resource that is “{$asset->state->label()}” cannot be {$verb}.");
        }
    }

    private function authorize(User $user, Capability $capability): void
    {
        if (! $user->hasCapability($capability)) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }
    }

    private function log(DigitalAsset $asset, User $user, string $event, string $description, array $properties = []): void
    {
        activity('workflow')->causedBy($user)->performedOn($asset)->event($event)
            ->withProperties(array_filter($properties, fn ($v) => $v !== null) + ['state' => $asset->state->getValue()])
            ->log($description);
    }
}
