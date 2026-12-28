<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\FieldPermission;

use JMS\Serializer\Context;
use JMS\Serializer\Exclusion\ExclusionStrategyInterface;
use JMS\Serializer\Metadata\ClassMetadata;
use JMS\Serializer\Metadata\PropertyMetadata;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Leaves the fields a contact or a company keeps as properties of its own, like the email, out of an API response
 * for a user who may not view them.
 */
#[Exclude]
final readonly class HiddenFieldExclusionStrategy implements ExclusionStrategyInterface
{
    /**
     * @param string[] $hiddenContactFields aliases
     * @param string[] $hiddenCompanyFields aliases
     */
    public function __construct(
        private array $hiddenContactFields,
        private array $hiddenCompanyFields,
    ) {
    }

    public function shouldSkipClass(ClassMetadata $metadata, Context $context): bool
    {
        return false;
    }

    public function shouldSkipProperty(PropertyMetadata $property, Context $context): bool
    {
        if (is_a($property->class, Lead::class, true)) {
            return in_array($property->name, $this->hiddenContactFields, true);
        }

        if (is_a($property->class, Company::class, true)) {
            // A company names its properties without the prefix their fields have
            return in_array(Company::FIELD_ALIAS.$property->name, $this->hiddenCompanyFields, true)
                || in_array($property->name, $this->hiddenCompanyFields, true);
        }

        return false;
    }
}
