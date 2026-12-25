<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Functional\FieldPermission;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\UserBundle\Entity\FieldPermission;
use Mautic\UserBundle\Entity\FieldPermissionRepository;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Mautic\UserBundle\Model\FieldPermissionModel;
use Mautic\UserBundle\Tests\Traits\CreateEntityTrait;
use Symfony\Component\HttpFoundation\Request;

final class CustomFieldPermissionFunctionalTest extends MauticMysqlTestCase
{
    use CreateEntityTrait;

    private const string CONTACT = ContactFieldPermissionObject::NAME;

    // Creating a field changes the contact table, which ends the transaction the cleanup would roll back
    protected $useCleanupRollback = false;

    public function testDeletingAFieldDeletesWhatWasStoredForIt(): void
    {
        $field = new LeadField();
        $field->setLabel('Customer tier');
        $field->setAlias('customer_tier');
        $field->setType('text');
        $field->setObject(self::CONTACT);
        $fieldModel = self::getContainer()->get(FieldModel::class);
        $fieldModel->saveEntity($field);

        $role = $this->createRole();
        $this->em->flush();
        $user = $this->createUser($role);
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [self::CONTACT => ['customer_tier' => ['view' => false], 'phone' => ['view' => false]]]);
        $this->assertFalse(self::getContainer()->get(FieldPermissionChecker::class)->canView(self::CONTACT, 'customer_tier', $user));

        $fieldModel->deleteEntity($field);

        $stored = array_map(static fn (FieldPermission $permission): string => $permission->getField(), self::getContainer()->get(FieldPermissionRepository::class)->findByRole($role));
        $this->assertSame(['phone'], $stored);
        $this->assertTrue(self::getContainer()->get(FieldPermissionChecker::class)->canView(self::CONTACT, 'customer_tier', $user), 'a later field with the same alias starts open');
    }

    public function testTheLabelOfAFieldIsEscapedInTheSettingsOfARole(): void
    {
        $field = new LeadField();
        $field->setLabel('Tier"><img src=x onerror=alert(1)>');
        $field->setAlias('escaped_tier');
        $field->setType('text');
        $field->setObject(self::CONTACT);
        self::getContainer()->get(FieldModel::class)->saveEntity($field);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/new');
        $this->assertResponseIsSuccessful();

        $checkbox = $crawler->filter('#field-permissions-lead input[data-field="escaped_tier"][data-field-permission="view"]');
        $this->assertCount(1, $checkbox);
        $this->assertSame('View Tier"><img src=x onerror=alert(1)>', $checkbox->attr('aria-label'));
        $this->assertCount(0, $crawler->filter('#field-permissions-lead img'), 'the label adds no markup');
    }
}
