<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Models\Upgrade;

use Crm\ApplicationModule\Database\DatabaseTransaction;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypesRepository;
use Crm\UpgradesModule\Repositories\SubscriptionTypeUpgradeSchemasRepository;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Database\Table\ActiveRow;
use UnexpectedValueException;

class UpgradeSchemaAssigner
{
    public function __construct(
        private readonly SubscriptionTypeUpgradeSchemasRepository $subscriptionTypeUpgradeSchemasRepository,
        private readonly SubscriptionTypesRepository $subscriptionTypesRepository,
        private readonly UpgradeSchemasRepository $upgradeSchemasRepository,
        private readonly DatabaseTransaction $databaseTransaction,
    ) {
    }

    public function setUpgradeSchemaForSubscriptionTypes(ActiveRow $upgradeSchema, array $subscriptionTypes): void
    {
        $this->databaseTransaction->wrap(
            function () use ($upgradeSchema, $subscriptionTypes) {
                foreach ($subscriptionTypes as $subscriptionType) {
                    $row = $this->subscriptionTypeUpgradeSchemasRepository->add($subscriptionType, $upgradeSchema);
                    if ($row->deleted_at !== null) {
                        $this->subscriptionTypeUpgradeSchemasRepository->restore($row);
                    }
                }
            },
        );
    }

    public function unassign(int $subscriptionTypeId, int $upgradeSchemaId): void
    {
        $subscriptionType = $this->subscriptionTypesRepository->find($subscriptionTypeId);
        $upgradeSchema = $this->upgradeSchemasRepository->find($upgradeSchemaId);
        if (!$subscriptionType || !$upgradeSchema) {
            throw new UnexpectedValueException(
                "Unable to unassign upgrade schema #{$upgradeSchemaId} from subscription type #{$subscriptionTypeId}, row missing.",
            );
        }

        $this->subscriptionTypeUpgradeSchemasRepository->remove($subscriptionType, $upgradeSchema);
    }
}
