<?php

namespace Crm\UpgradesModule\Events;

use League\Event\AbstractEvent;
use Nette\Database\Table\ActiveRow;

class BeforeResolveSubscriptionTypeEvent extends AbstractEvent
{
    private ?ActiveRow $resolvedSubscriptionType = null;

    public function __construct(
        private ActiveRow $baseSubscriptionType,
        private array $upgradeConfig,
    ) {
    }

    public function getBaseSubscriptionType(): ActiveRow
    {
        return $this->baseSubscriptionType;
    }

    public function getUpgradeConfig(): array
    {
        return $this->upgradeConfig;
    }

    public function setResolvedSubscriptionType(ActiveRow $resolvedSubscriptionType): void
    {
        $this->resolvedSubscriptionType = $resolvedSubscriptionType;
    }

    public function getResolvedSubscriptionType(): ?ActiveRow
    {
        return $this->resolvedSubscriptionType;
    }
}
