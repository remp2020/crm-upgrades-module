<?php

namespace Crm\UpgradesModule\Components\FreeRecurrentWidget;

use Crm\ApplicationModule\Models\Config\ApplicationConfig;
use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\ApplicationModule\Models\Widget\PublicWidget;
use Crm\ApplicationModule\Presenters\FrontendPresenter;
use Crm\ApplicationModule\UI\Form;
use Crm\PaymentsModule\Models\RecurrentPaymentsResolver;
use Crm\PaymentsModule\Repositories\RecurrentPaymentsRepository;
use Crm\UpgradesModule\Models\Upgrade\AvailableUpgraders;
use Crm\UpgradesModule\Models\Upgrade\FreeRecurrentUpgrade;
use Crm\UpgradesModule\Models\Upgrade\SubsequentUpgradeInterface;
use Nette\Localization\Translator;
use Nette\Security\User;
use Nette\Utils\Json;
use Tracy\Debugger;
use Tracy\ILogger;

/**
 * @method FrontendPresenter getPresenter()
 */
#[PublicWidget]
class FreeRecurrentWidget extends BaseLazyWidget
{
    private $applicationConfig;

    private $translator;

    private $availableUpgraders;

    private $recurrentPaymentsRepository;

    private $recurrentPaymentsResolver;

    private $user;

    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        ApplicationConfig $applicationConfig,
        Translator $translator,
        AvailableUpgraders $availableUpgraders,
        RecurrentPaymentsRepository $recurrentPaymentsRepository,
        RecurrentPaymentsResolver $recurrentPaymentsResolver,
        User $user,
    ) {
        parent::__construct($lazyWidgetManager);
        $this->applicationConfig = $applicationConfig;
        $this->translator = $translator;
        $this->availableUpgraders = $availableUpgraders;
        $this->recurrentPaymentsRepository = $recurrentPaymentsRepository;
        $this->recurrentPaymentsResolver = $recurrentPaymentsResolver;
        $this->user = $user;
    }

    public function identifier()
    {
        return 'freerecurrentwidget';
    }

    public function render(array $params)
    {
        if (!$this->user->isLoggedIn()) {
            return;
        }

        if (!$params['upgrader'] instanceof FreeRecurrentUpgrade) {
            return;
        }

        $subsequentUpgrades = $params['upgrader'] instanceof SubsequentUpgradeInterface
            && $params['upgrader']->getSubsequentUpgrader()
            && $params['upgrader']->getFollowingSubscriptions();

        $this['upgradeForm']['upgrader_idx']->setValue($params['upgrader_idx']);
        $this['upgradeForm']['upgrade_option_tags']->setValue(Json::encode($params['upgrade_option_tags'] ?? null));
        $this['upgradeForm']['content_access']->setValue(Json::encode($params['content_access']));

        $basePayment = $params['upgrader']->getBasePayment();
        $recurrentPayment = $this->recurrentPaymentsRepository->recurrent($basePayment);
        $currentlyFollowingSubscriptionType = $this->recurrentPaymentsResolver->resolveSubscriptionType($recurrentPayment);
        $futureFollowingSubscriptionType = $params['upgrader']->getFutureFollowingSubscriptionType($recurrentPayment);

        $this->template->currentlyFollowingSubscriptionType = $currentlyFollowingSubscriptionType;
        $this->template->futureFollowingSubscriptionType = $futureFollowingSubscriptionType;
        $this->template->subsequentUpgrades = $subsequentUpgrades;
        $this->template->upgrader = $params['upgrader'];
        $this->template->cmsUrl = $this->applicationConfig->get('cms_url');
        $this->template->setFile(__DIR__ . '/free_recurrent_widget.latte');
        $this->template->render();
    }

    public function createComponentUpgradeForm()
    {
        $form = new Form;
        $form->addHidden('upgrader_idx')->setRequired();
        $form->addHidden('content_access');
        $form->addHidden('upgrade_option_tags');
        $form->onSuccess[] = [$this, 'upgrade'];
        return $form;
    }

    public function upgrade($form, $values)
    {
        $targetContentAccess = Json::decode($values->content_access);
        $requiredTags = Json::decode($values->upgrade_option_tags) ?? [];

        $upgraders = $this->availableUpgraders->all($this->user->getId(), $targetContentAccess, $requiredTags);
        if (!isset($upgraders[$values->upgrader_idx])) {
            Debugger::log('attempt to upgrade with invalid upgrader index', ILogger::INFO);
            $this->getPresenter()->flashMessage($this->translator->translate('upgrades.frontend.upgrade.error.message'), 'error');
            $this->getPresenter()->redirect('error');
        }

        $upgrader = $upgraders[$values->upgrader_idx];
        if (!$upgrader instanceof FreeRecurrentUpgrade) {
            Debugger::log('attempt to use invalid upgrader in FreeRecurrentWidget: ' . get_class($upgrader), ILogger::INFO);
            $this->getPresenter()->flashMessage($this->translator->translate('upgrades.frontend.upgrade.error.message'), 'error');
            $this->getPresenter()->redirect('error');
        }

        $result = null;
        try {
            $result = $upgrader->upgrade();
        } catch (\Exception $e) {
            Debugger::log($e->getMessage(), ILogger::EXCEPTION);
            $this->getPresenter()->flashMessage($this->translator->translate('upgrades.frontend.upgrade.payment_gateway_timeout'), 'error');
            $this->getPresenter()->redirect('error');
        }

        if (!$result) {
            $this->getPresenter()->flashMessage($this->translator->translate('upgrades.frontend.upgrade.error.message'), 'error');
            $this->getPresenter()->redirect('error');
        }

        $this->getPresenter()->flashMessage($this->translator->translate('upgrades.frontend.upgrade.success'));

        $subscriptionUpgradeRow = $upgrader->getBaseSubscription()
            ->related('subscription_upgrades', 'base_subscription_id')
            ->fetch();

        $this->getPresenter()->redirect('success', [
            'subscriptionId' => $subscriptionUpgradeRow->upgraded_subscription_id,
        ]);
    }
}
