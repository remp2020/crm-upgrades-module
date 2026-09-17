<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class SoftDeleteSubscriptionTypeUpgradeSchemas extends AbstractMigration
{
    public function up(): void
    {
        $this->table('subscription_type_upgrade_schemas')
            ->addColumn('deleted_at', 'datetime', ['null' => true, 'after' => 'upgrade_schema_id'])
            ->update();
    }

    public function down(): void
    {
        $this->table('subscription_type_upgrade_schemas')
            ->removeColumn('deleted_at')
            ->update();
    }
}
