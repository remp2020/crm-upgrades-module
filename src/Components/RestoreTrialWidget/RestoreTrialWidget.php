<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Components\RestoreTrialWidget;

use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\SubscriptionsModule\Repositories\SubscriptionMetaRepository;
use Crm\UpgradesModule\Models\Upgrade\TrialUpgrade;
use Nette\Database\Table\ActiveRow;

class RestoreTrialWidget extends BaseLazyWidget
{
    private string $templateName = 'restore_trial_widget.latte';

    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        private readonly SubscriptionMetaRepository $subscriptionMetaRepository,
    ) {
        parent::__construct($lazyWidgetManager);
    }

    public function render(ActiveRow $subscription): void
    {
        if (!$this->isExpiredTrialSubscription($subscription)) {
            return;
        }

        $this->template->subscription = $subscription;
        $this->template->setFile(__DIR__ . DIRECTORY_SEPARATOR . $this->templateName);
        $this->template->render();
    }

    private function isExpiredTrialSubscription(ActiveRow $subscription): bool
    {
        return $this->subscriptionMetaRepository->exists(
            $subscription,
            TrialUpgrade::SUBSCRIPTION_META_TRIAL_EXPIRED,
        );
    }
}
