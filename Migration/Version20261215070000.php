<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215070000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_image_generations');
        $table->addColumn('id','string',['length'=>32]);
        $table->addColumn('original_id','string',['length'=>32]);
        $table->addColumn('original_sha256','string',['length'=>64]);
        $table->addColumn('image_usage','string',['length'=>16]);
        $table->addColumn('policy','text');
        $table->addColumn('policy_revision','string',['length'=>64]);
        $table->addColumn('plan_version','smallint');
        $table->addColumn('width','integer');
        $table->addColumn('height','integer');
        $table->addColumn('confirmed','smallint');
        $table->addColumn('created_at','datetime_immutable');
        $table->addColumn('state','string',['length'=>16]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['original_id','image_usage'],'idx_symsvel_image_generation_source');
        $table->addIndex(['state','id'],'idx_symsvel_image_generation_state');
        $table->addForeignKeyConstraint('symsvel_documents',['original_id'],['id'],['onDelete'=>'RESTRICT'],'fk_symsvel_image_generation_source');

        $slots = $schema->createTable('symsvel_image_generation_slots');
        $slots->addColumn('generation_id','string',['length'=>32]);
        $slots->addColumn('slot','string',['length'=>16]);
        $slots->addColumn('document_id','string',['length'=>32]);
        $slots->setPrimaryKey(['generation_id','slot']);
        $slots->addUniqueIndex(['document_id'],'uniq_symsvel_image_slot_document');
        $slots->addForeignKeyConstraint('symsvel_image_generations',['generation_id'],['id'],['onDelete'=>'RESTRICT'],'fk_symsvel_image_slot_generation');
        $slots->addForeignKeyConstraint('symsvel_documents',['document_id'],['id'],['onDelete'=>'RESTRICT'],'fk_symsvel_image_slot_document');

        $projection = $schema->createTable('symsvel_image_public_projections');
        $projection->addColumn('document_id','string',['length'=>32]);
        $projection->addColumn('generation_id','string',['length'=>32]);
        $projection->addColumn('slot','string',['length'=>16]);
        $projection->addColumn('state','string',['length'=>16]);
        $projection->setPrimaryKey(['document_id']);
        $projection->addUniqueIndex(['generation_id','slot'],'uniq_image_public_projection_slot');
        $projection->addIndex(['state','document_id'],'idx_image_public_projection_state');
        $projection->addForeignKeyConstraint('symsvel_image_generations',['generation_id'],['id'],['onDelete'=>'RESTRICT'],'fk_image_public_projection_generation');
        $projection->addForeignKeyConstraint('symsvel_documents',['document_id'],['id'],['onDelete'=>'RESTRICT'],'fk_image_public_projection_document');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_image_public_projections');
        $schema->dropTable('symsvel_image_generation_slots');
        $schema->dropTable('symsvel_image_generations');
    }
}
