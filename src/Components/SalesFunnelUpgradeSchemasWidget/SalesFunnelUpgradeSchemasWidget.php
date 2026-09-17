<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Components\SalesFunnelUpgradeSchemasWidget;

use Contributte\Translation\Translator;
use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\ApplicationModule\UI\Form;
use Crm\SalesFunnelModule\Repositories\SalesFunnelsRepository;
use Crm\UpgradesModule\Forms\AssignUpgradeSchemaFormFactory;
use Crm\UpgradesModule\Models\Upgrade\UpgradeSchemaAssigner;
use Crm\UpgradesModule\Repositories\SubscriptionTypeUpgradeSchemasRepository;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Application\Attributes\Requires;
use Nette\Database\Table\ActiveRow;

class SalesFunnelUpgradeSchemasWidget extends BaseLazyWidget
{
    private string $templateName = 'sales_funnel_upgrade_schemas_widget.latte';

    private ?array $funnelSubscriptionTypes = null;

    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        private readonly Translator $translator,
        private readonly SalesFunnelsRepository $salesFunnelsRepository,
        private readonly UpgradeSchemasRepository $upgradeSchemasRepository,
        private readonly SubscriptionTypeUpgradeSchemasRepository $subscriptionTypeUpgradeSchemasRepository,
        private readonly UpgradeSchemaAssigner $upgradeSchemaAssigner,
    ) {
        parent::__construct($lazyWidgetManager);
    }

    public function render($salesFunnel): void
    {
        $subscriptionTypes = $this->getFunnelSubscriptionTypes($salesFunnel);
        if (!count($subscriptionTypes)) {
            return;
        }

        $subscriptionTypeIds = array_map(fn (ActiveRow $subscriptionType) => $subscriptionType->id, $subscriptionTypes);
        $assignedSchemas = array_fill_keys($subscriptionTypeIds, []);
        $assignments = $this->subscriptionTypeUpgradeSchemasRepository
            ->findBySubscriptionTypes($subscriptionTypeIds)
            ->order('upgrade_schema.name');
        foreach ($assignments as $assignment) {
            $assignedSchemas[$assignment->subscription_type_id][$assignment->upgrade_schema_id]
                = $assignment->upgrade_schema->name;
        }

        $this->template->salesFunnel = $salesFunnel;
        $this->template->subscriptionTypes = $subscriptionTypes;
        $this->template->assignedSchemas = $assignedSchemas;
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
        $salesFunnel = $this->salesFunnelsRepository->find($this->getPresenter()->getParameter('id'));
        $form = $factory->create($this->getFunnelSubscriptionTypes($salesFunnel));
        $factory->onSave = function () {
            $this->getPresenter()->flashMessage(
                $this->translator->translate('upgrades.components.sales_funnel_upgrade_schemas_widget.success'),
            );
            $this->getPresenter()->redirect('this');
        };

        return $form;
    }

    private function getFunnelSubscriptionTypes(ActiveRow $salesFunnel): array
    {
        return $this->funnelSubscriptionTypes
            ??= $this->salesFunnelsRepository->getSalesFunnelSubscriptionTypes($salesFunnel);
    }
}
