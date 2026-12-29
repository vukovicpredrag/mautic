<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\EventListener;

use Mautic\CoreBundle\Event\EntityPostDelete;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Event\ImportMappingEvent;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Mautic\UserBundle\Model\FieldPermissionModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class FieldPermissionSubscriber
{
    public function __construct(
        private FieldPermissionModel $fieldPermissionModel,
        private FieldPermissionChecker $fieldPermissionChecker,
        private UserHelper $userHelper,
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

    /**
     * A column of an imported file can only be matched with a field the user may edit.
     * Runs after the listeners that list the fields.
     */
    #[AsEventListener(priority: -10)]
    public function onImportMapping(ImportMappingEvent $event): void
    {
        $user     = $this->userHelper->getUser();
        $readOnly = array_flip([
            ...$this->fieldPermissionChecker->getReadOnlyFields(ContactFieldPermissionObject::NAME, $user),
            ...$this->fieldPermissionChecker->getReadOnlyFields(CompanyFieldPermissionObject::NAME, $user),
        ]);

        foreach ($event->fields as $group => $fields) {
            if (is_array($fields)) {
                $event->fields[$group] = array_diff_key($fields, $readOnly);
            }
        }
    }
}
