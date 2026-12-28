<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Twig\Extension;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CustomFieldEntityInterface;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\LeadBundle\Twig\Helper\AvatarHelper;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Twig\Attribute\AsTwigFunction;

final readonly class LeadExtension
{
    public function __construct(
        private AvatarHelper $avatarHelper,
        private FieldPermissionChecker $fieldPermissionChecker,
        private UserHelper $userHelper,
    ) {
    }

    /**
     * @see AvatarHelper::getAvatar
     *
     * @return mixed
     */
    #[AsTwigFunction(name: 'leadGetAvatar')]
    public function getAvatar(Lead $lead)
    {
        return $this->avatarHelper->getAvatar($lead);
    }

    /**
     * The fields of a contact or a company by group and alias, without the ones the user who looks at the page may not view.
     * A template that lists contacts or companies reads their values from here instead of from the entity.
     *
     * @return array<string, mixed>
     */
    #[AsTwigFunction(name: 'leadViewableFields')]
    public function getViewableFields(CustomFieldEntityInterface $entity): array
    {
        return $this->fieldPermissionChecker->removeHiddenFromGroups(
            $entity instanceof Company ? CompanyFieldPermissionObject::NAME : ContactFieldPermissionObject::NAME,
            $entity->getFields(),
            $this->userHelper->getUser()
        );
    }
}
