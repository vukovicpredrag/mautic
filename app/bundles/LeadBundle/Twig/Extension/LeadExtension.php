<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Twig\Extension;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CustomFieldEntityInterface;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ViewableContact;
use Mautic\LeadBundle\Twig\Helper\AvatarHelper;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Twig\Attribute\AsTwigFunction;

/**
 * What these functions return is for the user who looks at the page, so a field that user may not view is left out of it.
 */
final readonly class LeadExtension
{
    public function __construct(
        private AvatarHelper $avatarHelper,
        private FieldPermissionChecker $fieldPermissionChecker,
        private ViewableContact $viewableContact,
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
        return $this->avatarHelper->getAvatar($this->viewableContact->get($lead, $this->userHelper->getUser()));
    }

    /**
     * The fields of a contact or a company by group and alias.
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

    /**
     * The name a contact is listed under, already translated when it is a label and not a name.
     */
    #[AsTwigFunction(name: 'leadPrimaryIdentifier')]
    public function getPrimaryIdentifier(Lead $lead, bool $lastFirst = false): string
    {
        return $this->viewableContact->getPrimaryIdentifier($lead, $this->userHelper->getUser(), $lastFirst);
    }

    #[AsTwigFunction(name: 'leadSecondaryIdentifier')]
    public function getSecondaryIdentifier(Lead $lead): string
    {
        return $this->viewableContact->get($lead, $this->userHelper->getUser())->getSecondaryIdentifier();
    }

    #[AsTwigFunction(name: 'leadLocation')]
    public function getLocation(Lead $lead): string
    {
        return $this->viewableContact->get($lead, $this->userHelper->getUser())->getLocation();
    }
}
