<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Functional\FieldPermission;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\UserBundle\Entity\FieldPermission;
use Mautic\UserBundle\Entity\FieldPermissionRepository;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\FieldPermission\FieldPermissionChecker;
use Mautic\UserBundle\FieldPermission\FieldPermissionObjects;
use Mautic\UserBundle\Model\FieldPermissionModel;
use Mautic\UserBundle\Tests\Traits\CreateEntityTrait;

final class FieldPermissionFunctionalTest extends MauticMysqlTestCase
{
    use CreateEntityTrait;

    private const string CONTACT = ContactFieldPermissionObject::NAME;

    private const string COMPANY = CompanyFieldPermissionObject::NAME;

    public function testContactsAndCompaniesComeWithFieldPermissions(): void
    {
        $objects = self::getContainer()->get(FieldPermissionObjects::class);

        $this->assertSame([self::CONTACT, self::COMPANY], array_keys($objects->all()));
        $this->assertSame('Email', $objects->get(self::CONTACT)->getFields()['email']);
        $this->assertArrayHasKey('companyname', $objects->get(self::COMPANY)->getFields());
        $this->assertArrayNotHasKey('companyname', $objects->get(self::CONTACT)->getFields());
    }

    public function testARoleCanViewAndEditEveryFieldUntilItIsKeptFromOne(): void
    {
        $role = $this->createSavedRole();
        $user = $this->createUser($role);

        $permissions = $this->getModel()->getPermissions($role);

        $this->assertSame(['view' => true, 'edit' => true], $permissions[self::CONTACT]['email']);
        $this->assertSame(['view' => true, 'edit' => true], $permissions[self::COMPANY]['companyname']);
        $this->assertTrue($this->getChecker()->canView(self::CONTACT, 'email', $user));
        $this->assertTrue($this->getChecker()->canEdit(self::CONTACT, 'email', $user));
        $this->assertSame([], $this->getChecker()->getHiddenFields(self::CONTACT, $user));
        $this->assertSame([], $this->getChecker()->getReadOnlyFields(self::CONTACT, $user));
    }

    public function testOnlyWhatARoleIsKeptFromIsStored(): void
    {
        $role = $this->createSavedRole();
        $user = $this->createUser($role);

        $this->getModel()->savePermissions($role, [
            self::CONTACT => [
                'email'     => ['view' => true, 'edit' => true],
                'phone'     => ['view' => true, 'edit' => false],
                // A field that can't be viewed can't be edited, whatever is asked for
                'mobile'    => ['view' => false, 'edit' => true],
                'firstname' => [],
            ],
            self::COMPANY => [
                'companyemail' => ['view' => false],
            ],
        ]);

        $this->assertCount(3, $this->getRepository()->findByRole($role));

        $permissions = $this->getModel()->getPermissions($role);
        $this->assertSame(['view' => true, 'edit' => true], $permissions[self::CONTACT]['email']);
        $this->assertSame(['view' => true, 'edit' => false], $permissions[self::CONTACT]['phone']);
        $this->assertSame(['view' => false, 'edit' => false], $permissions[self::CONTACT]['mobile']);
        $this->assertSame(['view' => true, 'edit' => true], $permissions[self::CONTACT]['firstname']);
        $this->assertSame(['view' => false, 'edit' => false], $permissions[self::COMPANY]['companyemail']);

        $checker = $this->getChecker();
        $this->assertTrue($checker->canView(self::CONTACT, 'phone', $user));
        $this->assertFalse($checker->canEdit(self::CONTACT, 'phone', $user));
        $this->assertFalse($checker->canView(self::CONTACT, 'mobile', $user));
        $this->assertFalse($checker->canEdit(self::CONTACT, 'mobile', $user));
        $this->assertSame(['mobile'], $checker->getHiddenFields(self::CONTACT, $user));
        $this->assertEqualsCanonicalizing(['phone', 'mobile'], $checker->getReadOnlyFields(self::CONTACT, $user));
        $this->assertSame(['companyemail'], $checker->getHiddenFields(self::COMPANY, $user));
        // The same alias on another object is a different field
        $this->assertTrue($checker->canView(self::COMPANY, 'phone', $user));
    }

    public function testSavingAgainReplacesWhatWasStored(): void
    {
        $role = $this->createSavedRole();
        $user = $this->createUser($role);

        $this->getModel()->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);
        $this->assertFalse($this->getChecker()->canView(self::CONTACT, 'phone', $user));

        $this->getModel()->savePermissions($role, [self::CONTACT => ['mobile' => ['edit' => false]]]);

        $this->assertTrue($this->getChecker()->canView(self::CONTACT, 'phone', $user), 'the field is open again');
        $this->assertFalse($this->getChecker()->canEdit(self::CONTACT, 'mobile', $user));
        $this->assertCount(1, $this->getRepository()->findByRole($role));
    }

    public function testAnotherRoleIsNotKeptFromTheField(): void
    {
        $restricted = $this->createSavedRole();
        $other      = $this->createSavedRole();

        $this->getModel()->savePermissions($restricted, [self::CONTACT => ['phone' => ['view' => false]]]);

        $this->assertFalse($this->getChecker()->canView(self::CONTACT, 'phone', $this->createUser($restricted)));
        $this->assertTrue($this->getChecker()->canView(self::CONTACT, 'phone', $this->createUser($other, 'other@example.com')));
    }

    public function testAnAdministratorIsNeverKeptFromAFieldAndKeepsWhatWasStored(): void
    {
        $role = $this->createSavedRole();
        $user = $this->createUser($role);
        $this->getModel()->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);

        $role->setIsAdmin(true);
        $this->em->persist($role);
        $this->em->flush();

        $this->assertTrue($this->getChecker()->canView(self::CONTACT, 'phone', $user), 'what is stored doesn\'t count for an administrator');

        // Saving the role while it is an administrator one changes nothing, whatever the form posts
        $this->getModel()->savePermissions($role, []);
        $this->getModel()->savePermissions($role, [self::CONTACT => ['mobile' => ['view' => false]]]);
        $this->assertCount(1, $this->getRepository()->findByRole($role));
        $this->assertFalse($this->getModel()->getPermissions($role)[self::CONTACT]['phone']['view'], 'the settings still show it');

        $role->setIsAdmin(false);
        $this->em->persist($role);
        $this->em->flush();

        $this->assertFalse($this->getChecker()->canView(self::CONTACT, 'phone', $user), 'and it counts again when the role stops being one');
        $this->assertTrue($this->getChecker()->canView(self::CONTACT, 'mobile', $user));
    }

    /**
     * The checker never looks at who is logged in: the caller names the user, as a job that runs later for somebody has to.
     */
    public function testTheUserThatIsPassedIsCheckedAndNotTheOneLoggedIn(): void
    {
        $role = $this->createSavedRole();
        $user = $this->createUser($role);
        $this->em->flush();
        $this->getModel()->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);

        // The administrator the test starts with is logged in
        $this->assertFalse($this->getChecker()->canView(self::CONTACT, 'phone', $user));

        $this->loginUser($user);
        $administrator = $this->getContainer()->get(\Mautic\UserBundle\Entity\UserRepository::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $administrator);

        $this->assertTrue($this->getChecker()->canView(self::CONTACT, 'phone', $administrator));
    }

    public function testAUserWithoutARoleIsNotKeptFromAnything(): void
    {
        $role = $this->createSavedRole();
        $this->getModel()->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);

        $this->assertTrue($this->getChecker()->canView(self::CONTACT, 'phone', new User(true)));
        $this->assertTrue($this->getChecker()->canEdit(self::CONTACT, 'phone', new User(true)));
    }

    public function testCheckingAnObjectWithoutFieldPermissionsIsRefused(): void
    {
        $user = $this->createUser($this->createSavedRole());

        // "contact" is not what contacts are stored under, and a wrong name must not pass for an open field
        $this->expectException(\InvalidArgumentException::class);

        $this->getChecker()->canView('contact', 'email', $user);
    }

    /**
     * Like the object of a plugin that is turned off while the role is saved.
     */
    public function testWhatIsStoredForAnObjectThatIsNotKnownRightNowIsKept(): void
    {
        $role = $this->createSavedRole();
        $this->em->persist(new FieldPermission($role, 'custom_object:ticket', 'customer', false, false));
        $this->em->flush();

        $this->getModel()->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);
        $this->getModel()->savePermissions($role, []);

        $stored = $this->getRepository()->findByRole($role);
        $this->assertCount(1, $stored);
        $this->assertSame('custom_object:ticket', $stored[0]->getObject());
    }

    public function testAnUnknownObjectIsRefused(): void
    {
        $role = $this->createSavedRole();

        $this->expectException(\InvalidArgumentException::class);

        $this->getModel()->savePermissions($role, ['invoice' => ['total' => ['view' => false]]]);
    }

    /**
     * A field can be deleted between the moment the settings were opened and the moment they are saved.
     */
    public function testAFieldTheObjectDoesNotHaveIsSkipped(): void
    {
        $role = $this->createSavedRole();

        $this->getModel()->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false], 'no_such_field' => ['view' => false]]]);

        $stored = $this->getRepository()->findByRole($role);
        $this->assertCount(1, $stored);
        $this->assertSame('phone', $stored[0]->getField());
    }

    public function testARoleThatIsNotSavedYetIsRefused(): void
    {
        $this->expectException(\LogicException::class);

        $this->getModel()->savePermissions(new Role(), []);
    }

    public function testDeletingTheRoleDeletesWhatWasStoredForIt(): void
    {
        $role = $this->createSavedRole();
        $this->getModel()->savePermissions($role, [self::CONTACT => ['phone' => ['view' => false]]]);

        $this->em->remove($role);
        $this->em->flush();

        $this->assertSame(0, $this->getRepository()->count([]));
    }

    private function createSavedRole(): Role
    {
        $role = $this->createRole();
        $this->em->flush();

        return $role;
    }

    private function getModel(): FieldPermissionModel
    {
        return self::getContainer()->get(FieldPermissionModel::class);
    }

    private function getChecker(): FieldPermissionChecker
    {
        return self::getContainer()->get(FieldPermissionChecker::class);
    }

    private function getRepository(): FieldPermissionRepository
    {
        return self::getContainer()->get(FieldPermissionRepository::class);
    }
}
