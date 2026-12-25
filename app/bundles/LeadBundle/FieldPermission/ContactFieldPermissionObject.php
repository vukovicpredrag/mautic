<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\FieldPermission;

use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\UserBundle\FieldPermission\FieldPermissionObjectInterface;

final readonly class ContactFieldPermissionObject implements FieldPermissionObjectInterface
{
    public const string NAME = 'lead';

    public function __construct(
        private LeadFieldRepository $leadFieldRepository,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getLabel(): string
    {
        return 'mautic.lead.contact';
    }

    public function getFields(): array
    {
        return $this->leadFieldRepository->getFieldLabels(self::NAME);
    }
}
