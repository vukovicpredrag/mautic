<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\FieldPermission;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A contact as a user may see it. The name, the location and the avatar of a contact are put together from its fields,
 * so they are worked out here from the fields the user may view.
 */
final readonly class ViewableContact
{
    /**
     * The fields a contact keeps as properties of its own and builds its name, location and avatar from.
     */
    private const array IDENTITY_PROPERTIES = ['firstname', 'lastname', 'company', 'email', 'city', 'state', 'country'];

    public function __construct(
        private FieldPermissionChecker $fieldPermissionChecker,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return Lead the contact itself when the user may view all of its fields, a copy without the others when not.
     *              The copy is for reading only and must not be saved.
     */
    public function get(Lead $contact, User $user): Lead
    {
        $hidden = $this->fieldPermissionChecker->getHiddenFields(ContactFieldPermissionObject::NAME, $user);

        if ([] === $hidden) {
            return $contact;
        }

        $copy = clone $contact;
        $copy->setFields($this->fieldPermissionChecker->removeHiddenFromGroups(ContactFieldPermissionObject::NAME, $contact->getFields(), $user));

        foreach (array_intersect(self::IDENTITY_PROPERTIES, $hidden) as $property) {
            new \ReflectionProperty(Lead::class, $property)->setValue($copy, null);
        }

        return $copy;
    }

    /**
     * The name a contact is listed under. A contact whose name the user may not view is named by its ID, so that it
     * doesn't pass for a visitor nobody has identified yet.
     */
    public function getPrimaryIdentifier(Lead $contact, User $user, bool $lastFirst = false): string
    {
        if ($contact->isAnonymous()) {
            return $this->translator->trans('mautic.lead.lead.anonymous');
        }

        $viewable = $this->get($contact, $user);

        if ($viewable->isAnonymous()) {
            return $this->translator->trans('mautic.lead.lead.unnamed', ['%id%' => $contact->getId()]);
        }

        return (string) $viewable->getPrimaryIdentifier($lastFirst);
    }
}
