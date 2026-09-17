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
use Crm\UpgradesModule\Repositories\SubscriptionTypeUpgradeSchemasRepository;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Database\Table\ActiveRow;

class SubscriptionTypeUpgradeSchemasRepositoryTest extends DatabaseTestCase
{
    private SubscriptionTypeUpgradeSchemasRepository $subscriptionTypeUpgradeSchemasRepository;
    private UpgradeSchemasRepository $upgradeSchemasRepository;

    public function setUp(): void
    {
        parent::setUp();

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

    public function testRemoveSoftDeletesOnlyMatchedPair(): void
    {
        $first = $this->createSubscriptionType('st_pivot_remove_first');
        $second = $this->createSubscriptionType('st_pivot_remove_second');
        $schemaA = $this->upgradeSchemasRepository->add('A');
        $schemaB = $this->upgradeSchemasRepository->add('B');
        $this->subscriptionTypeUpgradeSchemasRepository->add($first, $schemaA);
        $this->subscriptionTypeUpgradeSchemasRepository->add($first, $schemaB);
        $this->subscriptionTypeUpgradeSchemasRepository->add($second, $schemaA);

        $this->subscriptionTypeUpgradeSchemasRepository->remove($first, $schemaA);

        $this->assertAssignedSchemas([$schemaB], $first);
        $this->assertAssignedSchemas([$schemaA], $second);

        $tombstone = $this->subscriptionTypeUpgradeSchemasRepository->findByPair($first, $schemaA);
        $this->assertNotNull($tombstone->deleted_at);
    }

    public function testAddDoesNotReviveSoftDeletedPair(): void
    {
        $subscriptionType = $this->createSubscriptionType('st_pivot_seeder_rerun');
        $schemaA = $this->upgradeSchemasRepository->add('A');
        $row = $this->subscriptionTypeUpgradeSchemasRepository->add($subscriptionType, $schemaA);
        $this->subscriptionTypeUpgradeSchemasRepository->remove($subscriptionType, $schemaA);

        $rerunRow = $this->subscriptionTypeUpgradeSchemasRepository->add($subscriptionType, $schemaA);

        $this->assertSame($row->id, $rerunRow->id);
        $this->assertNotNull($rerunRow->deleted_at);
        $this->assertAssignedSchemas([], $subscriptionType);
    }

    public function testFindBySubscriptionTypesSkipsSoftDeletedAndForeignRows(): void
    {
        $first = $this->createSubscriptionType('st_pivot_grouped_first');
        $second = $this->createSubscriptionType('st_pivot_grouped_second');
        $third = $this->createSubscriptionType('st_pivot_grouped_third');
        $schemaA = $this->upgradeSchemasRepository->add('A');
        $schemaB = $this->upgradeSchemasRepository->add('B');
        $this->subscriptionTypeUpgradeSchemasRepository->add($first, $schemaA);
        $firstB = $this->subscriptionTypeUpgradeSchemasRepository->add($first, $schemaB);
        $secondA = $this->subscriptionTypeUpgradeSchemasRepository->add($second, $schemaA);
        $this->subscriptionTypeUpgradeSchemasRepository->add($third, $schemaA);
        $this->subscriptionTypeUpgradeSchemasRepository->remove($first, $schemaA);

        $foundRowIds = $this->subscriptionTypeUpgradeSchemasRepository
            ->findBySubscriptionTypes([$first->id, $second->id])
            ->fetchPairs(null, 'id');

        $this->assertEqualsCanonicalizing([$firstB->id, $secondA->id], $foundRowIds);
    }

    public function testRemoveMissingPairIsNoOp(): void
    {
        $subscriptionType = $this->createSubscriptionType('st_pivot_remove_missing');
        $schemaA = $this->upgradeSchemasRepository->add('A');
        $schemaB = $this->upgradeSchemasRepository->add('B');
        $this->subscriptionTypeUpgradeSchemasRepository->add($subscriptionType, $schemaA);

        $this->subscriptionTypeUpgradeSchemasRepository->remove($subscriptionType, $schemaB);

        $this->assertAssignedSchemas([$schemaA], $subscriptionType);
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
