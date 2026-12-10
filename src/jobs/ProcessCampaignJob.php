<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\campaignmanager\jobs;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Queue;
use craft\queue\BaseJob;
use craft\queue\jobs\Proxy;
use craft\queue\Queue as CraftQueue;
use Exception;
use lindemannrock\base\traits\QueueTtrTrait;
use lindemannrock\campaignmanager\CampaignManager;
use lindemannrock\campaignmanager\exceptions\InvalidInvitationDelayException;
use lindemannrock\campaignmanager\exceptions\SendBatchFailedException;
use lindemannrock\campaignmanager\helpers\InvitationScheduleHelper;
use lindemannrock\campaignmanager\records\ActivityLogRecord;
use lindemannrock\campaignmanager\records\CampaignRecord;
use lindemannrock\campaignmanager\records\RecipientRecord;
use lindemannrock\logginglibrary\traits\LoggingTrait;
use RuntimeException;
use yii\queue\ExecEvent;
use yii\queue\RetryableJobInterface;

/**
 * Process Campaign Job
 *
 * Finds pending recipients and spawns batch jobs for sending invitations.
 *
 * @author    LindemannRock
 * @package   CampaignManager
 * @since     5.0.0
 */
class ProcessCampaignJob extends BaseJob implements RetryableJobInterface
{
    use QueueTtrTrait;
    use LoggingTrait;

    public const BATCH_SIZE = 50;

    private ?string $reservedRow = null;

    /** @var list<array{0: list<int>, 1: int}>|null Remaining batches in reverse order with absolute due times. */
    private ?array $remaining = null;
    private int $plannedRecipients = 0;
    private int $plannedBatches = 0;
    private ?string $pendingProxy = null;

    /**
     * Bind only a real Craft reservation to its durable parent row.
     *
     * @internal
     * @since 5.18.0
     */
    public static function onReservation(ExecEvent $event): void
    {
        if ($event->job instanceof self) {
            $event->job->reservedRow = (string)$event->id;
        }
    }

    /**
     * @var int Campaign ID
     */
    public int $campaignId;

    /**
     * @var int Site ID
     */
    public int $siteId;

    /**
     * @var bool Whether to send SMS
     */
    public bool $sendSms = true;

    /**
     * @var bool Whether to send email
     */
    public bool $sendEmail = true;

    /**
     * @var int|null User ID who triggered this queue run
     *
     * @since 5.4.0
     */
    public ?int $triggeredByUserId = null;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        $this->setLoggingHandle(CampaignManager::$plugin->id);
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        $settings = CampaignManager::$plugin->getSettings();
        return Craft::t('campaign-manager', '{pluginName}: Processing campaign #{id}', [
            'pluginName' => $settings->getDisplayName(),
            'id' => $this->campaignId,
        ]);
    }

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        // Check if campaign element is enabled
        $campaignElement = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($this->campaignId)
            ->siteId($this->siteId)
            ->status(null)
            ->one();

        if (!$campaignElement || !$campaignElement->enabled) {
            $this->logInfo('Skipping disabled campaign', [
                'campaignId' => $this->campaignId,
                'siteId' => $this->siteId,
            ]);
            return;
        }

        $campaign = CampaignRecord::findOneForSite($this->campaignId, $this->siteId);

        if (!$campaign) {
            $this->logError('Campaign not found', [
                'campaignId' => $this->campaignId,
                'siteId' => $this->siteId,
            ]);
            return;
        }

        if ($queue instanceof CraftQueue && $this->reservedRow !== null) {
            $this->resumeBatches($queue, $campaign);
            return;
        }

        // Direct invocations and queues without a Craft database reservation.
        $this->planBatches($campaign);
        if ($this->plannedBatches === 0) {
            return;
        }
        while ($this->remaining !== []) {
            [$ids, $due] = array_pop($this->remaining);
            $this->pushBatch($ids, $due);
            $this->setProgress($queue, 1 - count($this->remaining) / $this->plannedBatches);
        }
        $this->logAdmission();
    }

    private function planBatches(CampaignRecord $campaign): void
    {
        $now = DateTimeHelper::now();
        $waits = $this->getPendingRecipientWaits($campaign, $now);
        $ready = array_keys(array_filter($waits, static fn(int $wait): bool => $wait === 0));
        $waiting = array_keys(array_filter($waits, static fn(int $wait): bool => $wait > 0));
        $batches = array_merge(array_chunk($ready, self::BATCH_SIZE), array_chunk($waiting, self::BATCH_SIZE));
        $this->remaining = [];
        foreach (array_reverse($batches) as $ids) {
            $this->remaining[] = [$ids, $now->getTimestamp() + $waits[end($ids)]];
        }
        $this->plannedRecipients = count($waits);
        $this->plannedBatches = count($batches);
        $this->logInfo('Processing campaign', [
            'campaignId' => $this->campaignId,
            'siteId' => $this->siteId,
            'pendingRecipients' => $this->plannedRecipients,
        ]);
        if ($this->plannedBatches === 0) {
            $this->logInfo('No pending recipients to process');
        } else {
            $this->logInfo('Creating batch jobs', ['totalBatches' => $this->plannedBatches, 'batchSize' => self::BATCH_SIZE]);
        }
    }

    /** @param list<int> $ids */
    private function pushBatch(array $ids, int $due, ?CraftQueue $destination = null): string
    {
        $wait = max(0, $due - DateTimeHelper::currentTimeStamp());
        $id = Queue::push(new SendBatchJob([
            'campaignId' => $this->campaignId,
            'siteId' => $this->siteId,
            'recipientIds' => $ids,
            'sendSms' => $this->sendSms,
            'sendEmail' => $this->sendEmail,
            'triggeredByUserId' => $this->triggeredByUserId,
            'onlyWhileCampaignEnabled' => true,
        ]), null, $wait, null, $destination);
        if ($wait > 0) {
            $this->logInfo('Batch waits for the invitation delay', [
                'campaignId' => $this->campaignId,
                'siteId' => $this->siteId,
                'recipientCount' => count($ids),
                'waitSeconds' => $wait,
            ]);
        }
        return $id ?? throw new RuntimeException('Campaign batch admission was declined.');
    }

    private function resumeBatches(CraftQueue $queue, CampaignRecord $campaign): void
    {
        $db = $queue->db;
        if ($db->getTransaction() !== null) {
            throw new RuntimeException('Campaign batch admission requires an independent queue transaction.');
        }
        $component = array_search($queue, Craft::$app->getComponents(false), true);
        if (!is_string($component)) {
            throw new RuntimeException('Campaign batch admission requires a registered queue.');
        }

        $notified = null;
        do {
            $notify = null;
            $progress = null;
            // Serialize just one admission at a time. Another reservation may
            // have committed more children or finished since this job was loaded.
            $again = $db->transaction(function() use ($queue, $campaign, $db, $component, $notified, &$notify, &$progress): bool {
                $exists = $db->createCommand('SELECT [[id]] FROM ' . $db->quoteTableName($queue->tableName) .
                    ' WHERE [[id]] = :id FOR UPDATE', [':id' => $this->reservedRow])->queryScalar();
                if ($exists === false) {
                    return false;
                }
                // Craft handles driver-specific binary payload decoding here.
                $stored = $queue->getJobDetails($this->reservedRow)['job'];
                if (!$stored instanceof self) {
                    throw new RuntimeException('The stored campaign parent changed.');
                }
                if ($stored->remaining === null) {
                    $stored->planBatches($campaign);
                    if ($stored->remaining === []) {
                        $stored->saveCheckpoint($queue, $this->reservedRow);
                        return false;
                    }
                }
                if ($stored->pendingProxy !== null) {
                    if ($stored->pendingProxy !== $notified) {
                        $notify = $stored->pendingProxy;
                        return true;
                    }
                    $stored->pendingProxy = null;
                    if ($stored->remaining === []) {
                        $stored->saveCheckpoint($queue, $this->reservedRow);
                    }
                }
                if ($stored->remaining === []) {
                    return false;
                }
                [$ids, $due] = array_pop($stored->remaining);
                $destination = $queue->proxyQueue === null ? $queue : new CampaignBatchQueue($queue, $component);
                $childId = $stored->pushBatch($ids, $due, $destination);
                if ($queue->proxyQueue !== null) {
                    $stored->pendingProxy = $childId;
                }
                $stored->saveCheckpoint($queue, $this->reservedRow);
                if ($stored->remaining === []) {
                    $stored->logAdmission();
                }
                $progress = (int)round(100 * (1 - count($stored->remaining) / $stored->plannedBatches));
                return true;
            });
            if ($progress !== null) {
                // Heartbeat even while a large campaign stays at the same percent.
                $queue->setProgress($progress);
            }
            if ($notify !== null) {
                $this->notifyProxy($queue, $component, $notify);
                $notified = $notify;
            }
        } while ($again);
    }

    private function saveCheckpoint(CraftQueue $queue, string $row): void
    {
        $written = $queue->db->createCommand()->update($queue->tableName, [
            'job' => $queue->serializer->serialize($this),
        ], ['id' => $row])->execute();
        if ($written !== 1) {
            throw new RuntimeException('Campaign parent checkpoint could not be saved.');
        }
    }

    private function notifyProxy(CraftQueue $queue, string $component, string $childId): void
    {
        if ($queue->proxyQueue === null) {
            // A site may have switched back to a native worker between reservations.
            return;
        }
        $child = $queue->db->usePrimary(fn() => (new Query())->from($queue->tableName)->select(['delay', 'timePushed', 'priority', 'ttr'])
            ->where(['id' => $childId, 'fail' => false, 'timeUpdated' => null])->one($queue->db));
        if ($child === false) {
            return;
        }
        $delay = max(0, $child['timePushed'] + $child['delay'] - DateTimeHelper::currentTimeStamp());
        $proxy = new Proxy(['queue' => $component, 'jobId' => $childId]);
        if (Queue::push($proxy, (int)$child['priority'] === 1024 ? null : (int)$child['priority'], $delay, (int)$child['ttr'], $queue->proxyQueue) === null) {
            throw new RuntimeException('Campaign batch proxy notification was declined.');
        }
    }

    private function logAdmission(): void
    {
        $totalBatches = $this->plannedBatches;
        $totalRecipients = $this->plannedRecipients;
        $this->logInfo('Batch jobs queued', [
            'campaignId' => $this->campaignId,
            'totalBatches' => $totalBatches,
            'totalRecipients' => $totalRecipients,
        ]);

        CampaignManager::$plugin->activityLogs->log('campaign_batches_queued', [
            'campaignId' => $this->campaignId,
            'source' => 'queue',
            'summary' => Craft::t('campaign-manager', 'Campaign batches queued'),
            'userId' => $this->triggeredByUserId,
            'details' => [
                'siteId' => $this->siteId,
                'siteName' => Craft::$app->getSites()->getSiteById($this->siteId)?->name,
                'totalBatches' => $totalBatches,
                'totalRecipients' => $totalRecipients,
                'sendSms' => $this->sendSms,
                'sendEmail' => $this->sendEmail,
                'triggeredByUserId' => $this->triggeredByUserId,
            ],
            'siteScope' => ActivityLogRecord::SCOPE_SITES,
            'siteIds' => [(int)$this->siteId],
        ]);
    }

    /**
     * Get pending recipient IDs (recipients that need SMS or email), in the
     * order they become eligible for the campaign's invitation delay, each
     * with the seconds it still has to wait.
     *
     * @return array<int, int> Seconds to wait by recipient ID; 0 when eligible now
     */
    private function getPendingRecipientWaits(CampaignRecord $campaign, \DateTime $now): array
    {
        // Load translatable content for this site
        $content = $campaign->getContentForSite($this->siteId);

        if (!$content) {
            $this->logWarning('No campaign content for site', [
                'campaignId' => $campaign->id,
                'siteId' => $this->siteId,
            ]);
            return [];
        }

        $query = RecipientRecord::find()
            ->select(['id', 'dateCreated'])
            ->where(['campaignId' => $campaign->id, 'siteId' => $this->siteId])
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC]);

        // Build conditions based on what we're sending
        $conditions = ['or'];

        if ($this->sendSms && !empty($content->smsInvitationMessage)) {
            // Has phone, no SMS sent yet
            $conditions[] = [
                'and',
                ['not', ['sms' => null]],
                ['not', ['sms' => '']],
                ['smsSendDate' => null],
            ];
        }

        if ($this->sendEmail && !empty($content->emailInvitationMessage)) {
            // Has email, no email sent yet
            $conditions[] = [
                'and',
                ['not', ['email' => null]],
                ['not', ['email' => '']],
                ['emailSendDate' => null],
            ];
        }

        // Only add conditions if we have something to send
        if (count($conditions) > 1) {
            $query->andWhere($conditions);
        } else {
            // Nothing to send - log why
            $this->logWarning('No invitation messages configured for sending', [
                'campaignId' => $campaign->id,
                'siteId' => $this->siteId,
                'sendSms' => $this->sendSms,
                'sendEmail' => $this->sendEmail,
                'hasSmsMessage' => !empty($content->smsInvitationMessage),
                'hasEmailMessage' => !empty($content->emailInvitationMessage),
            ]);
            return [];
        }

        $rows = $query->asArray()->all();
        if ($rows === []) {
            return [];
        }

        // A delay that cannot be read must not be mistaken for no delay:
        // no batch is queued until an administrator corrects the campaign
        try {
            InvitationScheduleHelper::delayInterval($campaign->invitationDelayPeriod);
        } catch (InvalidInvitationDelayException $e) {
            $this->logError('Invalid invitation delay period; the campaign is not run until it is corrected', [
                'campaignId' => $campaign->id,
                'siteId' => $this->siteId,
                'invitationDelayPeriod' => $campaign->invitationDelayPeriod,
                'pendingRecipients' => count($rows),
                'error' => $e->getMessage(),
            ]);

            // No batch exists yet, so the queue is told what actually
            // happened: the run itself was refused
            throw new SendBatchFailedException(Craft::t(
                'campaign-manager',
                'Campaign {campaignId} could not be run: its invitation delay is invalid and no invitations were queued. Correct the delay on the campaign, then run it again.',
                ['campaignId' => $this->campaignId]
            ));
        }

        $waits = [];
        foreach ($rows as $row) {
            $waits[(int)$row['id']] = InvitationScheduleHelper::secondsUntilEligible((string)$row['dateCreated'], $campaign->invitationDelayPeriod, $now);
        }

        return $waits;
    }

    /**
     * @inheritdoc
     */
    public function canRetry($attempt, $error): bool
    {
        // Retrying cannot read a delay the campaign still carries
        if ($error instanceof SendBatchFailedException) {
            return false;
        }

        return ($attempt < 3) && ($error instanceof Exception);
    }
}
