<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Tests;

use Crm\ApplicationModule\Tests\DatabaseTestCase;
use Crm\ApplicationModule\UI\Form;
use Crm\SubscriptionsModule\Models\Builder\SubscriptionTypeBuilder;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypeItemsRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypesRepository;
use Crm\SubscriptionsModule\Seeders\SubscriptionExtensionMethodsSeeder;
use Crm\SubscriptionsModule\Seeders\SubscriptionLengthMethodSeeder;
use Crm\SubscriptionsModule\Seeders\SubscriptionTypeNamesSeeder;
use Crm\UpgradesModule\Forms\AssignUpgradeSchemaFormFactory;
use Crm\UpgradesModule\Repositories\SubscriptionTypeUpgradeSchemasRepository;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Database\Table\ActiveRow;

class AssignUpgradeSchemaFormFactoryTest extends DatabaseTestCase
{
    private AssignUpgradeSchemaFormFactory $formFactory;
    private SubscriptionTypeUpgradeSchemasRepository $subscriptionTypeUpgradeSchemasRepository;
    private UpgradeSchemasRepository $upgradeSchemasRepository;

    public function setUp(): void
    {
        parent::setUp();

        $this->formFactory = $this->inject(AssignUpgradeSchemaFormFactory::class);

        $this->subscriptionTypeUpgradeSchemasRepository = $this->getRepository(SubscriptionTypeUpgradeSchemasRepository::class);
        $this->upgradeSchemasRepository = $this->getRepository(UpgradeSchemasRepository::class);
    }

    protected function requiredRepositories(): array
    {
        return [
            SubscriptionTypesRepository::class,
            SubscriptionTypeItemsRepository::class,
            SubscriptionTypeUpgradeSchemasRepository::class,
            UpgradeSchemasRepository::class,
        ];
    }

    protected function requiredSeeders(): array
    {
        return [
            SubscriptionTypeNamesSeeder::class,
            SubscriptionExtensionMethodsSeeder::class,
            SubscriptionLengthMethodSeeder::class,
        ];
    }

    public function testAssignAddsSchemaToAllGivenSubscriptionTypes(): void
    {
        $subscriptionTypes = $this->createSubscriptionTypes();
        $schema = $this->upgradeSchemasRepository->add('A');
        $onSaveCalled = false;

        $form = $this->formFactory->create($subscriptionTypes);
        $this->formFactory->onSave = function () use (&$onSaveCalled) {
            $onSaveCalled = true;
        };
        $this->submitForm($form, ['upgrade_schema_id' => $schema->id]);

        foreach ($subscriptionTypes as $subscriptionType) {
            $this->assertAssignedSchemas([$schema], $subscriptionType);
        }
        $this->assertTrue($onSaveCalled);
    }

    public function testAssignTwiceKeepsSingleRows(): void
    {
        $subscriptionTypes = $this->createSubscriptionTypes();
        $schema = $this->upgradeSchemasRepository->add('A');

        $form = $this->formFactory->create($subscriptionTypes);
        $this->submitForm($form, ['upgrade_schema_id' => $schema->id]);
        $this->submitForm($form, ['upgrade_schema_id' => $schema->id]);

        $this->assertSame(count($subscriptionTypes), $this->subscriptionTypeUpgradeSchemasRepository->totalCount());
    }

    public function testAssignKeepsExistingOtherSchemaAssignments(): void
    {
        $subscriptionTypes = $this->createSubscriptionTypes();
        $schemaA = $this->upgradeSchemasRepository->add('A');
        $schemaB = $this->upgradeSchemasRepository->add('B');
        $this->subscriptionTypeUpgradeSchemasRepository->add($subscriptionTypes[0], $schemaB);

        $form = $this->formFactory->create($subscriptionTypes);
        $this->submitForm($form, ['upgrade_schema_id' => $schemaA->id]);

        $this->assertAssignedSchemas([$schemaA, $schemaB], $subscriptionTypes[0]);
        $this->assertAssignedSchemas([$schemaA], $subscriptionTypes[1]);
    }

    public function testAssignToSingleSubscriptionTypeLeavesOthersUntouched(): void
    {
        [$subscriptionType, $otherSubscriptionType] = $this->createSubscriptionTypes();
        $schema = $this->upgradeSchemasRepository->add('A');

        $form = $this->formFactory->create([$subscriptionType]);
        $this->submitForm($form, ['upgrade_schema_id' => $schema->id]);

        $this->assertAssignedSchemas([$schema], $subscriptionType);
        $this->assertAssignedSchemas([], $otherSubscriptionType);
    }

    private function submitForm(Form $form, array $values): void
    {
        foreach ($form->onSuccess as $handler) {
            $handler($form, $values);
        }
    }

    /**
     * @return ActiveRow[]
     */
    private function createSubscriptionTypes(): array
    {
        return [
            $this->createSubscriptionType('st_assign_form_first'),
            $this->createSubscriptionType('st_assign_form_second'),
        ];
    }

    private function createSubscriptionType(string $code): ActiveRow
    {
        /** @var SubscriptionTypeBuilder $builder */
        $builder = $this->inject(SubscriptionTypeBuilder::class);
        return $builder->createNew()
            ->setName($code)
            ->setUserLabel($code)
            ->setPrice(10)
            ->setCode($code)
            ->setLength(31)
            ->setActive(true)
            ->save();
    }

    /**
     * @param ActiveRow[] $expectedSchemas
     */
    private function assertAssignedSchemas(array $expectedSchemas, ActiveRow $subscriptionType): void
    {
        $assignedSchemaIds = $this->upgradeSchemasRepository
            ->allForSubscriptionType($subscriptionType)
            ->fetchPairs(null, 'id');
        $this->assertEqualsCanonicalizing(
            array_map(fn (ActiveRow $schema) => $schema->id, $expectedSchemas),
            $assignedSchemaIds,
        );
    }
}
