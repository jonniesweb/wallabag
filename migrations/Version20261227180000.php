<?php

namespace Application\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Wallabag\Doctrine\WallabagMigration;

final class Version20261227180000 extends WallabagMigration
{
    public function up(Schema $schema): void
    {
        $seen = $schema->getTable($this->getTable('rss_seen_item', true));
        $seen->addColumn('item_id_hash', 'string', ['length' => 64, 'notnull' => false]);
        $seen->addUniqueIndex(['feed_id', 'item_id_hash'], 'rss_feed_item_id');
    }

    public function down(Schema $schema): void
    {
        $seen = $schema->getTable($this->getTable('rss_seen_item', true));
        $seen->dropIndex('rss_feed_item_id');
        $seen->dropColumn('item_id_hash');
    }
}
