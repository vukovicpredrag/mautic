<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\EventListener;

use Mautic\ApiBundle\Event\PostSerializationContextEvent;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\HiddenFieldExclusionStrategy;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class ApiFieldPermissionSubscriber
{
    public function __construct(
        private FieldPermissionChecker $fieldPermissionChecker,
        private UserHelper $userHelper,
    ) {
    }

    /**
     * Every API response goes through here, so a contact or a company inside another entity is covered too.
     */
    #[AsEventListener]
    public function onPostSerializationContext(PostSerializationContextEvent $event): void
    {
        $user                = $this->userHelper->getUser();
        $hiddenContactFields = $this->fieldPermissionChecker->getHiddenFields(ContactFieldPermissionObject::NAME, $user);
        $hiddenCompanyFields = $this->fieldPermissionChecker->getHiddenFields(CompanyFieldPermissionObject::NAME, $user);

        if ([] === $hiddenContactFields && [] === $hiddenCompanyFields) {
            return;
        }

        $event->getContext()->addExclusionStrategy(new HiddenFieldExclusionStrategy($hiddenContactFields, $hiddenCompanyFields));
    }
}
