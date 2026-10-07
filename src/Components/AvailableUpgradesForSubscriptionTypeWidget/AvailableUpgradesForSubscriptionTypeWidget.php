<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Components\AvailableUpgradesForSubscriptionTypeWidget;

use Contributte\Translation\Translator;
use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\ApplicationModule\UI\Form;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypesRepository;
use Crm\UpgradesModule\Forms\AssignUpgradeSchemaFormFactory;
use Crm\UpgradesModule\Models\Upgrade\AvailableUpgraders;
use Crm\UpgradesModule\Models\Upgrade\NoDefaultSubscriptionTypeException;
use Crm\UpgradesModule\Models\Upgrade\UpgradeSchemaAssigner;
use Crm\UpgradesModule\Models\Upgrade\UpgraderFactory;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Application\Attributes\Requires;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\Json;
use UnexpectedValueException;

class AvailableUpgradesForSubscriptionTypeWidget extends BaseLazyWidget
{
    private string $templateName = 'available_upgrades_for_subscription_type_widget.latte';

    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        private readonly UpgraderFactory $upgraderFactory,
        private readonly UpgradeSchemasRepository $upgradeSchemasRepository,
        private readonly Translator $translator,
        private readonly SubscriptionTypesRepository $subscriptionTypesRepository,
        private readonly UpgradeSchemaAssigner $upgradeSchemaAssigner,
        private readonly AvailableUpgraders $availableUpgraders,
    ) {
        parent::__construct($lazyWidgetManager);
    }

    public function header(): string
    {
        return 'Available upgrades for subscription type';
    }

    public function render($subscriptionType): void
    {
        $this->template->subscriptionType = $subscriptionType;
        $this->template->assignedSchemas = $this->upgradeSchemasRepository
            ->allForSubscriptionType($subscriptionType)
            ->order('name')
            ->fetchPairs('id', 'name');
        $this->template->availableUpgrades = $this->getAvailableUpgradesForSubscriptionType($subscriptionType);
        $this->template->schemasExist = (bool) $this->upgradeSchemasRepository->totalCount();

        $this->template->setFile(__DIR__ . '/' . $this->templateName);
        $this->template->render();
    }

    #[Requires(methods: 'POST', sameOrigin: true)]
    public function handleUnassignSchema($subscriptionTypeId, $upgradeSchemaId): void
    {
        $this->upgradeSchemaAssigner->unassign((int) $subscriptionTypeId, (int) $upgradeSchemaId);

        $this->getPresenter()->flashMessage(
            $this->translator->translate('upgrades.admin.unassign_upgrade_schema.success'),
        );
        $this->getPresenter()->redirect('this');
    }

    public function createComponentAssignUpgradeSchemaForm(AssignUpgradeSchemaFormFactory $factory): Form
    {
        $subscriptionTypeId = $this->getPresenter()->getParameter('id');
        $subscriptionType = $this->subscriptionTypesRepository->find($subscriptionTypeId);
        if (!$subscriptionType) {
            throw new UnexpectedValueException("Subscription type #{$subscriptionTypeId} not found.");
        }

        $form = $factory->create([$subscriptionType]);
        $factory->onSave = function () {
            $this->getPresenter()->flashMessage(
                $this->translator->translate('upgrades.components.available_upgrades_for_subscription_type.success'),
            );
            $this->getPresenter()->redirect('this');
        };

        return $form;
    }

    /**
     * @internal Whole upgrade process depends on upgrade options. This method just lists subscription types
     *           which have upgrade options set for provided subscription type. But it doesn't guarantee
     *           that user will get these subscription types as upgrade option.
     */
    public function getAvailableUpgradesForSubscriptionType(ActiveRow $subscriptionType): array
    {
        $availableOptions = $this->availableUpgraders->getAvailableUpgradeOptions($subscriptionType);

        $upgraders = [];
        foreach ($availableOptions as $option) {
            $config = Json::decode($option->config, forceArrays: true);
            if ($config['require_tags'] ?? []) {
                // These are conditional offers (not generally available). Listing them here would be confusing.
                continue;
            }

            $upgrader = null;
            try {
                $upgrader = $this->upgraderFactory->fromUpgradeOption($option, $subscriptionType);
            } catch (NoDefaultSubscriptionTypeException $e) {
                // No need to process or log this. These exceptions are logged into user actions log
                // from within AvailableUpgraders. See upgrade.missing_default_target_subscription_type.
                continue;
            }

            if (!$upgrader) {
                // it wouldn't be an upgrade if we used this option
                continue;
            }

            $upgraders[] = $upgrader;
        }

        $targetSubscriptionTypes = [];
        foreach ($upgraders as $upgrader) {
            $targetSubscriptionTypes[] = $upgrader->getTargetSubscriptionType();
        }

        return array_unique($targetSubscriptionTypes);
    }
}
