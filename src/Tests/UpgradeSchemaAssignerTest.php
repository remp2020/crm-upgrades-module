<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Tests;

use Crm\ApplicationModule\Tests\DatabaseTestCase;
use Crm\SubscriptionsModule\Models\Builder\SubscriptionTypeBuilder;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypeItemsRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypesRepository;
use Crm\SubscriptionsModule\Seeders\SubscriptionExtensionMethodsSeeder;
use Crm\SubscriptionsModule\Seeders\SubscriptionLengthMethodSeeder;
use Crm\SubscriptionsModule\Seeders\SubscriptionTypeNamesSeeder;
use Crm\UpgradesModule\Models\Upgrade\UpgradeSchemaAssigner;
use Crm\UpgradesModule\Repositories\SubscriptionTypeUpgradeSchemasRepository;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Database\Table\ActiveRow;
use UnexpectedValueException;

class UpgradeSchemaAssignerTest extends DatabaseTestCase
{
    private UpgradeSchemaAssigner $upgradeSchemaAssigner;
    private SubscriptionTypeUpgradeSchemasRepository $subscriptionTypeUpgradeSchemasRepository;
    private UpgradeSchemasRepository $upgradeSchemasRepository;

    public function setUp(): void
    {
        parent::setUp();

        $this->upgradeSchemaAssigner = $this->inject(UpgradeSchemaAssigner::class);
        $this->subscriptionTypeUpgradeSchemasRepository = $this->getRepository(
            SubscriptionTypeUpgradeSchemasRepository::class,
        );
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

    public function testSetUpgradeSchemaForSubscriptionTypesAssignsAllAndKeepsExisting(): void
    {
        $first = $this->createSubscriptionType('st_upgrade_schemas_bulk_first');
        $second = $this->createSubscriptionType('st_upgrade_schemas_bulk_second');
        $schemaA = $this->upgradeSchemasRepository->add('A');
        $schemaB = $this->upgradeSchemasRepository->add('B');
        $this->subscriptionTypeUpgradeSchemasRepository->add($first, $schemaB);

        $this->upgradeSchemaAssigner->setUpgradeSchemaForSubscriptionTypes($schemaA, [$first, $second]);

        $this->assertAssignedSchemas([$schemaA, $schemaB], $first);
        $this->assertAssignedSchemas([$schemaA], $second);
    }

    public function testAssignRevivesSoftDeletedAssignment(): void
    {
        $subscriptionType = $this->createSubscriptionType('st_upgrade_schemas_revive');
        $schema = $this->upgradeSchemasRepository->add('A');

        $this->upgradeSchemaAssigner->setUpgradeSchemaForSubscriptionTypes($schema, [$subscriptionType]);
        $rowIdBefore = $this->subscriptionTypeUpgradeSchemasRepository->findByPair($subscriptionType, $schema)->id;
        $this->subscriptionTypeUpgradeSchemasRepository->remove($subscriptionType, $schema);
        $this->upgradeSchemaAssigner->setUpgradeSchemaForSubscriptionTypes($schema, [$subscriptionType]);

        $this->assertSame(
            $rowIdBefore,
            $this->subscriptionTypeUpgradeSchemasRepository->findByPair($subscriptionType, $schema)->id,
        );
        $this->assertAssignedSchemas([$schema], $subscriptionType);
    }

    public function testUnassignRemovesAssignment(): void
    {
        $subscriptionType = $this->createSubscriptionType('st_upgrade_schemas_unassign');
        $schema = $this->upgradeSchemasRepository->add('A');
        $this->subscriptionTypeUpgradeSchemasRepository->add($subscriptionType, $schema);

        $this->upgradeSchemaAssigner->unassign($subscriptionType->id, $schema->id);

        $this->assertAssignedSchemas([], $subscriptionType);
    }

    public function testUnassignMissingSubjectFailsLoud(): void
    {
        $schema = $this->upgradeSchemasRepository->add('A');

        $this->expectException(UnexpectedValueException::class);
        $this->upgradeSchemaAssigner->unassign(-1, $schema->id);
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
