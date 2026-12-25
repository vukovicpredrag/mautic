<?php

declare(strict_types=1);

namespace Mautic\UserBundle\FieldPermission;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Makes objects with field permissions known. Contacts and companies come with Mautic. A plugin adds its own objects,
 * also ones its users define while Mautic runs, by implementing this interface in a service.
 */
#[AutoconfigureTag(name: self::TAG)]
interface FieldPermissionObjectProviderInterface
{
    public const string TAG = 'mautic.field_permission_object_provider';

    /**
     * @return iterable<FieldPermissionObjectInterface>
     */
    public function getObjects(): iterable;
}
