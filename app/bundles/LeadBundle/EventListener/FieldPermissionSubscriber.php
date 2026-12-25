<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\EventListener;

use Mautic\CoreBundle\Event\EntityPostDelete;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\UserBundle\Model\FieldPermissionModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class FieldPermissionSubscriber
{
    public function __construct(
        private FieldPermissionModel $fieldPermissionModel,
    ) {
    }

    /**
     * What roles were kept from doing with a deleted field must not pass on to a later field with the same alias.
     */
    #[AsEventListener]
    public function onFieldPostDelete(EntityPostDelete $event): void
    {
        $field = $event->getEntity();
        if (!$field instanceof LeadField) {
            return;
        }

        $this->fieldPermissionModel->deleteFieldPermissions((string) $field->getObject(), (string) $field->getAlias());
    }
}
