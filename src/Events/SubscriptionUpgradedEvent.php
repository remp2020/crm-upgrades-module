<?php
declare(strict_types=1);

namespace Crm\UpgradesModule\Events;

use League\Event\AbstractEvent;
use Nette\Database\Table\ActiveRow;

/**
 * Emitted when an upgrade is completed and recorded in subscription_upgrades.
 */
class SubscriptionUpgradedEvent extends AbstractEvent
{
    public function __construct(
        private readonly ActiveRow $baseSubscription,
        private readonly ActiveRow $upgradedSubscription,
        private readonly string $upgradeType,
    ) {
    }

    /**
     * Original subscription the upgrade was made from.
     */
    public function getBaseSubscription(): ActiveRow
    {
        return $this->baseSubscription;
    }

    /**
     * New subscription created by the upgrade.
     */
    public function getUpgradedSubscription(): ActiveRow
    {
        return $this->upgradedSubscription;
    }

    public function getUpgradeType(): string
    {
        return $this->upgradeType;
    }
}
