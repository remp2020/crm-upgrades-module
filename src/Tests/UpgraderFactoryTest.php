<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Tests;

use Crm\ApplicationModule\Tests\DatabaseTestCase;
use Crm\SubscriptionsModule\Models\Builder\SubscriptionTypeBuilder;
use Crm\SubscriptionsModule\Repositories\ContentAccessRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypeContentAccessRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypeItemsRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypesRepository;
use Crm\SubscriptionsModule\Seeders\SubscriptionExtensionMethodsSeeder;
use Crm\SubscriptionsModule\Seeders\SubscriptionLengthMethodSeeder;
use Crm\SubscriptionsModule\Seeders\SubscriptionTypeNamesSeeder;
use Crm\UpgradesModule\Models\Upgrade\PaidRecurrentUpgrade;
use Crm\UpgradesModule\Models\Upgrade\UpgraderFactory;
use Crm\UpgradesModule\Repositories\SubscriptionTypeUpgradeSchemasRepository;
use Crm\UpgradesModule\Repositories\UpgradeOptionsRepository;
use Crm\UpgradesModule\Repositories\UpgradeSchemasRepository;
use Nette\Database\Table\ActiveRow;

class UpgraderFactoryTest extends DatabaseTestCase
{
    private UpgraderFactory $upgraderFactory;
    private ContentAccessRepository $contentAccessRepository;
    private UpgradeSchemasRepository $upgradeSchemasRepository;
    private UpgradeOptionsRepository $upgradeOptionsRepository;
    private SubscriptionTypeUpgradeSchemasRepository $subscriptionTypeUpgradeSchemasRepository;

    public function setUp(): void
    {
        parent::setUp();

        $this->upgraderFactory = $this->inject(UpgraderFactory::class);
        $this->contentAccessRepository = $this->getRepository(ContentAccessRepository::class);
        $this->upgradeSchemasRepository = $this->getRepository(UpgradeSchemasRepository::class);
        $this->upgradeOptionsRepository = $this->getRepository(UpgradeOptionsRepository::class);
        $this->subscriptionTypeUpgradeSchemasRepository = $this->getRepository(SubscriptionTypeUpgradeSchemasRepository::class);
    }

    protected function requiredRepositories(): array
    {
        return [
            SubscriptionTypesRepository::class,
            SubscriptionTypeItemsRepository::class,
            SubscriptionTypeContentAccessRepository::class,
            ContentAccessRepository::class,
            UpgradeSchemasRepository::class,
            UpgradeOptionsRepository::class,
            SubscriptionTypeUpgradeSchemasRepository::class,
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

    public function testSoftDeletedSchemaDoesNotProvideDirectUpgradeTarget(): void
    {
        $this->contentAccessRepository->add('basic', 'basic');
        $this->contentAccessRepository->add('premium', 'premium');

        $base = $this->createSubscriptionType('base', 5, ['basic']);
        $directTarget = $this->createSubscriptionType('direct', 10, ['premium']);
        $defaultTarget = $this->createSubscriptionType('default', 12, ['basic', 'premium'], default: true);

        $activeSchema = $this->upgradeSchemasRepository->add('active');
        $removedSchema = $this->upgradeSchemasRepository->add('removed');
        $configOption = $this->upgradeOptionsRepository->add(
            $activeSchema,
            PaidRecurrentUpgrade::TYPE,
            ['require_content' => ['premium']],
        );
        $this->upgradeOptionsRepository->add(
            $removedSchema,
            PaidRecurrentUpgrade::TYPE,
            ['require_content' => ['premium']],
            $directTarget,
        );
        $this->subscriptionTypeUpgradeSchemasRepository->add($base, $activeSchema);
        $this->subscriptionTypeUpgradeSchemasRepository->add($base, $removedSchema);
        $this->subscriptionTypeUpgradeSchemasRepository->remove($base, $removedSchema);

        $upgrader = $this->upgraderFactory->fromUpgradeOption($configOption, $base);

        $this->assertSame($defaultTarget->id, $upgrader->getTargetSubscriptionType()->id);
    }

    private function createSubscriptionType(
        string $code,
        int $price,
        array $contentAccess,
        bool $default = false,
    ): ActiveRow {
        /** @var SubscriptionTypeBuilder $builder */
        $builder = $this->inject(SubscriptionTypeBuilder::class);
        return $builder->createNew()
            ->setName($code)
            ->setUserLabel($code)
            ->setPrice($price)
            ->setCode($code)
            ->setLength(31)
            ->setActive(true)
            ->setDefault($default)
            ->setContentAccessOption(...$contentAccess)
            ->save();
    }
}
