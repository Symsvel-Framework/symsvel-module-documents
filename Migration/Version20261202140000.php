<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202140000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_document_deletions');
        $table->addColumn('id', 'string', ['length' => 32]);
        $table->addColumn('storage_key', 'string', ['length' => 1024]);
        $table->addColumn('storage_identity', 'string', ['length' => 64]);
        $table->addColumn('visibility', 'string', ['length' => 7]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['storage_identity'], 'uniq_symsvel_document_deletions_storage');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_document_deletions');
    }
}
