<?php

declare(strict_types=1);

namespace Mautic\UserBundle\FieldPermission;

/**
 * An object whose fields a role can be kept from viewing or editing, such as a contact or a company.
 * A FieldPermissionObjectProviderInterface service makes it known.
 */
interface FieldPermissionObjectInterface
{
    /**
     * The key the permissions of the object are stored and checked under, such as "lead". At most 50 characters:
     * letters, digits, underscores, hyphens and colons, starting with a letter, a digit or an underscore.
     */
    public function getName(): string;

    /**
     * Translation key of the name shown in the settings of a role.
     */
    public function getLabel(): string;

    /**
     * @return array<string, string> the label of every field of the object by its alias. An alias follows the same
     *                               rules as the name of the object, with at most 191 characters.
     */
    public function getFields(): array;
}
