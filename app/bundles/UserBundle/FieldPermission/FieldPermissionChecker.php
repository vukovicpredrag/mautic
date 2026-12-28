<?php

declare(strict_types=1);

namespace Mautic\UserBundle\FieldPermission;

use Mautic\UserBundle\Entity\FieldPermissionRepository;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Tells whether a user may view or edit a field of an object. A field is open unless the role of the user is kept from it,
 * and an administrator is never kept from one.
 *
 * The user is always named by the caller, so that nothing is decided for whoever happens to be logged in. A job that
 * runs later for a user, like a scheduled export, passes that user. Work Mautic does on its own, like a campaign action,
 * doesn't ask at all.
 * The object is named as its FieldPermissionObjectInterface names it: ContactFieldPermissionObject::NAME for a contact.
 */
final class FieldPermissionChecker implements ResetInterface
{
    /**
     * @var array<int, array<string, array<string, array{view: bool, edit: bool}>>> restrictions by role ID, object and field
     */
    private array $restrictions = [];

    public function __construct(
        private readonly FieldPermissionRepository $fieldPermissionRepository,
        private readonly FieldPermissionObjects $fieldPermissionObjects,
    ) {
    }

    public function canView(string $object, string $field, User $user): bool
    {
        return $this->getRestrictions($object, $user)[$field]['view'] ?? true;
    }

    public function canEdit(string $object, string $field, User $user): bool
    {
        return $this->getRestrictions($object, $user)[$field]['edit'] ?? true;
    }

    /**
     * @return string[] aliases of the fields of the object the user may not view
     */
    public function getHiddenFields(string $object, User $user): array
    {
        return array_keys(array_filter(
            $this->getRestrictions($object, $user),
            static fn (array $restriction): bool => !$restriction['view']
        ));
    }

    /**
     * @return string[] aliases of the fields of the object the user may not edit, hidden ones included
     */
    public function getReadOnlyFields(string $object, User $user): array
    {
        return array_keys(array_filter(
            $this->getRestrictions($object, $user),
            static fn (array $restriction): bool => !$restriction['edit']
        ));
    }

    /**
     * @template T
     *
     * @param array<string, T> $values by field alias
     *
     * @return array<string, T> without the fields of the object the user may not view
     */
    public function removeHidden(string $object, array $values, User $user): array
    {
        return array_diff_key($values, array_flip($this->getHiddenFields($object, $user)));
    }

    /**
     * @template T
     *
     * @param array<string, T> $values by field alias
     *
     * @return array<string, T> without the fields of the object the user may not edit, hidden ones included
     */
    public function removeReadOnly(string $object, array $values, User $user): array
    {
        return array_diff_key($values, array_flip($this->getReadOnlyFields($object, $user)));
    }

    /**
     * @param array<string, mixed> $groups fields by group and alias, as an entity with custom fields keeps them
     *
     * @return array<string, mixed> without the fields of the object the user may not view
     */
    public function removeHiddenFromGroups(string $object, array $groups, User $user): array
    {
        $hidden = array_flip($this->getHiddenFields($object, $user));

        return array_map(
            static fn (mixed $fields): mixed => is_array($fields) ? array_diff_key($fields, $hidden) : $fields,
            $groups
        );
    }

    public function reset(): void
    {
        $this->restrictions = [];
    }

    /**
     * @return array<string, array{view: bool, edit: bool}>
     *
     * @throws \InvalidArgumentException when the object has no field permissions, so that a wrong name can't pass for an open field
     */
    private function getRestrictions(string $object, User $user): array
    {
        $this->fieldPermissionObjects->get($object);

        $role = $user->getRole();

        if (!$role instanceof Role || $role->isAdmin() || null === $role->getId()) {
            return [];
        }

        if (!isset($this->restrictions[$role->getId()])) {
            $this->restrictions[$role->getId()] = [];

            foreach ($this->fieldPermissionRepository->findByRole($role) as $permission) {
                $this->restrictions[$role->getId()][$permission->getObject()][$permission->getField()] = [
                    'view' => $permission->canView(),
                    'edit' => $permission->canEdit(),
                ];
            }
        }

        return $this->restrictions[$role->getId()][$object] ?? [];
    }
}
