<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\UserBundle\Entity\FieldPermission;

final class Version20261225100000 extends PreUpAssertionMigration
{
    protected function preUpAssertions(): void
    {
        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->hasTable($this->getPrefixedTableName(FieldPermission::TABLE_NAME)),
            'Table '.FieldPermission::TABLE_NAME.' already exists'
        );
    }

    public function getDescription(): string
    {
        return 'Store which fields a role is kept from viewing or editing';
    }

    public function up(Schema $schema): void
    {
        // Older installs can still have a signed role ID, and the foreign key needs the same type
        $roleIdColumnType = $this->getColumnType($schema, 'roles', 'id');
        $roleIdDataType   = $this->getColumnTypeSignedOrUnsigned($schema, 'roles', 'id');

        $table = $schema->createTable($this->getPrefixedTableName(FieldPermission::TABLE_NAME));
        $table->addColumn('id', 'integer', ['unsigned' => true, 'autoincrement' => true]);
        $table->addColumn('role_id', $roleIdColumnType, ['unsigned' => self::COLUMN_TYPE_UNSIGNED === $roleIdDataType]);
        $table->addColumn('object', 'string', ['length' => 50]);
        $table->addColumn('field', 'string', ['length' => 191]);
        $table->addColumn('can_view', 'boolean');
        $table->addColumn('can_edit', 'boolean');
        $this->setPrimaryKey($table, ['id']);
        $table->addIndex(['role_id'], $this->generatePropertyName(FieldPermission::TABLE_NAME, 'idx', ['role_id']));
        $table->addUniqueIndex(['role_id', 'object', 'field'], 'unique_role_object_field');
        $table->addForeignKeyConstraint(
            $this->getPrefixedTableName('roles'),
            ['role_id'],
            ['id'],
            ['onDelete' => 'CASCADE'],
            $this->generatePropertyName(FieldPermission::TABLE_NAME, 'fk', ['role_id'])
        );
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable($this->getPrefixedTableName(FieldPermission::TABLE_NAME));
    }
}
