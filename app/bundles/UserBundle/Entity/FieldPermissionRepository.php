<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<FieldPermission>
 */
final class FieldPermissionRepository extends CommonRepository
{
    /**
     * @return FieldPermission[]
     */
    public function findByRole(Role $role): array
    {
        return $this->findBy(['role' => $role]);
    }

    /**
     * @param string[] $objects
     *
     * @return FieldPermission[]
     */
    public function findByRoleAndObjects(Role $role, array $objects): array
    {
        return [] === $objects ? [] : $this->findBy(['role' => $role, 'object' => $objects]);
    }

    /**
     * @param string[] $objects
     */
    public function deleteByRoleAndObjects(Role $role, array $objects): void
    {
        if ([] === $objects) {
            return;
        }

        $this->createQueryBuilder('fp')
            ->delete()
            ->where('fp.role = :role')
            ->andWhere('fp.object IN (:objects)')
            ->setParameter('role', $role)
            ->setParameter('objects', $objects)
            ->getQuery()
            ->execute();
    }

    public function deleteByField(string $object, string $field): void
    {
        $this->createQueryBuilder('fp')
            ->delete()
            ->where('fp.object = :object')
            ->andWhere('fp.field = :field')
            ->setParameter('object', $object)
            ->setParameter('field', $field)
            ->getQuery()
            ->execute();
    }
}
