<?php

namespace Crm\UpgradesModule\Repositories;

use Crm\ApplicationModule\Models\Database\Repository;
use Crm\UpgradesModule\Events\SubscriptionUpgradedEvent;
use League\Event\Emitter;
use Nette\Database\Explorer;
use Nette\Database\Table\ActiveRow;

class SubscriptionUpgradesRepository extends Repository
{
    protected $tableName = 'subscription_upgrades';

    public function __construct(
        Explorer $database,
        private readonly Emitter $emitter,
    ) {
        parent::__construct($database);
    }

    final public function add(ActiveRow $baseSubscription, ActiveRow $upgradedSubscription, string $type)
    {
        $row = $this->insert([
            'base_subscription_id' => $baseSubscription->id,
            'upgraded_subscription_id' => $upgradedSubscription->id,
            'type' => $type,
            'created_at' => new \DateTime(),
        ]);

        $this->emitter->emit(new SubscriptionUpgradedEvent($baseSubscription, $upgradedSubscription, $type));

        return $row;
    }
}
