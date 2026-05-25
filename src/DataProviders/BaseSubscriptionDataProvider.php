<?php
declare(strict_types=1);

namespace Crm\UpgradesModule\DataProviders;

use Crm\PaymentsModule\DataProviders\BaseSubscriptionDataProviderInterface;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\PaymentsModule\Repositories\RecurrentPaymentsRepository;
use Crm\UpgradesModule\Repositories\SubscriptionUpgradesRepository;
use Nette\Database\Table\ActiveRow;

final class BaseSubscriptionDataProvider implements BaseSubscriptionDataProviderInterface
{
    public function __construct(
        private readonly SubscriptionUpgradesRepository $subscriptionUpgradesRepository,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly RecurrentPaymentsRepository $recurrentPaymentsRepository,
    ) {
    }

    public function getPeriodBaseSubscription(ActiveRow $subscription): ?ActiveRow
    {
        $upgrade = $this->subscriptionUpgradesRepository
            ->findBy('upgraded_subscription_id', $subscription->id);
        if (!$upgrade) {
            return null;
        }

        // Some paid_recurrent upgrades (before commit 03e10c9937) moved the
        // recurrent off the base payment onto the upgrade payment. Check fo
        // the recurrent directly instead of filtering by upgrade type - new
        // paid_recurrent upgrades still keep it on base, and this covers any
        // future flow that moves it elsewhere.
        $baseSubscription = $upgrade->base_subscription;
        $basePayment = $this->paymentsRepository->subscriptionPayment(
            subscription: $baseSubscription,
            suppressTracing: true, // preventing infinite loop
        );
        if ($this->recurrentPaymentsRepository->recurrent($basePayment) === null) {
            return null;
        }

        return $baseSubscription;
    }
}
