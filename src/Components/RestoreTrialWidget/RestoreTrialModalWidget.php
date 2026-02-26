<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Components\RestoreTrialWidget;

use Crm\ApplicationModule\Helpers\LocalizedDateHelper;
use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\SubscriptionsModule\Repositories\SubscriptionMetaRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionsRepository;
use Crm\UpgradesModule\Models\Upgrade\TrialUpgrade;
use Crm\UpgradesModule\Models\Upgrade\UpgraderFactory;
use Nette\Database\Table\ActiveRow;
use Nette\Localization\Translator;
use Nette\Utils\Json;

class RestoreTrialModalWidget extends BaseLazyWidget
{
    private string $templateName = 'restore_trial_modal_widget.latte';

    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        private readonly SubscriptionsRepository $subscriptionsRepository,
        private readonly SubscriptionMetaRepository $subscriptionMetaRepository,
        private readonly UpgraderFactory $upgraderFactory,
        private readonly Translator $translator,
        private readonly LocalizedDateHelper $localizedDateHelper,
    ) {
        parent::__construct($lazyWidgetManager);
    }

    public function render(ActiveRow $subscription): void
    {
        if (!$this->isExpiredTrialSubscription($subscription)) {
            return;
        }

        $trialLatestEndTime = $this->subscriptionMetaRepository->getMetaValue(
            $subscription,
            TrialUpgrade::SUBSCRIPTION_META_TRIAL_LATEST_END_TIME,
        );

        $this->template->subscription = $subscription;
        $this->template->confirmMessage = $this->translator->translate(
            'upgrades.components.restore_trial_widget.confirm',
            [
                'email' => $subscription->user->email,
                'subscriptionType' => $subscription->subscription_type->name,
                'endTime' => $this->localizedDateHelper->process($trialLatestEndTime),
            ],
        );
        $this->template->setFile(__DIR__ . DIRECTORY_SEPARATOR . $this->templateName);
        $this->template->render();
    }

    public function handleRestoreTrial(int $subscriptionId): void
    {
        $subscription = $this->subscriptionsRepository->find($subscriptionId);

        $configMeta = $this->subscriptionMetaRepository->getMetaValue(
            $subscription,
            TrialUpgrade::SUBSCRIPTION_META_TRIAL_UPGRADE_CONFIG,
        );

        /** @var TrialUpgrade $trialUpgrade */
        $trialUpgrade = $this->upgraderFactory->getUpgraders()[TrialUpgrade::TYPE];
        $trialUpgrade->applyConfig(Json::decode($configMeta, forceArrays: true));

        if ($trialUpgrade->restore($subscription) === false) {
            $this->getPresenter()->flashMessage(
                $this->translator->translate('upgrades.components.restore_trial_widget.error.restoration_not_allowed'),
                'error',
            );
            $this->redirect('this');
        }

        $this->getPresenter()->flashMessage(
            $this->translator->translate('upgrades.components.restore_trial_widget.success'),
        );
        $this->redirect('this');
    }

    private function isExpiredTrialSubscription(ActiveRow $subscription): bool
    {
        return $this->subscriptionMetaRepository->exists(
            $subscription,
            TrialUpgrade::SUBSCRIPTION_META_TRIAL_EXPIRED,
        );
    }
}
