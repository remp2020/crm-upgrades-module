<?php
declare(strict_types=1);

namespace Crm\UpgradesModule\Events;

use Crm\ApplicationModule\Hermes\HermesMessage;
use Crm\ScenariosModule\Scenarios\TriggerHandlers\SubscriptionUpgradedTriggerHandler;
use Exception;
use League\Event\AbstractListener;
use League\Event\EventInterface;
use Tomaj\Hermes\Emitter;

class SubscriptionUpgradedEventHandler extends AbstractListener
{
    public function __construct(
        private readonly Emitter $hermesEmitter,
    ) {
    }

    public function handle(EventInterface $event)
    {
        if (!($event instanceof SubscriptionUpgradedEvent)) {
            throw new Exception('Unable to handle event, expected SubscriptionUpgradedEvent, received [' . get_class($event) . ']');
        }

        $this->hermesEmitter->emit(new HermesMessage(SubscriptionUpgradedTriggerHandler::EVENT_TYPE, [
            'subscription_id' => $event->getUpgradedSubscription()->id,
            'upgrade_type' => $event->getUpgradeType(),
        ]), HermesMessage::PRIORITY_DEFAULT);
    }
}
