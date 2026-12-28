<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\FieldPermission;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyRepository;
use Mautic\LeadBundle\Entity\ContactExportScheduler;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\LeadBundle\Model\ContactExportSchedulerModel;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\FieldPermissionModel;
use Mautic\UserBundle\Model\RoleModel;
use Mautic\UserBundle\Tests\Traits\CreateEntityTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * The role in these tests may not view the position of a contact and the phone of a company,
 * and may view but not edit the phone of a contact and the city of a company.
 */
final class FieldPermissionEnforcementFunctionalTest extends MauticMysqlTestCase
{
    use CreateEntityTrait;

    private const string PASSWORD = 'Maut1cR0cks!';

    protected function setUp(): void
    {
        $this->configParams['api_enabled']           = true;
        $this->configParams['api_enable_basic_auth'] = true;
        // The list is exported right away, the test of the scheduled export makes its file itself
        $this->configParams['contact_export_in_background'] = false;
        $this->configParams['contact_columns']              = ['name', 'email', 'position', 'phone'];
        $this->configParams['company_columns']              = ['companyname', 'companyphone', 'companycity'];

        parent::setUp();
    }

    public function testTheContactPageLeavesOutAFieldTheRoleMayNotView(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/contacts/view/'.$contact->getId());

        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('555-0100', $content);
        $this->assertStringNotContainsString('Head of Secrets', $content);
    }

    public function testAnAdministratorStillSeesEveryFieldOfTheContact(): void
    {
        $contact = $this->createContact();
        $this->restrictRole($this->createSavedRole());

        $this->client->request(Request::METHOD_GET, '/s/contacts/view/'.$contact->getId());

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Head of Secrets', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param string[] $hidden
     * @param string[] $shown
     * @param string[] $notShown
     */
    #[DataProvider('hiddenNameProvider')]
    public function testAContactIsNamedOnlyByWhatTheRoleMayView(array $hidden, array $shown, array $notShown): void
    {
        $contact = $this->createContact();
        // Names no country, state or timezone of the form has, so that finding one means the contact gave it away
        $contact->setFirstname('Xanthe');
        $contact->setLastname('Santos');
        $contact->setCompany('Acme Corp');
        $contact->setCity('Quillota');
        $this->em->persist($contact);
        $this->em->flush();

        $role = $this->createSavedRole();
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [
            ContactFieldPermissionObject::NAME => array_fill_keys($hidden, ['view' => false]),
        ]);
        $this->loginUserOfRole($role);

        $pages = [
            '/s/contacts/view/'.$contact->getId(),
            '/s/contacts/edit/'.$contact->getId(),
            '/s/contacts?view=list',
            '/s/contacts?view=grid',
        ];

        foreach ($pages as $page) {
            $this->client->request(Request::METHOD_GET, $page);
            $this->assertResponseIsSuccessful($page);
            $content = (string) $this->client->getResponse()->getContent();

            foreach ($shown as $text) {
                $this->assertStringContainsString(str_replace('%id%', (string) $contact->getId(), $text), $content, $page);
            }

            foreach ($notShown as $text) {
                $this->assertStringNotContainsString($text, $content, $page);
            }
        }
    }

    /**
     * @return iterable<string, array{string[], string[], string[]}>
     */
    public static function hiddenNameProvider(): iterable
    {
        yield 'the last name is hidden' => [['lastname'], ['Xanthe'], ['Santos']];
        yield 'the name is hidden, the company names the contact' => [['firstname', 'lastname'], ['Acme Corp'], ['Xanthe', 'Santos']];
        yield 'all that names a contact is hidden' => [
            ['firstname', 'lastname', 'company', 'email'],
            ['Contact #%id%'],
            ['Xanthe', 'Santos', 'Acme Corp', 'maria@example.com'],
        ];
        yield 'the city is hidden' => [['city'], ['Xanthe Santos'], ['Quillota']];
    }

    public function testTheContactFormShowsNoHiddenFieldAndLocksAViewOnlyOne(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/edit/'.$contact->getId());

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[name="lead[position]"]'));
        $this->assertStringNotContainsString('Head of Secrets', (string) $this->client->getResponse()->getContent());
        $this->assertSame('disabled', $crawler->filter('[name="lead[phone]"]')->attr('disabled'));
        $this->assertNull($crawler->filter('[name="lead[firstname]"]')->attr('disabled'));
    }

    public function testSavingTheContactFormChangesOnlyWhatTheRoleMayEdit(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/edit/'.$contact->getId());
        $form    = $crawler->selectButton('lead[buttons][save]')->form();
        $values  = $form->getPhpValues();

        $values['lead']['firstname'] = 'Renamed';
        // The locked field is not sent by a browser, so the request is made by hand
        $values['lead']['phone']     = '555-9999';

        $this->client->request($form->getMethod(), $form->getUri(), $values);

        $this->assertResponseIsSuccessful();
        $saved = $this->reloadContact($contact);
        $this->assertSame('Renamed', $saved->getFirstname());
        $this->assertSame('Head of Secrets', $saved->getPosition());
        $this->assertSame('555-0100', $saved->getPhone());
    }

    public function testTheContactFormSavesNothingWhenAHiddenFieldIsSentWithIt(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/edit/'.$contact->getId());
        $form    = $crawler->selectButton('lead[buttons][save]')->form();
        $values  = $form->getPhpValues();

        $values['lead']['firstname'] = 'Renamed';
        $values['lead']['position']  = 'Overwritten';

        $this->client->request($form->getMethod(), $form->getUri(), $values);

        $saved = $this->reloadContact($contact);
        $this->assertSame('Maria', $saved->getFirstname());
        $this->assertSame('Head of Secrets', $saved->getPosition());
    }

    public function testTheContactListLeavesOutAColumnTheRoleMayNotView(): void
    {
        $this->createContact();
        $this->loginRestrictedUser();

        foreach (['list', 'grid'] as $view) {
            $this->client->request(Request::METHOD_GET, '/s/contacts?view='.$view);

            $this->assertResponseIsSuccessful();
            $content = (string) $this->client->getResponse()->getContent();
            $this->assertStringContainsString('Maria', $content, $view);
            $this->assertStringNotContainsString('Head of Secrets', $content, $view);
        }

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?view=list');
        $this->assertStringContainsString('555-0100', $crawler->filter('#leadTable')->text());
        $this->assertCount(0, $crawler->filter('#leadTable th.col-lead-position'));
    }

    public function testTheCompanyListLeavesOutAColumnTheRoleMayNotView(): void
    {
        $this->createCompany();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/companies');

        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Lisbon', $content);
        $this->assertStringNotContainsString('555-0200', $content);
    }

    public function testTheGlobalSearchLeavesOutAFieldTheRoleMayNotView(): void
    {
        $this->createContact();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search=Maria', [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);

        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Maria', $content);
        $this->assertStringNotContainsString('Head of Secrets', $content);
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('contactQueryProvider')]
    public function testAHiddenFieldFindsAndOrdersNoContactsInTheApi(array $query, bool $restricted, int $found): void
    {
        $this->createContact();
        if ($restricted) {
            $this->loginRestrictedUser();
        }

        $this->client->request(Request::METHOD_GET, '/api/contacts', $query);

        $this->assertResponseIsSuccessful();
        $contacts = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['contacts'];
        $this->assertCount($found, $contacts);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, int}>
     */
    public static function contactQueryProvider(): iterable
    {
        $where = ['where' => [['col' => 'position', 'expr' => 'eq', 'val' => 'Head of Secrets']]];

        yield 'an administrator searches by the field' => [['search' => 'position:"Head of Secrets"'], false, 1];
        yield 'the role searches by the field' => [['search' => 'position:"Head of Secrets"'], true, 0];
        yield 'the role searches for all but the value of the field' => [['search' => '!position:"Head of Secrets"'], true, 0];
        yield 'the role searches for the value of the field' => [['search' => 'Secrets'], true, 0];
        yield 'the role searches by a field it may only view' => [['search' => 'phone:555-0100'], true, 1];
        yield 'an administrator filters on the field' => [$where, false, 1];
        yield 'the role filters on the field' => [$where, true, 0];
        yield 'the role filters on the field inside a group' => [['where' => [['expr' => 'orX', 'val' => $where['where']]]], true, 0];
        yield 'the role orders by the field' => [['orderBy' => 'position'], true, 1];
    }

    public function testAHiddenFieldFindsNoCompaniesInTheApi(): void
    {
        $this->createCompany();
        $this->loginRestrictedUser();

        foreach (['companyphone:555-0200' => 0, 'companycity:Lisbon' => 1] as $search => $found) {
            $this->client->request(Request::METHOD_GET, '/api/companies', ['search' => $search]);

            $this->assertResponseIsSuccessful();
            $this->assertCount($found, json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['companies'], $search);
        }
    }

    public function testTheApiLeavesOutAFieldTheRoleMayNotView(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/api/contacts/'.$contact->getId());

        $this->assertResponseIsSuccessful();
        $fields = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['contact']['fields'];
        $this->assertArrayNotHasKey('position', $fields['core']);
        $this->assertArrayNotHasKey('position', $fields['all']);
        $this->assertSame('555-0100', $fields['core']['phone']['value']);
        $this->assertSame('555-0100', $fields['all']['phone']);
        $this->assertStringNotContainsString('Head of Secrets', (string) $this->client->getResponse()->getContent());
    }

    public function testTheApiListLeavesOutAFieldTheRoleMayNotView(): void
    {
        $this->createContact();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/api/contacts');

        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('555-0100', $content);
        $this->assertStringNotContainsString('Head of Secrets', $content);
    }

    public function testTheApiChangesOnlyWhatTheRoleMayEdit(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_PATCH, '/api/contacts/'.$contact->getId().'/edit', [
            'firstname' => 'Renamed',
            'position'  => 'Overwritten',
            'phone'     => '555-9999',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('Overwritten', (string) $this->client->getResponse()->getContent());
        $saved = $this->reloadContact($contact);
        $this->assertSame('Renamed', $saved->getFirstname());
        $this->assertSame('Head of Secrets', $saved->getPosition());
        $this->assertSame('555-0100', $saved->getPhone());
    }

    public function testAContactTheRoleCreatesThroughTheApiGetsNoValueForAFieldItMayNotEdit(): void
    {
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_POST, '/api/contacts/new', [
            'email'    => 'new@example.com',
            'position' => 'Smuggled',
            'phone'    => '555-9999',
        ]);

        $this->assertResponseStatusCodeSame(201);
        $id    = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['contact']['id'];
        $saved = self::getContainer()->get(LeadRepository::class)->getEntity($id);
        $this->assertSame('new@example.com', $saved->getEmail());
        $this->assertNull($saved->getPosition());
        $this->assertNull($saved->getPhone());
    }

    public function testTheExportOfAContactLeavesOutAFieldTheRoleMayNotView(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/contacts/contact/export/'.$contact->getId().'?filetype=csv');
        $content = $this->client->getInternalResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('555-0100', $content);
        $this->assertStringNotContainsString('position', $content);
        $this->assertStringNotContainsString('Head of Secrets', $content);
    }

    public function testTheExportOfTheContactListLeavesOutAFieldTheRoleMayNotView(): void
    {
        $this->createContact();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/contacts/batchExport?filetype=csv');
        $content = $this->client->getInternalResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('555-0100', $content);
        $this->assertStringNotContainsString('position', $content);
        $this->assertStringNotContainsString('Head of Secrets', $content);
    }

    public function testAScheduledExportCountsThePermissionsOfTheUserWhoAskedForIt(): void
    {
        $this->createContact();
        $user = $this->loginRestrictedUser();

        $scheduler = new ContactExportScheduler();
        $scheduler->setUser($user)
            ->setScheduledDateTime(new \DateTimeImmutable())
            ->setData(['fileType' => 'csv', 'limit' => 200]);

        // Nobody is logged in when the file is made
        $this->logoutUser();
        $zipPath = self::getContainer()->get(ContactExportSchedulerModel::class)->processAndGetExportFilePath($scheduler);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $content = (string) $zip->getFromName('contacts_export.csv');
        $zip->close();
        unlink($zipPath);

        $this->assertStringContainsString('555-0100', $content);
        $this->assertStringNotContainsString('position', $content);
        $this->assertStringNotContainsString('Head of Secrets', $content);
    }

    public function testTheCompanyPageAndFormLeaveOutAFieldTheRoleMayNotView(): void
    {
        $company = $this->createCompany();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/companies/view/'.$company->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Lisbon', (string) $this->client->getResponse()->getContent());
        $this->assertStringNotContainsString('555-0200', (string) $this->client->getResponse()->getContent());

        $crawler = $this->client->request(Request::METHOD_GET, '/s/companies/edit/'.$company->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[name="company[companyphone]"]'));
        $this->assertStringNotContainsString('555-0200', (string) $this->client->getResponse()->getContent());
        $this->assertSame('disabled', $crawler->filter('[name="company[companycity]"]')->attr('disabled'));
    }

    public function testSavingTheCompanyFormChangesOnlyWhatTheRoleMayEdit(): void
    {
        $company = $this->createCompany();
        $this->loginRestrictedUser();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/companies/edit/'.$company->getId());
        $form    = $crawler->selectButton('company[buttons][save]')->form();
        $values  = $form->getPhpValues();

        $values['company']['companywebsite'] = 'https://renamed.example.com';
        // The locked field is not sent by a browser, so the request is made by hand
        $values['company']['companycity']    = 'Porto';

        $this->client->request($form->getMethod(), $form->getUri(), $values);

        $this->assertResponseIsSuccessful();
        $saved = $this->reloadCompany($company);
        $this->assertSame('https://renamed.example.com', $saved->getWebsite());
        $this->assertSame('555-0200', $saved->getPhone());
        $this->assertSame('Lisbon', $saved->getCity());
    }

    public function testTheCompanyApiLeavesOutAndKeepsWhatTheRoleMayNotViewOrEdit(): void
    {
        $company = $this->createCompany();
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_PATCH, '/api/companies/'.$company->getId().'/edit', [
            'companywebsite' => 'https://renamed.example.com',
            'companyphone'   => '555-9999',
            'companycity'    => 'Porto',
        ]);

        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $fields  = json_decode($content, true, 512, JSON_THROW_ON_ERROR)['company']['fields'];
        $this->assertArrayNotHasKey('companyphone', $fields['core']);
        $this->assertArrayNotHasKey('companyphone', $fields['all']);
        $this->assertStringNotContainsString('555-0200', $content);
        $this->assertSame('Lisbon', $fields['all']['companycity']);

        $saved = $this->reloadCompany($company);
        $this->assertSame('https://renamed.example.com', $saved->getWebsite());
        $this->assertSame('555-0200', $saved->getPhone());
        $this->assertSame('Lisbon', $saved->getCity());
    }

    private function createContact(): Lead
    {
        $contact = new Lead();
        $contact->setFirstname('Maria');
        $contact->setEmail('maria@example.com');
        $contact->setPosition('Head of Secrets');
        $contact->setPhone('555-0100');
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    private function createCompany(): Company
    {
        $company = new Company();
        $company->setName('Acme');
        $company->setPhone('555-0200');
        $company->setCity('Lisbon');
        $this->em->persist($company);
        $this->em->flush();

        return $company;
    }

    private function reloadContact(Lead $contact): Lead
    {
        $this->em->clear();

        return self::getContainer()->get(LeadRepository::class)->getEntity($contact->getId());
    }

    private function reloadCompany(Company $company): Company
    {
        $this->em->clear();

        return self::getContainer()->get(CompanyRepository::class)->getEntity($company->getId());
    }

    private function createSavedRole(): Role
    {
        $role = $this->createRole();
        $this->em->flush();

        $roleModel = self::getContainer()->get(RoleModel::class);
        $roleModel->setRolePermissions($role, [
            'lead:leads'  => ['full'],
            'lead:export' => ['enable'],
            'api:access'  => ['full'],
        ]);
        $roleModel->saveEntity($role);

        return $role;
    }

    private function restrictRole(Role $role): void
    {
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [
            ContactFieldPermissionObject::NAME => ['position' => ['view' => false], 'phone' => ['edit' => false]],
            CompanyFieldPermissionObject::NAME => ['companyphone' => ['view' => false], 'companycity' => ['edit' => false]],
        ]);
    }

    private function loginRestrictedUser(): User
    {
        $role = $this->createSavedRole();
        $this->restrictRole($role);

        return $this->loginUserOfRole($role);
    }

    private function loginUserOfRole(Role $role): User
    {
        $user = $this->createUser($role, 'restricted@example.com', self::PASSWORD);
        $this->em->flush();

        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', self::PASSWORD);

        return $user;
    }
}
