<?php

namespace Crm\UpgradesModule\Models\Upgrade;

use Crm\ApplicationModule\Models\DataProvider\DataProviderManager;
use Crm\PaymentsModule\Models\RecurrentPayment\RecurrentPaymentStateEnum;
use Crm\UpgradesModule\DataProviders\TrackerDataProviderInterface;
use Crm\UpgradesModule\Repositories\SubscriptionUpgradesRepository;
use Nette\Database\Table\ActiveRow;
use Tracy\Debugger;
use Tracy\ILogger;

/**
 * @property DataProviderManager $dataProviderManager
 * @property SubscriptionUpgradesRepository $subscriptionUpgradesRepository
 * @property SubsequentUpgradeSubscriptions $subsequentUpgradeSubscriptions
 */
trait UpgraderTrait
{
    private $baseSubscription;

    private $followingSubscriptions = [];

    /** @var UpgraderInterface|null */
    private $subsequentUpgrader;

    private $config;

    private $basePayment;

    private $targetSubscriptionType;

    private $now;

    public function setBaseSubscription(ActiveRow $baseSubscription): UpgraderInterface
    {
        $this->baseSubscription = $baseSubscription;

        $fs = $this->subsequentUpgradeSubscriptions->getFollowingSubscriptions($baseSubscription);

        foreach ($fs as $followingSubscription) {
            if ($followingSubscription->subscription_type_id !== $this->targetSubscriptionType->id) {
                $this->followingSubscriptions[] = $followingSubscription;
            }
        }
        return $this;
    }

    public function getBaseSubscription(): ?ActiveRow
    {
        return $this->baseSubscription;
    }

    public function setBasePayment(ActiveRow $basePayment): UpgraderInterface
    {
        $this->basePayment = $basePayment;
        return $this;
    }

    public function getBasePayment(): ?ActiveRow
    {
        return $this->basePayment;
    }

    public function loadOriginalUpgradedSubscriptionFromSubscription(ActiveRow $subscription): ?ActiveRow
    {
        $iteratedSubscription = $subscription;
        while (true) {
            $previousSubscription = $this->subscriptionUpgradesRepository
                ->findBy('upgraded_subscription_id', $iteratedSubscription->id)
                ?->base_subscription;
            if ($previousSubscription) {
                $iteratedSubscription = $previousSubscription;
            } else {
                break;
            }
        }
        if ($iteratedSubscription->id === $subscription->id) {
            return null;
        }
        return $iteratedSubscription;
    }

    public function setTargetSubscriptionType(ActiveRow $targetSubscriptionType): UpgraderInterface
    {
        $this->targetSubscriptionType = $targetSubscriptionType;
        return $this;
    }

    public function getTargetSubscriptionType(): ?ActiveRow
    {
        return $this->targetSubscriptionType;
    }

    public function setSubsequentUpgrader(?UpgraderInterface $subsequentUpgrader)
    {
        $this->subsequentUpgrader = $subsequentUpgrader;
    }

    public function getSubsequentUpgrader(): ?UpgraderInterface
    {
        return $this->subsequentUpgrader;
    }

    public function getFollowingSubscriptions(): array
    {
        return $this->followingSubscriptions;
    }

    /**
     * @param string|null $recurrentPaymentChainId Identifier of recurrent payment chain we want to subsequently upgrade.
     * If not present, all subsequent subscriptions will be upgraded. If present, only subscriptions linked to the chain
     * will be upgraded
     * @return void
     * @throws NoDefaultSubscriptionTypeException
     */
    public function subsequentUpgrade(?string $recurrentPaymentChainId = null)
    {
        if (!$this->subsequentUpgrader) {
            return;
        }
        if (!count($this->followingSubscriptions)) {
            return;
        }

        $recurrentPayments = [];
        foreach ($this->followingSubscriptions as $subscription) {
            $upgrader = clone $this->subsequentUpgrader;
            $subscription = $this->subscriptionsRepository->find($subscription->id); // force refresh
            $originalEndTime = clone $subscription->end_time;

            $payment = $this->paymentsRepository->subscriptionPayment($subscription);
            if (!$payment) {
                // Subscription created by previous upgrade (split) doesn't have its own payment;
                // use payment of the original (pre-upgrade) subscription.
                $originalSubscription = $this->loadOriginalUpgradedSubscriptionFromSubscription($subscription);
                if ($originalSubscription) {
                    $payment = $this->paymentsRepository->subscriptionPayment($originalSubscription);
                }
            }
            if (!$payment) {
                continue;
            }

            try {
                $targetSubscriptionType = $this->upgraderFactory->resolveTargetSubscriptionType(
                    baseSubscriptionType: $subscription->subscription_type,
                    config: $this->config,
                );
            } catch (NoDefaultSubscriptionTypeException $e) {
                // don't break the whole upgrade (and processing of upgrade payment) because of one following
                // subscription; keep the subscription as-is
                Debugger::log(
                    "Unable to upgrade following subscription #{$subscription->id}: " . $e->getMessage(),
                    ILogger::WARNING,
                );
                continue;
            }

            if (!$targetSubscriptionType) {
                // wouldn't be an upgrade, keep the subscription as-is
                continue;
            }

            $upgrader
                ->setTargetSubscriptionType($targetSubscriptionType)
                ->setBaseSubscription($subscription)
                ->setBasePayment($payment)
                ->applyConfig($this->config);

            if ($this->now) {
                $upgrader->setNow($this->now);
            }
            if ($upgrader instanceof SubsequentUpgradeInterface) {
                // Don't let subsequent upgrader to run subsequent upgrades, we don't need to go deeper.
                $upgrader->setSubsequentUpgrader(null);
            }

            $upgrader->upgrade();

            $rp = $this->recurrentPaymentsRepository->recurrent($payment);
            $statesToHandle = [
                RecurrentPaymentStateEnum::Active->value,
                RecurrentPaymentStateEnum::UserStop->value,
            ];
            if ($rp && in_array($rp->state, $statesToHandle, true)) {
                $subscriptionUpgrade = $subscription->related('subscription_upgrades')->fetch();
                $diff = $originalEndTime->diff($subscriptionUpgrade->upgraded_subscription->end_time);
                $recurrentPayments[$rp->id] = $diff;
            }
        }

        foreach ($recurrentPayments as $rpId => $diff) {
            $rp = $this->recurrentPaymentsRepository->find($rpId);

            // Move next charge at according to created diff.
            $this->recurrentPaymentsRepository->update($rp, [
                'charge_at' => (clone $rp->charge_at)->add($diff),
            ]);

            // If this recurrent payment belongs to other chain (and its subscription was ugpraded)
            // it's safer to stop it. Otherwise, we risk unintended change of subscription type
            // on the unrelated recurrent chain.
            if (isset($rp->chain_id, $recurrentPaymentChainId) && ($rp->chain_id !== $recurrentPaymentChainId)) {
                $this->recurrentPaymentsRepository->stoppedBySystem($rp->id);
                continue;
            }

            $this->recurrentPaymentsRepository->update($rp, [
                'next_subscription_type_id' => $this->getTargetSubscriptionType()->id,
            ]);
        }
    }

    /**
     * getToSubscriptionTypeItem returns subscription type item to be used within upgrade
     *
     * The primary use case is for payment items and later invoicing.
     * This feature expects that upgrade always adds just club to the existing subscription, not print.
     * Worst case scenario is that we pay more VAT than we should if something is misconfigured.
     *
     * @return bool|ActiveRow|null
     */
    public function getTargetSubscriptionTypeItem()
    {
        $upgradedItem = null;
        foreach ($this->targetSubscriptionType->related('subscription_type_items')->where('deleted_at', null) as $item) {
            if (!$upgradedItem || $upgradedItem->vat < $item->vat) {
                $upgradedItem = $item;
            }
        }
        return $upgradedItem;
    }

    public function setNow(\DateTime $now): UpgraderInterface
    {
        $this->now = $now;
        return $this;
    }

    public function now(): \DateTime
    {
        return $this->now ? clone $this->now : new \DateTime();
    }

    public function getTrackerParams(): array
    {
        $trackerParams = [];
        /** @var TrackerDataProviderInterface[] $providers */
        $providers = $this->dataProviderManager->getProviders(
            'upgrades.dataprovider.tracker',
            TrackerDataProviderInterface::class,
        );
        foreach ($providers as $provider) {
            $trackerParams[] = $provider->provide();
        }

        return array_merge([], ...$trackerParams);
    }
}
