<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202120000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_documents');
        $table->addColumn('id', 'string', ['length' => 32]);
        $table->addColumn('original_name', 'string', ['length' => 255]);
        $table->addColumn('storage_key', 'string', ['length' => 1024]);
        $table->addColumn('storage_identity', 'string', ['length' => 64]);
        $table->addColumn('mime_type', 'string', ['length' => 127]);
        $table->addColumn('size', 'bigint');
        $table->addColumn('sha256', 'string', ['length' => 64]);
        $table->addColumn('visibility', 'string', ['length' => 7]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('state', 'string', ['length' => 16]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['storage_identity'], 'uniq_symsvel_documents_storage');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_documents');
    }
}
