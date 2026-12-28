<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Unit\FieldPermission;

use JMS\Serializer\Metadata\PropertyMetadata;
use JMS\Serializer\SerializationContext;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\FieldPermission\HiddenFieldExclusionStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HiddenFieldExclusionStrategyTest extends TestCase
{
    /**
     * @param class-string $class
     */
    #[DataProvider('propertyProvider')]
    public function testAPropertyIsLeftOutOnlyWhenItsFieldIsHidden(string $class, string $property, bool $leftOut): void
    {
        $strategy = new HiddenFieldExclusionStrategy(['email', 'name'], ['companyphone', 'score']);

        $this->assertSame($leftOut, $strategy->shouldSkipProperty(new PropertyMetadata($class, $property), SerializationContext::create()));
    }

    /**
     * @return iterable<string, array{class-string, string, bool}>
     */
    public static function propertyProvider(): iterable
    {
        yield 'a hidden field of a contact' => [Lead::class, 'email', true];
        yield 'an open field of a contact' => [Lead::class, 'phone', false];
        yield 'a hidden field of a company, named without its prefix' => [Company::class, 'phone', true];
        yield 'a hidden field of a company, named as its alias' => [Company::class, 'score', true];
        yield 'an open field of a company' => [Company::class, 'city', false];
        yield 'a field of a company that only a contact is kept from' => [Company::class, 'email', false];
        yield 'a property of a contact that only a company is kept from' => [Lead::class, 'score', false];
        yield 'the same name on another entity' => [LeadField::class, 'name', false];
    }
}
