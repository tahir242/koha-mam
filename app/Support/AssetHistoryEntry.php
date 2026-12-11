<?php

namespace App\Support;

use App\Enums\AccessLevel;
use App\Enums\MarcRelationship;
use App\States\Asset\AssetState;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Turns an asset's activity-log entry into something a person can read:
 * automatic "Asset record updated" entries say what changed.
 */
final class AssetHistoryEntry
{
    private const LABELS = [
        'title' => 'Title',
        'description' => 'Description',
        'state' => 'Status',
        'access_level' => 'Access',
        'is_sensitive' => 'Sensitive',
        'requires_approval_override' => 'Approval rule',
        'marc_relationship' => 'MARC relationship',
        'link_text' => 'Link text',
        'public_note' => 'Public note',
        'current_version_id' => 'Live version',
        'rejection_reason' => 'Rejection reason',
    ];

    /**
     * @param  string  $title  What happened.
     * @param  list<string>  $details  One line per changed field or recorded property.
     * @param  bool  $automatic  A status change recorded by the system alongside a workflow entry.
     */
    private function __construct(
        public readonly string $title,
        public readonly array $details,
        public readonly bool $automatic,
    ) {}

    public static function from(Activity $entry): self
    {
        $properties = collect($entry->properties ?? []);
        // activitylog v5 keeps model changes in attribute_changes; older entries kept them in properties.
        $changes = collect($entry->attribute_changes ?? $properties->only(['attributes', 'old']));
        $new = (array) $changes->get('attributes', []);
        $old = (array) $changes->get('old', []);

        $extra = $properties->except(['attributes', 'old'])
            ->filter(fn ($v) => is_scalar($v) && $v !== '')
            ->map(fn ($v, $k) => Str::ucfirst(str_replace('_', ' ', $k)).': '.Str::limit((string) $v, 120))
            ->values()->all();

        if (! str_starts_with((string) $entry->description, 'Asset record ') || $new === []) {
            return new self((string) $entry->description, $extra, false);
        }

        if ($entry->event === 'created') {
            return new self('Asset record created', [], false);
        }

        // Fields rewritten with the same value (e.g. a status saved again) are not changes.
        $changed = array_values(array_filter(
            array_keys(array_intersect_key($new, self::LABELS)),
            fn (string $field) => ! array_key_exists($field, $old) || self::value($field, $old[$field]) !== self::value($field, $new[$field]),
        ));

        if ($changed === []) {
            return new self('Record saved without visible changes', [], true);
        }

        if ($changed === ['state']) {
            return new self('Status changed to '.self::value('state', $new['state']), [], true);
        }

        $details = [];

        foreach ($changed as $field) {
            $details[] = match ($field) {
                'description', 'rejection_reason' => self::LABELS[$field].' changed',
                'current_version_id' => 'Live version changed',
                default => self::LABELS[$field].': '.self::value($field, $old[$field] ?? null).' → '.self::value($field, $new[$field]),
            };
        }

        return new self('Details changed', $details, false);
    }

    private static function value(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return match ($field) {
                'requires_approval_override' => 'policy',
                default => '(empty)',
            };
        }

        return match ($field) {
            'state' => self::stateLabel((string) $value),
            'access_level' => AccessLevel::tryFrom((string) $value)?->label() ?? (string) $value,
            'marc_relationship' => MarcRelationship::tryFrom((string) $value)?->label() ?? (string) $value,
            'is_sensitive' => $value ? 'yes' : 'no',
            'requires_approval_override' => $value ? 'always require approval' : 'exempt',
            default => '“'.Str::limit((string) $value, 80).'”',
        };
    }

    private static function stateLabel(string $value): string
    {
        try {
            $class = AssetState::resolveStateClass($value);

            if (is_string($class) && is_subclass_of($class, AssetState::class)) {
                return (new \ReflectionClass($class))->newInstanceWithoutConstructor()->label();
            }
        } catch (Throwable) {
            // Fall through to a readable version of the stored name.
        }

        return Str::ucfirst(str_replace('_', ' ', Str::snake(class_basename($value))));
    }
}
