<?php
declare(strict_types=1);

namespace Crm\UpgradesModule\Events;

use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\PaymentsModule\Repositories\RecurrentPaymentsRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionsRepository;
use Crm\UpgradesModule\DataProviders\BaseSubscriptionDataProvider;
use Crm\UsersModule\Events\PreNotificationEvent;
use League\Event\AbstractListener;
use League\Event\EventInterface;

class PreNotificationEventHandler extends AbstractListener
{
    public function __construct(
        private readonly BaseSubscriptionDataProvider $baseSubscriptionDataProvider,
        private readonly SubscriptionsRepository $subscriptionsRepository,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly RecurrentPaymentsRepository $recurrentPaymentsRepository,
    ) {
    }

    public function handle(EventInterface $event): void
    {
        if (!($event instanceof PreNotificationEvent)) {
            throw new \Exception('PreNotificationEvent object expected, instead ' . get_class($event) . ' received');
        }
        $notificationEvent = $event->getNotificationEvent();
        $params = $notificationEvent->getParams();

        // this handler's job is to add recurrent payment - nothing to do if it's already set
        if (isset($params['recurrent_payment'])) {
            return;
        }

        if (!isset($params['subscription']['id'])) {
            return;
        }
        $subscription = $this->subscriptionsRepository->find($params['subscription']['id']);
        if (!$subscription) {
            return;
        }

        // BaseSubscriptionDataProvider walks upgraded subscription → base subscription and
        // returns null if this is not an upgrade or if the base payment has no recurrent.
        $baseSubscription = $this->baseSubscriptionDataProvider->getPeriodBaseSubscription($subscription);
        if (!$baseSubscription) {
            return;
        }

        $basePayment = $this->paymentsRepository->subscriptionPayment($baseSubscription);
        if (!$basePayment) {
            return;
        }
        $recurrent = $this->recurrentPaymentsRepository->recurrent($basePayment);
        if (!$recurrent) {
            return;
        }

        $params['recurrent_payment'] = $recurrent->toArray();
        if ($recurrent->parent_payment) {
            $params['recurrent_parent_payment'] = $recurrent->parent_payment->toArray();
        }

        $notificationEvent->setParams($params);
    }
}
