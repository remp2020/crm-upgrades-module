<?php

namespace Crm\UpgradesModule\Repositories;

use Crm\ApplicationModule\Models\Database\Repository;
use Crm\ApplicationModule\Models\Database\Selection;
use Crm\ApplicationModule\Repositories\AuditLogRepository;
use DateTime;
use Nette\Database\Explorer;
use Nette\Database\Table\ActiveRow;

class SubscriptionTypeUpgradeSchemasRepository extends Repository
{
    protected $tableName = 'subscription_type_upgrade_schemas';

    public function __construct(
        Explorer $database,
        AuditLogRepository $auditLogRepository,
    ) {
        parent::__construct($database);
        $this->auditLogRepository = $auditLogRepository;
    }

    final public function add(ActiveRow $subscriptionType, ActiveRow $upgradeSchema): ActiveRow
    {
        $row = $this->findByPair($subscriptionType, $upgradeSchema);
        if ($row) {
            return $row;
        }

        return $this->insert([
            'subscription_type_id' => $subscriptionType->id,
            'upgrade_schema_id' => $upgradeSchema->id,
        ]);
    }

    final public function remove(ActiveRow $subscriptionType, ActiveRow $upgradeSchema): void
    {
        $row = $this->findByPair($subscriptionType, $upgradeSchema);
        if ($row && $row->deleted_at === null) {
            $this->update($row, ['deleted_at' => new DateTime()]);
        }
    }

    final public function restore(ActiveRow $row): void
    {
        $this->update($row, ['deleted_at' => null]);
    }

    final public function findByPair(ActiveRow $subscriptionType, ActiveRow $upgradeSchema): ?ActiveRow
    {
        return $this->getTable()->where([
            'subscription_type_id' => $subscriptionType->id,
            'upgrade_schema_id' => $upgradeSchema->id,
        ])->fetch();
    }

    final public function findBySubscriptionTypes(array $subscriptionTypeIds): Selection
    {
        return $this->getTable()
            ->where('subscription_type_id', $subscriptionTypeIds)
            ->where('deleted_at IS NULL');
    }
}
