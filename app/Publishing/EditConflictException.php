<?php

namespace App\Publishing;

/**
 * Someone else saved a change to the same fields after the editor loaded
 * the form. Nothing was saved; the editor's input should be kept.
 */
class EditConflictException extends WorkflowException
{
    /** @param list<string> $fields Labels of the fields that changed underneath. */
    public function __construct(public readonly array $fields)
    {
        parent::__construct(sprintf(
            'Someone else changed the %s of this resource while you were editing. Nothing was saved. Load the current details, then make your change again.',
            self::join($fields),
        ));
    }

    private static function join(array $fields): string
    {
        if (count($fields) < 2) {
            return $fields[0] ?? 'details';
        }

        return implode(', ', array_slice($fields, 0, -1)).' and '.end($fields);
    }
}
