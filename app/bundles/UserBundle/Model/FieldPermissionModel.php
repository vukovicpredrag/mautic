<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\UserBundle\Entity\FieldPermission;
use Mautic\UserBundle\Entity\FieldPermissionRepository;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Mautic\UserBundle\FieldPermission\FieldPermissionObjects;

/**
 * Reads and stores what a role may do with the fields of each object that has field permissions.
 */
final readonly class FieldPermissionModel
{
    public function __construct(
        private FieldPermissionRepository $fieldPermissionRepository,
        private FieldPermissionObjects $fieldPermissionObjects,
        private FieldPermissionChecker $fieldPermissionChecker,
        private EntityManagerInterface $entityManager,
        private AuditLogModel $auditLogModel,
        private IpLookupHelper $ipLookupHelper,
    ) {
    }

    /**
     * Every field of every object with what is stored for the role. A field nothing is stored for can be viewed and edited.
     * What is stored for an administrator role is returned too, although it doesn't count while the role is one.
     *
     * @return array<string, array<string, array{view: bool, edit: bool}>> by object name and field alias
     */
    public function getPermissions(Role $role): array
    {
        $stored = [];
        if (null !== $role->getId()) {
            foreach ($this->fieldPermissionRepository->findByRole($role) as $permission) {
                $stored[$permission->getObject()][$permission->getField()] = [
                    'view' => $permission->canView(),
                    'edit' => $permission->canEdit(),
                ];
            }
        }

        $permissions = [];
        foreach ($this->fieldPermissionObjects->all() as $name => $object) {
            $permissions[$name] = [];
            foreach (array_keys($object->getFields()) as $field) {
                $permissions[$name][$field] = $stored[$name][$field] ?? ['view' => true, 'edit' => true];
            }
        }

        return $permissions;
    }

    /**
     * Replaces what is stored for the role. A field that is left out, or can be viewed and edited, is stored as nothing,
     * and a field the object doesn't have, like one that was deleted meanwhile, is skipped.
     *
     * Nothing changes for an administrator role: it is never kept from a field, and what was stored before it became one
     * counts again when it stops being one. What is stored for an object that isn't known right now, like one of a plugin
     * that is turned off, is left as it is too.
     *
     * @param array<string, array<string, array{view?: bool, edit?: bool}>> $permissions by object name and field alias
     *
     * @throws \InvalidArgumentException when an object isn't known
     * @throws \LogicException           when the role hasn't been saved yet
     */
    public function savePermissions(Role $role, array $permissions): void
    {
        if (null === $role->getId()) {
            throw new \LogicException('The role has to be saved before its field permissions.');
        }

        if ($role->isAdmin()) {
            return;
        }

        $restrictions = $this->createRestrictions($role, $permissions);
        $objects      = array_map(strval(...), array_keys($this->fieldPermissionObjects->all()));
        $before       = $this->describe($this->fieldPermissionRepository->findByRoleAndObjects($role, $objects));
        $after        = $this->describe($restrictions);

        if ($before === $after) {
            return;
        }

        $this->entityManager->wrapInTransaction(function () use ($role, $restrictions, $objects): void {
            $this->fieldPermissionRepository->deleteByRoleAndObjects($role, $objects);

            foreach ($restrictions as $restriction) {
                $this->entityManager->persist($restriction);
            }
        });

        $this->fieldPermissionChecker->reset();

        $this->auditLogModel->writeToLog([
            'bundle'    => 'user',
            'object'    => 'role',
            'objectId'  => $role->getId(),
            'action'    => 'update',
            'details'   => ['fieldPermissions' => [$before, $after]],
            'ipAddress' => $this->ipLookupHelper->getIpAddressFromRequest(),
        ]);
    }

    /**
     * Forgets what roles were kept from doing with a field that no longer exists, so that it doesn't pass on to a later
     * field with the same alias.
     */
    public function deleteFieldPermissions(string $object, string $field): void
    {
        $this->fieldPermissionRepository->deleteByField($object, $field);
        $this->fieldPermissionChecker->reset();
    }

    /**
     * @param FieldPermission[] $restrictions
     *
     * @return array<string, array<string, string>> what the role is kept from, by object name and field alias
     */
    private function describe(array $restrictions): array
    {
        $described = [];
        foreach ($restrictions as $restriction) {
            $described[$restriction->getObject()][$restriction->getField()] = $restriction->canView() ? 'view only' : 'hidden';
        }

        ksort($described);
        array_walk($described, static function (array &$fields): void {
            ksort($fields);
        });

        return $described;
    }

    /**
     * @param array<string, array<string, array{view?: bool, edit?: bool}>> $permissions
     *
     * @return FieldPermission[]
     */
    private function createRestrictions(Role $role, array $permissions): array
    {
        $restrictions = [];

        foreach ($permissions as $objectName => $fields) {
            $knownFields = $this->fieldPermissionObjects->get($objectName)->getFields();

            foreach ($fields as $field => $permission) {
                if (!isset($knownFields[$field])) {
                    continue;
                }

                $canView = $permission['view'] ?? true;
                $canEdit = $canView && ($permission['edit'] ?? true);

                if (!$canEdit) {
                    $restrictions[] = new FieldPermission($role, $objectName, (string) $field, $canView, $canEdit);
                }
            }
        }

        return $restrictions;
    }
}
