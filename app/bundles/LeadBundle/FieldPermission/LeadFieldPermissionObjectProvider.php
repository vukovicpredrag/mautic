<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\FieldPermission;

use Mautic\UserBundle\FieldPermission\FieldPermissionObjectProviderInterface;

final readonly class LeadFieldPermissionObjectProvider implements FieldPermissionObjectProviderInterface
{
    public function __construct(
        private ContactFieldPermissionObject $contacts,
        private CompanyFieldPermissionObject $companies,
    ) {
    }

    public function getObjects(): iterable
    {
        yield $this->contacts;
        yield $this->companies;
    }
}
