<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Functional\FieldPermission;

use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Entity\AuditLogRepository;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\UserBundle\Entity\FieldPermissionRepository;
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\RoleRepository;
use Mautic\UserBundle\Model\FieldPermissionModel;
use Mautic\UserBundle\Tests\Traits\CreateEntityTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * The settings of a role list the fields of contacts and companies, with what the role may do with each.
 */
final class RoleFieldPermissionsFunctionalTest extends MauticMysqlTestCase
{
    use CreateEntityTrait;

    private const string CONTACT = ContactFieldPermissionObject::NAME;

    private const string COMPANY = CompanyFieldPermissionObject::NAME;

    public function testANewRoleStartsWithEveryFieldOpenAndStoresWhatItIsKeptFrom(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/new');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#field-permissions-lead'), 'contact fields are listed');
        $this->assertCount(1, $crawler->filter('#field-permissions-company'), 'company fields are listed');
        $this->assertTrue($this->isTicked($crawler, self::CONTACT, 'email', 'view'));
        $this->assertTrue($this->isTicked($crawler, self::CONTACT, 'email', 'edit'));
        $this->assertTrue($this->isTicked($crawler, self::COMPANY, 'companyname', 'view'));

        $form = $crawler->selectButton('role[buttons][apply]')->form();
        $form['role[name]']->setValue('Support');
        $form[$this->getListName(self::CONTACT, 'readOnly')]->setValue('phone');
        // A field that can't be viewed can't be edited, also when it is posted as view only too
        $form[$this->getListName(self::CONTACT, 'hidden')]->setValue('mobile');
        $form[$this->getListName(self::COMPANY, 'hidden')]->setValue('companyemail');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $role = self::getContainer()->get(RoleRepository::class)->findOneBy(['name' => 'Support']);
        $this->assertInstanceOf(Role::class, $role);

        $permissions = self::getContainer()->get(FieldPermissionModel::class)->getPermissions($role);
        $this->assertSame(['view' => true, 'edit' => false], $permissions[self::CONTACT]['phone']);
        $this->assertSame(['view' => false, 'edit' => false], $permissions[self::CONTACT]['mobile']);
        $this->assertSame(['view' => false, 'edit' => false], $permissions[self::COMPANY]['companyemail']);
        $this->assertSame(['view' => true, 'edit' => true], $permissions[self::CONTACT]['email']);
    }

    public function testEditingARoleShowsWhatIsStoredAndReplacesIt(): void
    {
        $role = $this->createRole();
        $this->em->flush();
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false], 'fax' => ['edit' => false]]]);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/edit/'.$role->getId());
        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->isTicked($crawler, self::CONTACT, 'phone', 'view'));
        $this->assertFalse($this->isTicked($crawler, self::CONTACT, 'phone', 'edit'));
        $this->assertTrue($this->isTicked($crawler, self::CONTACT, 'fax', 'view'));
        $this->assertFalse($this->isTicked($crawler, self::CONTACT, 'fax', 'edit'));
        $this->assertTrue($this->isTicked($crawler, self::CONTACT, 'mobile', 'view'));

        $form = $crawler->selectButton('role[buttons][apply]')->form();
        $this->assertSame('phone', $form[$this->getListName(self::CONTACT, 'hidden')]->getValue());
        $this->assertSame('fax', $form[$this->getListName(self::CONTACT, 'readOnly')]->getValue());

        $form[$this->getListName(self::CONTACT, 'hidden')]->setValue('');
        $form[$this->getListName(self::CONTACT, 'readOnly')]->setValue('mobile');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $permissions = self::getContainer()->get(FieldPermissionModel::class)->getPermissions($role);
        $this->assertSame(['view' => true, 'edit' => true], $permissions[self::CONTACT]['phone']);
        $this->assertSame(['view' => true, 'edit' => true], $permissions[self::CONTACT]['fax']);
        $this->assertSame(['view' => true, 'edit' => false], $permissions[self::CONTACT]['mobile']);

        $logged  = $this->getContainer()->get(AuditLogRepository::class)->findBy(['bundle' => 'user', 'object' => 'role', 'objectId' => $role->getId()], ['id' => 'DESC']);
        $changes = array_column(array_map(static fn (AuditLog $log): array => $log->getDetails(), $logged), 'fieldPermissions');
        $this->assertSame(
            [[self::CONTACT => ['fax' => 'view only', 'phone' => 'hidden']], [self::CONTACT => ['mobile' => 'view only']]],
            $changes[0],
            'the change is in the audit log'
        );
    }

    public function testSavingARoleWithoutAChangeLogsNothingAboutItsFields(): void
    {
        $role = $this->createRole();
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/edit/'.$role->getId());
        $this->client->submit($crawler->selectButton('role[buttons][apply]')->form());
        $this->assertResponseIsSuccessful();

        $logged  = $this->getContainer()->get(AuditLogRepository::class)->findBy(['bundle' => 'user', 'object' => 'role', 'objectId' => $role->getId()]);
        $changes = array_column(array_map(static fn (AuditLog $log): array => $log->getDetails(), $logged), 'fieldPermissions');
        $this->assertSame([], $changes);
    }

    /**
     * Only what the role is kept from is posted, so a field the form doesn't know about, like one created while the
     * form was open, stays open. A field that was deleted meanwhile is no reason to refuse the role.
     */
    public function testAFieldThePostDoesNotMentionStaysOpenAndAnUnknownOneIsIgnored(): void
    {
        $role = $this->createRole();
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/edit/'.$role->getId());
        $form    = $crawler->selectButton('role[buttons][apply]')->form();
        $form[$this->getListName(self::CONTACT, 'hidden')]->setValue('deleted_meanwhile, phone');
        $form->remove($this->getListName(self::COMPANY, 'hidden'));
        $form->remove($this->getListName(self::COMPANY, 'readOnly'));
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $permissions = self::getContainer()->get(FieldPermissionModel::class)->getPermissions($role);
        $this->assertFalse($permissions[self::CONTACT]['phone']['view']);
        $this->assertSame(
            [],
            array_filter($permissions[self::COMPANY], static fn (array $permission): bool => !$permission['view'] || !$permission['edit']),
            'no company field is restricted'
        );
        $this->assertCount(1, self::getContainer()->get(FieldPermissionRepository::class)->findByRole($role));
    }

    /**
     * The checkboxes are for the screen only: the request stays the same size however many fields there are.
     */
    public function testTheCheckboxesOfTheFieldsAreNotPosted(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/new');

        $this->assertGreaterThan(50, $crawler->filter('#roleFieldPermissions input[type="checkbox"]')->count());
        $this->assertCount(0, $crawler->filter('#roleFieldPermissions input[type="checkbox"][name]'));
        $this->assertCount(4, $crawler->filter('#roleFieldPermissions input[type="hidden"][name]'));
    }

    public function testTurningFullAccessOnAndOffAgainKeepsWhatTheRoleWasKeptFrom(): void
    {
        $role = $this->createRole();
        $this->em->flush();
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/edit/'.$role->getId());
        $form    = $crawler->selectButton('role[buttons][apply]')->form();
        $form['role[isAdmin]']->setValue('1');
        // Whatever the lists hold while the role is switched over
        $form[$this->getListName(self::CONTACT, 'hidden')]->setValue('');
        $crawler = $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, self::getContainer()->get(FieldPermissionRepository::class)->findByRole($role));
        $this->assertFalse($this->isTicked($crawler, self::CONTACT, 'phone', 'view'), 'the settings still show it');

        $form = $crawler->selectButton('role[buttons][apply]')->form();
        $form['role[isAdmin]']->setValue('0');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->assertFalse(self::getContainer()->get(FieldPermissionModel::class)->getPermissions($role)[self::CONTACT]['phone']['view']);
    }

    public function testAUserWhoMayOnlyViewRolesCanNotChangeFieldPermissions(): void
    {
        $viewerRole = $this->createRole();
        $viewerRole->setName('Role viewer');
        $permission = new Permission();
        $permission->setBundle('user');
        $permission->setName('roles');
        $permission->setBitwise(4);
        $permission->setRole($viewerRole);
        $this->em->persist($permission);
        $viewer = $this->createUser($viewerRole, 'role-viewer@example.com');
        $role   = $this->createRole();
        $this->em->flush();
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);

        $this->loginUser($viewer);
        $this->client->request(Request::METHOD_POST, '/s/roles/edit/'.$role->getId(), ['role' => ['name' => 'Role', 'fieldPermissions' => [self::CONTACT => ['hidden' => '']]]]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertCount(1, self::getContainer()->get(FieldPermissionRepository::class)->findByRole($role));
    }

    public function testAListThatIsNotTextIsRefused(): void
    {
        $role = $this->createRole();
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/edit/'.$role->getId());
        $values  = $crawler->selectButton('role[buttons][apply]')->form()->getPhpValues();
        $values['role']['fieldPermissions'][self::CONTACT]['hidden'] = ['phone'];
        $this->client->request(Request::METHOD_POST, '/s/roles/edit/'.$role->getId(), $values);

        $this->assertResponseIsSuccessful();
        $this->assertSame([], self::getContainer()->get(FieldPermissionRepository::class)->findByRole($role));
    }

    public function testACloneStartsWithTheFieldPermissionsOfTheOriginal(): void
    {
        $role = $this->createRole();
        $this->em->flush();
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/roles/clone/'.$role->getId());
        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->isTicked($crawler, self::CONTACT, 'phone', 'view'));

        $form = $crawler->selectButton('role[buttons][apply]')->form();
        $form['role[name]']->setValue('Cloned role');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $clone = self::getContainer()->get(RoleRepository::class)->findOneBy(['name' => 'Cloned role']);
        $this->assertInstanceOf(Role::class, $clone);
        $this->assertSame(
            ['view' => false, 'edit' => false],
            self::getContainer()->get(FieldPermissionModel::class)->getPermissions($clone)[self::CONTACT]['phone']
        );
    }

    private function isTicked(Crawler $crawler, string $object, string $field, string $permission): bool
    {
        $checkbox = $crawler->filter(sprintf('#field-permissions-%s input[data-field="%s"][data-field-permission="%s"]', $object, $field, $permission));
        $this->assertCount(1, $checkbox);

        return null !== $checkbox->attr('checked');
    }

    private function getListName(string $object, string $list): string
    {
        return sprintf('role[fieldPermissions][%s][%s]', $object, $list);
    }
}
