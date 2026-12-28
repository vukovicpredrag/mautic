<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\FieldPermission;

use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;

/**
 * Prepares the fields a form of a contact or a company is built from for the user who fills it in.
 */
final readonly class FormFieldRestrictor
{
    /**
     * Marks a field the form shows but doesn't accept a value for.
     */
    public const string READ_ONLY = 'isReadOnly';

    public function __construct(
        private FieldPermissionChecker $fieldPermissionChecker,
    ) {
    }

    /**
     * @param iterable<array<string, mixed>> $fields as FieldModel::getPublishedFieldArrays() returns them
     *
     * @return array<int, array<string, mixed>> without the fields the user may not view, and with the ones the user
     *                                          may only view marked as read-only
     */
    public function restrict(iterable $fields, User $user): array
    {
        $restricted = [];

        foreach ($fields as $field) {
            $object = (string) $field['object'];
            $alias  = (string) $field['alias'];

            if (!$this->fieldPermissionChecker->canView($object, $alias, $user)) {
                continue;
            }

            if (!$this->fieldPermissionChecker->canEdit($object, $alias, $user)) {
                $field[self::READ_ONLY] = true;
            }

            $restricted[] = $field;
        }

        return $restricted;
    }
}
