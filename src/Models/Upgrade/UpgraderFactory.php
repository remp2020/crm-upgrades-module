<?php

namespace Crm\UpgradesModule\Models\Upgrade;

use Crm\ApplicationModule\Models\NowTrait;
use Crm\ApplicationModule\Models\ResettableInterface;
use Crm\SubscriptionsModule\Repositories\ContentAccessRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypesRepository;
use Crm\UpgradesModule\Events\BeforeResolveSubscriptionTypeEvent;
use Crm\UpgradesModule\Repositories\UpgradeOptionsRepository;
use League\Event\Emitter;
use Nette\Caching\Cache;
use Nette\Caching\Storage;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\Json;

class UpgraderFactory implements ResettableInterface
{
    use NowTrait;

    private const CACHE_KEY = 'upgrader_content_access_pairs';

    /** @var UpgraderInterface[] */
    private array $upgraders = [];

    private ?UpgraderInterface $subsequentUpgrader = null;

    public function __construct(
        private readonly SubscriptionTypesRepository $subscriptionTypesRepository,
        private readonly Storage $cacheStorage,
        private readonly ContentAccessRepository $contentAccessRepository,
        private readonly UpgradeOptionsRepository $upgradeOptionsRepository,
        private readonly Emitter $emitter,
    ) {
    }

    public function registerUpgrader(UpgraderInterface $upgrader)
    {
        $this->upgraders[$upgrader->getType()] = $upgrader;
    }

    public function setSubsequentUpgrader(?UpgraderInterface $subsequentUpgrader)
    {
        $this->subsequentUpgrader = $subsequentUpgrader;
    }

    /**
     * @return UpgraderInterface[]
     */
    public function getUpgraders(): array
    {
        $result = [];
        foreach ($this->upgraders as $type => $upgrader) {
            $u = clone $upgrader;
            $u->setNow($this->getNow());
            if ($u instanceof SubsequentUpgradeInterface && $this->subsequentUpgrader) {
                $subsequentUpgrader = clone $this->subsequentUpgrader;
                $subsequentUpgrader->setNow($this->getNow());
                $u->setSubsequentUpgrader($subsequentUpgrader);
            }
            $result[$type] = $u;
        }
        return $result;
    }

    public function fromUpgradeOption(ActiveRow $upgradeOption, ActiveRow $baseSubscriptionType): ?UpgraderInterface
    {
        if (!isset($this->upgraders[$upgradeOption->type])) {
            throw new \Exception('Upgrader with given type is not registered: ' . $upgradeOption->type);
        }
        $upgrader = clone $this->upgraders[$upgradeOption->type];
        $upgrader->setNow($this->getNow());

        if ($this->subsequentUpgrader && $upgrader instanceof SubsequentUpgradeInterface) {
            $upgrader->setSubsequentUpgrader($this->subsequentUpgrader);
        }

        if ($upgradeOption->subscription_type_id) {
            $subscriptionType = $this->subscriptionTypesRepository->find($upgradeOption->subscription_type_id);
            $upgrader->setTargetSubscriptionType($subscriptionType);
        } else {
            // determine subscription type based on target content type(s) defined in config json
            $config = Json::decode($upgradeOption->config, Json::FORCE_ARRAY);
            if (!isset($config['require_content'])) {
                throw new \Exception("Cannot determine target subscription type for upgrade option [{$upgradeOption->id}], config missing");
            }

            $beforeResolveTargetSubscriptionTypeEvent = new BeforeResolveSubscriptionTypeEvent(
                baseSubscriptionType: $baseSubscriptionType,
                upgradeConfig: $config,
            );
            $this->emitter->emit($beforeResolveTargetSubscriptionTypeEvent);
            $subscriptionType = $beforeResolveTargetSubscriptionTypeEvent->getResolvedSubscriptionType();

            if (!$subscriptionType) {
                $subscriptionType = $this->resolveTargetSubscriptionType(
                    baseSubscriptionType: $baseSubscriptionType,
                    config: $config,
                );
            }

            if (!$subscriptionType) {
                // upgrade option wouldn't give us any extra content access, we already have what's required
                return null;
            }
            $upgrader->setTargetSubscriptionType($subscriptionType);
        }

        return $upgrader;
    }

    public function resolveTargetSubscriptionType(
        ActiveRow $baseSubscriptionType,
        array $config,
    ): ?ActiveRow {
        // target subscription type should also include all current contents
        $currentContent = [];
        foreach ($baseSubscriptionType->related('subscription_type_content_access') as $subscriptionTypeContentAccess) {
            $currentContent[] = $subscriptionTypeContentAccess->content_access->name;
        }

        // check if the upgrade option actually gives us any extra content
        if (empty(array_diff($config['require_content'], $currentContent))) {
            return null;
        }

        // Allow some headroom for slightly different subscription type lengths when upgrading. This exists
        // to allow direct (!) subscription type upgrades from 31->28 days, or from 364->365 days.
        //
        // Some limitation still needs to exist, otherwise upgrade schema could unintentionally display
        // users upgrade from 31 days to 365 days (skipping the intended upgrade 31->31) just because
        // it would have better profitability score.
        $targetSubscriptionTypeLengthFrom = (int) $baseSubscriptionType->length * 0.85;
        $targetSubscriptionTypeLengthTo = (int) $baseSubscriptionType->length * 1.15;

        $directUpgradeOptions = $this->upgradeOptionsRepository->getTable()
            ->where('upgrade_options.subscription_type_id IS NOT NULL')
            ->where('subscription_type.length BETWEEN ? AND ?', $targetSubscriptionTypeLengthFrom, $targetSubscriptionTypeLengthTo)
            ->where('upgrade_schema:subscription_type_upgrade_schemas.subscription_type_id = ?', $baseSubscriptionType->id)
            ->where('upgrade_schema:subscription_type_upgrade_schemas.deleted_at IS NULL')
            ->fetchAll();

        $directUpgradeOption = null;
        foreach ($directUpgradeOptions as $directUpgradeOptionCandidate) {
            $optionContentAccess = $this->contentAccessRepository
                ->pairsForSubscriptionType($directUpgradeOptionCandidate->subscription_type, 'name', 'name');
            $unmatchedContentAccess = array_diff($config['require_content'], $optionContentAccess);
            if (count($unmatchedContentAccess) === 0) {
                $directUpgradeOption = $directUpgradeOptionCandidate;
                break;
            }
        }

        // this is a simplification that expects that all the possible upgrade_options always point to the same
        // target subscription types, no matter the upgrade type.
        if ($directUpgradeOption) {
            return $directUpgradeOption->subscription_type;
        }

        $subscriptionType = $this->resolveDefaultSubscriptionType(
            currentContentAccess: $currentContent,
            length: $baseSubscriptionType->length,
            config: $config,
        );

        if (!$subscriptionType) {
            // If baseSubscriptionType uses nonstandard initial length, this might happen. Let's try to use
            // extending_length (if it's set) to search for default subscription type.
            if ($baseSubscriptionType->extending_length) {
                $subscriptionType = $this->resolveDefaultSubscriptionType(
                    currentContentAccess: $currentContent,
                    length: $baseSubscriptionType->extending_length,
                    config: $config,
                );
            }

            if (!$subscriptionType) {
                throw new NoDefaultSubscriptionTypeException(
                    "Cannot determine target subscription type for base subscription type [{$baseSubscriptionType->code}], default subscription type not set.",
                    [
                        'require_content' => array_unique(array_merge($currentContent, $config['require_content'] ?? [])),
                        'omit_content' => $config['omit_content'] ?? [],
                    ],
                );
            }
        }

        return $subscriptionType;
    }

    private function resolveDefaultSubscriptionType(array $currentContentAccess, int $length, array $config): ?ActiveRow
    {
        $subscriptionType = $this->subscriptionTypesRepository->getTable()
            ->where([
                'active' => true,
                'default' => true,
                'length' => $length,
            ])
            ->order('price')
            ->limit(1);

        $contentAccessPairs = $this->cacheStorage->read(self::CACHE_KEY);
        if (!$contentAccessPairs) {
            $contentAccessPairs = $this->contentAccessRepository->getTable()->fetchPairs('name', 'id');
            $this->cacheStorage->write(self::CACHE_KEY, $contentAccessPairs, [Cache::EXPIRE => 300]);
        }

        $requiredContentAccess = array_unique(array_merge($currentContentAccess, $config['require_content']));
        sort($requiredContentAccess);

        // add conditions to filter only subscription types with all the current and target contents
        foreach ($requiredContentAccess as $content) {
            if (isset($config['omit_content']) && in_array($content, $config['omit_content'], true)) {
                continue;
            }

            $stcaAlias = "stca_$content";
            $subscriptionType
                ->alias(":subscription_type_content_access", $stcaAlias)
                ->joinWhere($stcaAlias, "{$stcaAlias}.content_access_id = ?", $contentAccessPairs[$content])
                ->where("{$stcaAlias}.id IS NOT NULL");
        }

        // add conditions to exclude all the content accesses defined within omit_content configuration
        foreach ($config['omit_content'] ?? [] as $forbiddenContent) {
            $stcaAlias = "stca_$forbiddenContent";
            $subscriptionType
                ->alias(":subscription_type_content_access", $stcaAlias)
                ->joinWhere($stcaAlias, "{$stcaAlias}.content_access_id = ?", $contentAccessPairs[$forbiddenContent])
                ->where("{$stcaAlias}.id IS NULL");
        }

        return $subscriptionType->fetch();
    }

    public function reset(): void
    {
        $this->cacheStorage->remove(self::CACHE_KEY);
    }
}
