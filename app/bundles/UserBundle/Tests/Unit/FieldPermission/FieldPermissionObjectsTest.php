<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Unit\FieldPermission;

use Mautic\UserBundle\FieldPermission\FieldPermissionObjectInterface;
use Mautic\UserBundle\FieldPermission\FieldPermissionObjectProviderInterface;
use Mautic\UserBundle\FieldPermission\FieldPermissionObjects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FieldPermissionObjectsTest extends TestCase
{
    /**
     * A plugin's provider can return any number of objects, also ones its users defined while Mautic runs.
     */
    public function testObjectsOfEveryProviderAreFoundByName(): void
    {
        $contacts = $this->createObject('lead');
        $tickets  = $this->createObject('custom_object:ticket');
        $invoices = $this->createObject('custom_object:invoice');
        $objects  = new FieldPermissionObjects([$this->createProvider($contacts), $this->createProvider($tickets, $invoices)]);

        $this->assertSame(['lead' => $contacts, 'custom_object:ticket' => $tickets, 'custom_object:invoice' => $invoices], $objects->all());
        $this->assertTrue($objects->has('custom_object:invoice'));
        $this->assertSame($invoices, $objects->get('custom_object:invoice'));
        $this->assertFalse($objects->has('order'));
    }

    public function testAnObjectNobodyProvidesIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FieldPermissionObjects([$this->createProvider($this->createObject('lead'))])->get('order');
    }

    public function testTwoObjectsWithOneNameAreRefused(): void
    {
        $this->expectException(\LogicException::class);

        new FieldPermissionObjects([$this->createProvider($this->createObject('lead')), $this->createProvider($this->createObject('lead'))])->all();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'with a dot' => ['custom.object'];
        yield 'with a space' => ['custom object'];
        yield 'starting with a hyphen' => ['-object'];
        yield 'longer than the column' => [str_repeat('a', 51)];
    }

    /**
     * The name is a form field name and a column value, so one that fits neither is refused where it is registered.
     */
    #[DataProvider('invalidNameProvider')]
    public function testANameThatCanNotBeStoredOrPostedIsRefused(string $name): void
    {
        $this->expectException(\LogicException::class);

        new FieldPermissionObjects([$this->createProvider($this->createObject($name))])->all();
    }

    public function testObjectsAreAskedForAgainAfterAReset(): void
    {
        $provider = $this->createMock(FieldPermissionObjectProviderInterface::class);
        $provider->expects($this->exactly(2))->method('getObjects')->willReturn([$this->createObject('lead')]);
        $objects = new FieldPermissionObjects([$provider]);

        $objects->all();
        $objects->all();
        $objects->reset();
        $objects->all();
    }

    private function createObject(string $name): FieldPermissionObjectInterface
    {
        $object = $this->createStub(FieldPermissionObjectInterface::class);
        $object->method('getName')->willReturn($name);

        return $object;
    }

    private function createProvider(FieldPermissionObjectInterface ...$objects): FieldPermissionObjectProviderInterface
    {
        $provider = $this->createStub(FieldPermissionObjectProviderInterface::class);
        $provider->method('getObjects')->willReturn($objects);

        return $provider;
    }
}
