<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\FieldPermission;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyRepository;
use Mautic\LeadBundle\Entity\ContactExportScheduler;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Event\ImportMappingEvent;
use Mautic\LeadBundle\FieldPermission\CompanyFieldPermissionObject;
use Mautic\LeadBundle\FieldPermission\ContactFieldPermissionObject;
use Mautic\LeadBundle\Model\ContactExportSchedulerModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Model\ReportModel;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\FieldPermissionModel;
use Mautic\UserBundle\Model\RoleModel;
use Mautic\UserBundle\Security\UserTokenSetter;
use Mautic\UserBundle\Tests\Traits\CreateEntityTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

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

    #[DataProvider('suggestionProvider')]
    public function testTheValuesOfAFieldAreSuggestedOnlyWhenTheRoleMayViewIt(bool $hidden, bool $suggested): void
    {
        $contact = $this->createContact();
        $contact->setTitle('Zzprofessor');
        $this->em->persist($contact);
        $this->em->flush();

        $role = $this->createSavedRole();
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [
            ContactFieldPermissionObject::NAME => $hidden ? ['title' => ['view' => false]] : ['position' => ['view' => false]],
        ]);
        $this->loginUserOfRole($role);

        // Only a lookup field suggests the values other contacts hold in it
        $this->client->request(Request::METHOD_GET, '/s/ajax', ['action' => 'lead:fieldList', 'field' => 'title', 'filter' => 'Zz']);

        $this->assertResponseIsSuccessful();
        $this->assertSame($suggested, str_contains((string) $this->client->getResponse()->getContent(), 'Zzprofessor'));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function suggestionProvider(): iterable
    {
        yield 'the role may view the field' => [false, true];
        yield 'the role may not view the field' => [true, false];
    }

    public function testAContactIsNotFoundByAUniqueFieldTheRoleMayNotView(): void
    {
        $contact = $this->createContact();
        $role    = $this->createSavedRole();
        self::getContainer()->get(FieldPermissionModel::class)->savePermissions($role, [
            ContactFieldPermissionObject::NAME => ['email' => ['view' => false]],
        ]);
        $this->loginUserOfRole($role);

        $this->client->request(Request::METHOD_GET, '/s/ajax', ['action' => 'lead:getLeadIdsByFieldValue', 'field' => 'email', 'value' => 'maria@example.com']);

        $this->assertResponseIsSuccessful();
        $this->assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items']);
        $this->assertStringNotContainsString((string) $contact->getFirstname(), (string) $this->client->getResponse()->getContent());
    }

    public function testReplacingValuesChangesOnlyAFieldTheRoleMayEdit(): void
    {
        $contact = $this->createContact();
        $this->loginRestrictedUser();

        foreach (['position' => ['Head of Secrets', 'Overwritten'], 'phone' => ['555-0100', '555-9999'], 'firstname' => ['Maria', 'Renamed']] as $field => [$find, $replace]) {
            $this->client->request(Request::METHOD_POST, '/s/contacts/batchFindReplace', [
                'lead_batch_find_replace' => ['field' => $field, 'find' => $find, 'replace' => $replace, 'ids' => json_encode([$contact->getId()])],
            ]);
            $this->assertResponseIsSuccessful($field);
        }

        $saved = $this->reloadContact($contact);
        $this->assertSame('Renamed', $saved->getFirstname());
        $this->assertSame('Head of Secrets', $saved->getPosition());
        $this->assertSame('555-0100', $saved->getPhone());

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/batchFindReplace');
        $this->assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="lead_batch_find_replace[field]"] option')->each(static fn ($option): string => (string) $option->attr('value'));
        $this->assertContains('firstname', $options);
        $this->assertNotContains('position', $options);
        $this->assertNotContains('phone', $options);
    }

    public function testAnImportFillsOnlyTheFieldsItsUserMayEdit(): void
    {
        $user = $this->loginRestrictedUser();
        // As the import command does for the user who started the import
        self::getContainer()->get(UserTokenSetter::class)->setUser((int) $user->getId());

        $event = new ImportMappingEvent('contacts');
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);
        $this->assertArrayHasKey('firstname', $event->fields['mautic.lead.contact']);
        $this->assertArrayNotHasKey('position', $event->fields['mautic.lead.contact']);
        $this->assertArrayNotHasKey('phone', $event->fields['mautic.lead.contact']);
        $this->assertArrayHasKey('companywebsite', $event->fields['mautic.lead.company']);
        $this->assertArrayNotHasKey('companyphone', $event->fields['mautic.lead.company']);

        // The columns are matched as they could be before the role was kept from the fields
        self::getContainer()->get(LeadModel::class)->import(
            ['Email' => 'email', 'Name' => 'firstname', 'Job' => 'position', 'Phone' => 'phone'],
            ['Email' => 'imported@example.com', 'Name' => 'Imported', 'Job' => 'Smuggled', 'Phone' => '555-9999']
        );

        $this->em->clear();
        $found = self::getContainer()->get(LeadRepository::class)->getContactsByEmail('imported@example.com');
        $this->assertCount(1, $found);
        $saved = array_first($found);
        $this->assertSame('Imported', $saved->getFirstname());
        $this->assertNull($saved->getPosition());
        $this->assertNull($saved->getPhone());
    }

    public function testTheAuditLogOfAContactLeavesOutAFieldTheRoleMayNotView(): void
    {
        $contact = new Lead();
        $contact->setEmail('logged@example.com');
        $contact->addUpdatedField('position', 'Head of Secrets');
        $contact->addUpdatedField('phone', '555-0100');
        self::getContainer()->get(LeadModel::class)->saveEntity($contact);

        // An administrator reads both values in the entry of the change
        $this->client->request(Request::METHOD_GET, '/s/contacts/auditlog/'.$contact->getId());
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('555-0100', $content);
        $this->assertStringContainsString('Head of Secrets', $content);

        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/contacts/auditlog/'.$contact->getId());
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('555-0100', $content);
        $this->assertStringNotContainsString('Head of Secrets', $content);
        $this->assertStringNotContainsString('>position<', $content);

        // Searching would tell whether the hidden value is right, so the search finds every entry or none of them
        $found = [];
        foreach (['Head of Secrets', 'Head of Nothing'] as $search) {
            $this->client->request(Request::METHOD_POST, '/s/contacts/auditlog/'.$contact->getId(), ['search' => $search]);
            $this->assertResponseIsSuccessful();
            $content = (string) $this->client->getResponse()->getContent();
            $this->assertStringNotContainsString('Head of Secrets', $content);
            $found[] = substr_count($content, 'class="timeline-row');
        }
        $this->assertSame($found[0], $found[1]);
    }

    public function testAReportLeavesOutAFieldTheRoleMayNotViewAndIsNotOrderedByIt(): void
    {
        foreach (['first@example.com' => 'Zebra keeper', 'second@example.com' => 'Apple picker'] as $email => $position) {
            $contact = new Lead();
            $contact->setEmail($email);
            $contact->setPosition($position);
            $this->em->persist($contact);
        }
        $this->em->flush();

        $report = new Report();
        $report->setName('Contacts and positions');
        $report->setSource('leads');
        $report->setColumns(['l.email', 'l.position']);
        $report->setTableOrder([['column' => 'l.position', 'direction' => 'ASC']]);
        self::getContainer()->get(ReportModel::class)->saveEntity($report);

        // An administrator reads the positions, in their order
        $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Zebra keeper', $content);
        $this->assertLessThan(strpos($content, 'first@example.com'), strpos($content, 'second@example.com'));

        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId());
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('first@example.com', $content);
        $this->assertStringNotContainsString('Zebra keeper', $content);
        $this->assertStringNotContainsString('Apple picker', $content);
        $this->assertLessThan(strpos($content, 'second@example.com'), strpos($content, 'first@example.com'), 'the hidden field does not order the rows');

        // Nor does naming it in the address order them
        $this->client->request(Request::METHOD_GET, '/s/reports/view/'.$report->getId().'?tmpl=list&name=report.'.$report->getId().'&orderby=l.position');
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertLessThan(strpos($content, 'second@example.com'), strpos($content, 'first@example.com'));

        // A new report doesn't offer it as a column
        $crawler = $this->client->request(Request::METHOD_GET, '/s/reports/new');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('l.position', $crawler->html());
        $this->assertStringContainsString('l.email', $crawler->html());
    }

    public function testASegmentDoesNotOfferAFilterOnAFieldTheRoleMayNotView(): void
    {
        $this->loginRestrictedUser();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/segments/new');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#available_lead_email'));
        $this->assertCount(0, $crawler->filter('#available_lead_position'));
        $this->assertCount(1, $crawler->filter('#available_company_companycity'));
        $this->assertCount(0, $crawler->filter('#available_company_companyphone'));
    }

    public function testASegmentRefusesANewFilterOnAFieldTheRoleMayNotView(): void
    {
        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_POST, '/api/segments/new', [
            'name'    => 'By position',
            'filters' => [$this->segmentFilter('position', 'Zebra keeper')],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([], self::getContainer()->get(LeadListRepository::class)->findBy(['name' => 'By position']));

        $this->client->request(Request::METHOD_POST, '/api/segments/new', [
            'name'    => 'By email',
            'filters' => [$this->segmentFilter('email', 'first@example.com')],
        ]);

        $this->assertResponseStatusCodeSame(201);
    }

    public function testASegmentKeepsItsFilterOnAFieldTheRoleMayNotViewButTakesNoOtherValueForIt(): void
    {
        $segment = new LeadList();
        $segment->setName('Zebra keepers');
        $segment->setPublicName('Zebra keepers');
        $segment->setAlias('zebra-keepers');
        $segment->setFilters([$this->segmentFilter('position', 'Zebra keeper')]);
        $this->em->persist($segment);
        $this->em->flush();

        $this->loginRestrictedUser();

        $this->client->request(Request::METHOD_PATCH, '/api/segments/'.$segment->getId().'/edit', [
            'name'    => 'Keepers',
            'filters' => [$this->segmentFilter('position', 'Zebra keeper')],
        ]);

        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $saved = self::getContainer()->get(LeadListRepository::class)->find($segment->getId());
        $this->assertSame('Keepers', $saved->getName());
        $this->assertSame('Zebra keeper', $saved->getFilters()[0]['properties']['filter']);

        $this->client->request(Request::METHOD_PATCH, '/api/segments/'.$segment->getId().'/edit', [
            'filters' => [$this->segmentFilter('position', 'Apple picker')],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->em->clear();
        $saved = self::getContainer()->get(LeadListRepository::class)->find($segment->getId());
        $this->assertSame('Zebra keeper', $saved->getFilters()[0]['properties']['filter']);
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

    /**
     * @return array<string, mixed>
     */
    private function segmentFilter(string $field, string $value): array
    {
        return [
            'glue'       => 'and',
            'object'     => 'lead',
            'field'      => $field,
            'type'       => 'text',
            'operator'   => '=',
            'properties' => ['filter' => $value],
        ];
    }

    private function createSavedRole(): Role
    {
        $role = $this->createRole();
        $this->em->flush();

        $roleModel = self::getContainer()->get(RoleModel::class);
        $roleModel->setRolePermissions($role, [
            'lead:leads'     => ['full'],
            'lead:export'    => ['enable'],
            'api:access'     => ['full'],
            'report:reports' => ['full'],
            'lead:lists'     => ['full'],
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
