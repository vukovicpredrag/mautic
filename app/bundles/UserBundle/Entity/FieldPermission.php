<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What a role is kept from doing with one field of an object. No row means the role can view and edit the field.
 */
#[ORM\Entity(repositoryClass: FieldPermissionRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\UniqueConstraint(name: 'unique_role_object_field', columns: ['role_id', 'object', 'field'])]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
class FieldPermission
{
    public const string TABLE_NAME = 'role_field_permissions';

    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(name: 'can_edit', type: Types::BOOLEAN)]
    private readonly bool $canEdit;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Role::class)]
        #[ORM\JoinColumn(name: 'role_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        private readonly Role $role,
        #[ORM\Column(type: Types::STRING, length: 50)]
        private readonly string $object,
        #[ORM\Column(type: Types::STRING, length: 191)]
        private readonly string $field,
        #[ORM\Column(name: 'can_view', type: Types::BOOLEAN)]
        private readonly bool $canView,
        bool $canEdit,
    ) {
        // A field that can't be viewed can't be edited either
        $this->canEdit = $canView && $canEdit;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function getObject(): string
    {
        return $this->object;
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function canView(): bool
    {
        return $this->canView;
    }

    public function canEdit(): bool
    {
        return $this->canEdit;
    }
}
