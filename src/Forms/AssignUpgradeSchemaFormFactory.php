<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Forms;

use Closure;
use Crm\ApplicationModule\UI\Form;
use Crm\UpgradesModule\Models\Upgrade\UpgradeSchemaAssigner;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Localization\Translator;
use Tomaj\Form\Renderer\BootstrapRenderer;

class AssignUpgradeSchemaFormFactory
{
    public ?Closure $onSave = null;

    public function __construct(
        private readonly Translator $translator,
        private readonly UpgradeSchemasRepository $upgradeSchemasRepository,
        private readonly UpgradeSchemaAssigner $upgradeSchemaAssigner,
    ) {
    }

    public function create(array $subscriptionTypes): Form
    {
        $upgradeSchemas = $this->upgradeSchemasRepository->all()
            ->order('name')
            ->fetchPairs('id', 'name');

        $form = (new Form())
            ->setTranslator($this->translator)
            ->setRenderer(new BootstrapRenderer());

        $form->addProtection();

        $form->addSelect('upgrade_schema_id', 'upgrades.admin.assign_upgrade_schema_form.upgrade_schema', $upgradeSchemas)
            ->setPrompt('--')
            ->setRequired('upgrades.admin.assign_upgrade_schema_form.required')
            ->setHtmlAttribute('class', 'select2');

        $form->addSubmit('submit', 'upgrades.admin.assign_upgrade_schema_form.submit')
            ->getControlPrototype()
            ->setName('button');

        $form->onSuccess[] = function (Form $form, array $values) use ($subscriptionTypes): void {
            $upgradeSchema = $this->upgradeSchemasRepository->find($values['upgrade_schema_id']);
            $this->upgradeSchemaAssigner->setUpgradeSchemaForSubscriptionTypes($upgradeSchema, $subscriptionTypes);

            $this->onSave?->__invoke();
        };

        return $form;
    }
}
