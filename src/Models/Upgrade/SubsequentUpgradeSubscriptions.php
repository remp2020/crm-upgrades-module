<?php

namespace Crm\UpgradesModule\Models\Upgrade;

use Crm\SubscriptionsModule\Repositories\SubscriptionsRepository;
use Crm\UpgradesModule\UpgradesModule;
use Nette\Database\Table\ActiveRow;

class SubsequentUpgradeSubscriptions
{
    public function __construct(
        private readonly SubscriptionsRepository $subscriptionsRepository,
    ) {
    }

    /**
     * Returns chain of subscriptions following provided subscription (each one starts exactly when the previous
     * one ends) that might also be candidates for upgrade.
     *
     * Each subscription in the chain:
     * - has payment or has upgrade type (it might have been created by previous upgrade)
     * - has non-zero length (zero-length subscriptions are leftovers of previous upgrades or cancelled
     *   subscriptions).
     *
     * @return ActiveRow[]
     */
    public function getFollowingSubscriptions(ActiveRow $subscriptionToBeUpgraded): array
    {
        $followingSubscriptions = [];

        $currentSubscription = $subscriptionToBeUpgraded;
        while (true) {
            $selection = $this->subscriptionsRepository->getTable()
                ->where('subscriptions.user_id', $currentSubscription->user_id)
                ->where('subscriptions.start_time', $currentSubscription->end_time)
                ->where('subscriptions.start_time > ?', $currentSubscription->start_time)
                ->where('subscriptions.start_time != subscriptions.end_time')
                ->order('subscriptions.id');

            $nextSubscription = (clone $selection)
                ->where(':payments.id IS NOT NULL')
                ->fetch();

            if (!$nextSubscription) {
                $nextSubscription = (clone $selection)
                    ->where('subscriptions.type', UpgradesModule::SUBSCRIPTION_TYPE_UPGRADE)
                    ->fetch();
            }

            if (!$nextSubscription) {
                break;
            }

            $followingSubscriptions[] = $nextSubscription;
            $currentSubscription = $nextSubscription;
        }

        return $followingSubscriptions;
    }
}
