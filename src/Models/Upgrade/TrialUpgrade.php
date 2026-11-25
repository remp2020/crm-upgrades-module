<?php

declare(strict_types=1);

namespace Crm\UpgradesModule\Models\Upgrade;

use Crm\ApplicationModule\Hermes\HermesMessage;
use Crm\ApplicationModule\Models\DataProvider\DataProviderManager;
use Crm\PaymentsModule\Models\RecurrentPayment\RecurrentPaymentStateEnum;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\PaymentsModule\Repositories\RecurrentPaymentsRepository;
use Crm\SubscriptionsModule\Repositories\ContentAccessRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionMetaRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionTypesRepository;
use Crm\SubscriptionsModule\Repositories\SubscriptionsRepository;
use Crm\UpgradesModule\Events\BeforeResolveSubscriptionTypeEvent;
use Crm\UpgradesModule\Repositories\SubscriptionUpgradesRepository;
use Crm\UpgradesModule\UpgradesModule;
use DateInterval;
use Exception;
use League\Event\Emitter;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;
use Nette\Utils\DateTime;
use Nette\Utils\Json;
use Tomaj\Hermes\Emitter as HermesEmitter;
use Tracy\Debugger;
use Tracy\ILogger;

class TrialUpgrade implements UpgraderInterface, SubsequentUpgradeInterface
{
    public const TYPE = 'trial';
    public const SUBSCRIPTION_META_TRIAL_ACCEPTED = 'trial_accepted';
    public const SUBSCRIPTION_META_TRIAL_LATEST_END_TIME = 'trial_latest_end_time';
    public const SUBSCRIPTION_META_TRIAL_EXPIRED = 'trial_expired';
    public const SUBSCRIPTION_META_TRIAL_UPGRADE_CONFIG = 'trial_upgrade_config';
    public const SUBSCRIPTION_META_TRIAL_FINALIZED = 'trial_finalized';
    public const SUBSCRIPTION_META_TRIAL_FINALIZED_SUBSCRIPTION_UPGRADE_ID = 'trial_finalized_subscription_upgrade_id';
    public const SUBSCRIPTION_META_TRIAL_EARLY_CONVERTED = 'trial_early_converted';
    public const UPGRADE_OPTION_CONFIG_ELIGIBLE_CONTENT_ACCESS = 'eligible_content';
    public const UPGRADE_OPTION_CONFIG_SUBSCRIPTION_TYPE_CODE = 'trial_subscription_type_code';
    public const UPGRADE_OPTION_CONFIG_SALES_FUNNEL_ID = 'sales_funnel_id';

    use UpgraderTrait;
    use ShortenSubscriptionTrait;
    use SplitSubscriptionTrait;

    private ActiveRow $trialSubscriptionType;
    private array $eligibleContentAccess;
    private int $trialPeriodDays;
    private string $salesFunnelId = 'trial_upgrade';

    private bool $configured = false;

    public function __construct(
        private readonly PaymentsRepository $paymentsRepository,
        private readonly RecurrentPaymentsRepository $recurrentPaymentsRepository,
        private readonly SubscriptionsRepository $subscriptionsRepository,
        private readonly SubscriptionMetaRepository $subscriptionMetaRepository,
        private readonly SubscriptionUpgradesRepository $subscriptionUpgradesRepository,
        private readonly SubsequentUpgradeSubscriptions $subsequentUpgradeSubscriptions,
        private readonly Emitter $emitter,
        private readonly HermesEmitter $hermesEmitter,
        private readonly DataProviderManager $dataProviderManager,
        private readonly UpgraderFactory $upgraderFactory,
        private readonly SubscriptionTypesRepository $subscriptionTypesRepository,
        private readonly ContentAccessRepository $contentAccessRepository,
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function isUsable(): bool
    {
        if (!$this->configured) {
            return false;
        }

        // Check only the latest trial - restored trials create new subscriptions without trial_expired meta.
        $latestTrialMeta = $this->subscriptionMetaRepository->getTable()
            ->where('subscription.user_id = ?', $this->baseSubscription->user_id)
            ->where('subscription.subscription_type_id = ?', $this->trialSubscriptionType->id)
            ->where('key IN ?', [self::SUBSCRIPTION_META_TRIAL_ACCEPTED, self::SUBSCRIPTION_META_TRIAL_EXPIRED])
            ->order('subscription_id DESC')
            ->limit(1)
            ->fetch();

        if ($latestTrialMeta) {
            $latestTrialSubscription = $latestTrialMeta->subscription;
            $latestTrialHasExpired = $this->subscriptionMetaRepository->exists(
                $latestTrialSubscription,
                self::SUBSCRIPTION_META_TRIAL_EXPIRED,
            );

            if ($latestTrialHasExpired) {
                return false;
            }
        }

        $contentAccess = $this->contentAccessRepository->pairsForSubscriptionType($this->baseSubscription->subscription_type, 'name', 'name');

        $diff = array_diff($this->eligibleContentAccess ?? ['web'], $contentAccess);
        if (!empty($diff)) {
            return false;
        }

        return true;
    }

    public function applyConfig(array $config): UpgraderInterface
    {
        $this->configured = false;

        if (!isset($config[self::UPGRADE_OPTION_CONFIG_SUBSCRIPTION_TYPE_CODE])) {
            Debugger::log(
                sprintf(
                    'Trial upgrade used without configuring %s. Add %s into upgrade_options.config',
                    self::UPGRADE_OPTION_CONFIG_SUBSCRIPTION_TYPE_CODE,
                    self::UPGRADE_OPTION_CONFIG_SUBSCRIPTION_TYPE_CODE,
                ),
                ILogger::ERROR,
            );
            return $this;
        }

        if (isset($config[self::UPGRADE_OPTION_CONFIG_ELIGIBLE_CONTENT_ACCESS])) {
            $this->eligibleContentAccess = $config[self::UPGRADE_OPTION_CONFIG_ELIGIBLE_CONTENT_ACCESS];
        }

        $subscriptionType = $this->subscriptionTypesRepository->findByCode($config[self::UPGRADE_OPTION_CONFIG_SUBSCRIPTION_TYPE_CODE]);
        if (!$subscriptionType) {
            Debugger::log("Subscription type for trial upgrade doesn't exist: {$config[self::UPGRADE_OPTION_CONFIG_SUBSCRIPTION_TYPE_CODE]}");
            return $this;
        }

        $this->trialSubscriptionType = $subscriptionType;
        $this->trialPeriodDays = $subscriptionType->length;
        $this->salesFunnelId ??= $config[self::UPGRADE_OPTION_CONFIG_SALES_FUNNEL_ID];

        $this->config = $config;

        $this->configured = true;
        return $this;
    }

    public function profitability(): float
    {
        return $this->trialPeriodDays;
    }

    public function upgrade(?DateTime $trialPeriodEnd = null): bool
    {
        $eventParams = [
            'user_id' => $this->basePayment->user_id,
            'sales_funnel_id' => $this->salesFunnelId,
            'transaction_id' => self::TYPE,
            'product_ids' => [(string)$this->basePayment->subscription_type_id],
            'revenue' => 0,
        ];
        $this->hermesEmitter->emit(
            new HermesMessage(
                'sales-funnel',
                array_merge(['type' => 'payment'], $eventParams, $this->getTrackerParams()),
            ),
            HermesMessage::PRIORITY_DEFAULT,
        );

        $trialPeriodEnd = $trialPeriodEnd ?? $this->getTrialPeriodEnd();
        $selectedTrialEndTime = $this->baseSubscription->end_time;

        if ($selectedTrialEndTime > $trialPeriodEnd) {
            $selectedTrialEndTime = clone $trialPeriodEnd;
        } else {
            $latestWebSubscription = $this->getLatestEligibleSubscription($this->baseSubscription->user_id)
                ->where('end_time > ?', $selectedTrialEndTime)
                ->fetch();

            if ($latestWebSubscription && $latestWebSubscription->end_time > $selectedTrialEndTime) {
                $selectedTrialEndTime = min($trialPeriodEnd, $latestWebSubscription->end_time);
            }
        }

        $trialSubscription = $this->subscriptionsRepository->add(
            subscriptionType: $this->trialSubscriptionType,
            isRecurrent: (bool) $this->baseSubscription->is_recurrent,
            isPaid: false,
            user: $this->baseSubscription->user,
            type: UpgradesModule::SUBSCRIPTION_TYPE_UPGRADE,
            startTime: $this->now(),
            endTime: $selectedTrialEndTime,
        );

        $this->subscriptionMetaRepository->add(
            subscription: $trialSubscription,
            key: self::SUBSCRIPTION_META_TRIAL_ACCEPTED,
            value: $this->now()->format(DATE_RFC3339),
        );
        $this->subscriptionMetaRepository->add(
            subscription: $trialSubscription,
            key: self::SUBSCRIPTION_META_TRIAL_LATEST_END_TIME,
            value: $trialPeriodEnd->format(DATE_RFC3339),
        );
        $this->subscriptionMetaRepository->add(
            subscription: $trialSubscription,
            key: self::SUBSCRIPTION_META_TRIAL_UPGRADE_CONFIG,
            value: Json::encode($this->config),
        );

        return true;
    }

    public function expire(ActiveRow $trialSubscription)
    {
        $this->subscriptionMetaRepository->setMeta(
            subscription: $trialSubscription,
            key: TrialUpgrade::SUBSCRIPTION_META_TRIAL_EXPIRED,
            value: 1,
        );
        $this->subscriptionsRepository->update($trialSubscription, [
            'end_time' => $this->now(),
        ]);
    }

    public function restore(ActiveRow $expiredTrialSubscription): bool
    {
        $latestEndTimeValue = $this->subscriptionMetaRepository->getMetaValue(
            $expiredTrialSubscription,
            self::SUBSCRIPTION_META_TRIAL_LATEST_END_TIME,
        );

        $originalTrialPeriodEnd = DateTime::from($latestEndTimeValue);
        if ($this->now() > $originalTrialPeriodEnd) {
            return false;
        }

        $baseSubscription = $this->getActiveEligibleSubscription($expiredTrialSubscription->user_id)->fetch();
        if (!$baseSubscription) {
            return false;
        }

        $basePayment = $this->paymentsRepository->subscriptionPayment($baseSubscription);
        if (!$basePayment) {
            return false;
        }

        $this->setBaseSubscription($baseSubscription);
        $this->setBasePayment($basePayment);

        return $this->upgrade($originalTrialPeriodEnd);
    }

    public function finalize(ActiveRow $trialSubscription)
    {
        $trialFinalized = $this->subscriptionMetaRepository
            ->getMeta($trialSubscription, TrialUpgrade::SUBSCRIPTION_META_TRIAL_FINALIZED)
            ->fetch();

        if ($trialFinalized) {
            return true;
        }

        $trialEarlyConverted = $this->subscriptionMetaRepository
            ->getMeta($trialSubscription, TrialUpgrade::SUBSCRIPTION_META_TRIAL_EARLY_CONVERTED)
            ->fetch();

        if ($trialEarlyConverted) {
            return true;
        }

        $latestEndTime = $this->subscriptionMetaRepository
            ->getMeta($trialSubscription, TrialUpgrade::SUBSCRIPTION_META_TRIAL_LATEST_END_TIME)
            ->fetch();
        if ($this->now() < DateTime::from($latestEndTime->value)) {
            // We are attempting to finalize upgrade before end of the trial period. This can only happen after the trial
            // period ended, otherwise user would lose an option to cancel trial within the allowed period.
            throw new Exception("Unable to finalize trial subscription '{$trialSubscription->id}', trial period is still ongoing.");
        }

        $baseSubscription = $this->getActiveEligibleSubscription($trialSubscription->user_id)->fetch();
        if (!$baseSubscription) {
            throw new Exception("Unable to finalize trial subscription '{$trialSubscription->id}', no active eligible subscription found.");
        }
        $originalEndTime = $baseSubscription->end_time;

        // User might have already upgraded manually during the trial period; don't upgrade again.
        $trialContentAccess = $this->contentAccessRepository->pairsForSubscriptionType($trialSubscription->subscription_type, 'name', 'name');
        $baseContentAccess = $this->contentAccessRepository->pairsForSubscriptionType($baseSubscription->subscription_type, 'name', 'name');
        if (empty(array_diff($trialContentAccess, $baseContentAccess))) {
            $this->subscriptionMetaRepository->add(
                subscription: $trialSubscription,
                key: TrialUpgrade::SUBSCRIPTION_META_TRIAL_EARLY_CONVERTED,
                value: true,
            );
            return true;
        }

        $basePayment = $this->paymentsRepository->subscriptionPayment($baseSubscription);

        $targetContentAccess = array_values($trialContentAccess);

        $upgradeConfig = Json::decode(
            json: $this->subscriptionMetaRepository->getMeta(
                subscription: $trialSubscription,
                key: self::SUBSCRIPTION_META_TRIAL_UPGRADE_CONFIG,
            )->fetch()->value,
            forceArrays: true,
        );
        // ensure we have these two fields
        $upgradeConfig['require_content'] = $targetContentAccess;
        $upgradeConfig['omit_content'] = $upgradeConfig['omit_content'] ?? [];

        $beforeResolveTargetSubscriptionTypeEvent = new BeforeResolveSubscriptionTypeEvent(
            baseSubscriptionType: $basePayment->subscription_type,
            upgradeConfig: $upgradeConfig,
        );
        $this->emitter->emit($beforeResolveTargetSubscriptionTypeEvent);

        $targetSubscriptionType = $beforeResolveTargetSubscriptionTypeEvent->getResolvedSubscriptionType();
        if (!$targetSubscriptionType) {
            $targetSubscriptionType = $this->upgraderFactory->resolveTargetSubscriptionType(
                baseSubscriptionType: $basePayment->subscription_type,
                config: $upgradeConfig,
            );
        }
        if (!$targetSubscriptionType) {
            Debugger::log("Unable to finalize trial upgrade, subscription '{$baseSubscription->id} can't resolve target subscription type for '{$basePayment->subscription_type->code}'.");
            return false;
        }

        $upgrader = $this->getSubsequentUpgrader()
            ->setTargetSubscriptionType($targetSubscriptionType)
            ->setBaseSubscription($baseSubscription)
            ->setBasePayment($basePayment)
            ->applyConfig($upgradeConfig);

        if ($upgrader instanceof SubsequentUpgradeInterface) {
            $upgrader->setSubsequentUpgrader($this->getSubsequentUpgrader());
        }

        $upgrader->upgrade();

        $recurrentPayment = $this->recurrentPaymentsRepository->recurrent($basePayment);
        $statesToHandle = [
            RecurrentPaymentStateEnum::Active->value,
            RecurrentPaymentStateEnum::UserStop->value,
        ];

        $baseSubscription = $this->subscriptionsRepository->find($baseSubscription->id);
        $subscriptionUpgradeRow = $this->subscriptionUpgradesRepository->getTable()
            ->where('base_subscription_id = ?', $baseSubscription->id)
            ->fetch();

        if ($recurrentPayment && in_array($recurrentPayment->state, $statesToHandle, true)) {
            // determine how far to move recurrent charge, and move it
            $upgradedSubscription = $subscriptionUpgradeRow->upgraded_subscription;
            $newEndTime = $upgradedSubscription->end_time;
            $diff = $originalEndTime->diff($newEndTime);

            $this->recurrentPaymentsRepository->update($recurrentPayment, [
                'charge_at' => (clone $recurrentPayment->charge_at)->add($diff),
                'next_subscription_type_id' => $targetSubscriptionType->id,
                'custom_amount' => null,
            ]);
        }

        $this->subscriptionMetaRepository->add(
            subscription: $trialSubscription,
            key: TrialUpgrade::SUBSCRIPTION_META_TRIAL_FINALIZED,
            value: true,
        );
        $this->subscriptionMetaRepository->add(
            subscription: $trialSubscription,
            key: TrialUpgrade::SUBSCRIPTION_META_TRIAL_FINALIZED_SUBSCRIPTION_UPGRADE_ID,
            value: $subscriptionUpgradeRow->id,
        );

        return true;
    }

    public function getActiveEligibleSubscription(int $userId): Selection
    {
        $contentAccesss = $this->eligibleContentAccess ?? ['web'];
        return $this->subscriptionsRepository
            ->actualUserSubscriptionsByContentAccess(
                $this->now(),
                $userId,
                ...$contentAccesss,
            )
            ->order('end_time DESC')
            ->limit(1);
    }

    public function getLatestEligibleSubscription(int $userId): Selection
    {
        $contentAccesss = $this->eligibleContentAccess ?? ['web'];
        return $this->subscriptionsRepository
            ->latestSubscriptionsByContentAccess(...$contentAccesss)
            ->where('subscriptions.user_id = ?', $userId)
            ->order('end_time DESC')
            ->limit(1);
    }

    public function getTrialPeriodEnd(): \DateTime
    {
        $trialInterval = new DateInterval('P' . $this->trialPeriodDays . 'D');
        return $this->now()->add($trialInterval);
    }

    public function getTrialSubscriptionType(): ActiveRow
    {
        return $this->trialSubscriptionType;
    }
}
