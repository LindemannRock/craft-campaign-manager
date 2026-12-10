<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\campaignmanager\tests\Integration;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\queue\Queue;
use lindemannrock\campaignmanager\jobs\ProcessCampaignJob;
use lindemannrock\campaignmanager\jobs\SendBatchJob;
use lindemannrock\campaignmanager\records\RecipientRecord;
use lindemannrock\campaignmanager\tests\Support\InvitationDeliveryTestCase;
use lindemannrock\campaignmanager\tests\Support\TransportIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use yii\db\Connection;
use yii\queue\PushEvent;

/**
 * Count committed child rows across reservations of the same campaign run.
 *
 * @since 5.18.0
 */
final class CampaignBatchAdmissionTest extends InvitationDeliveryTestCase
{
    public static function interruptions(): iterable
    {
        yield 'child insert before parent checkpoint' => [0, false, false];
        yield 'partial' => [1, false, false];
        yield 'all children' => [2, false, false];
        yield 'first child already finished' => [1, true, false];
        yield 'overlapping parent workers' => [1, false, true];
    }

    #[DataProvider('interruptions')]
    public function testParentResumesWithoutReadmittingChildren(int $stopAfter, bool $finishFirst, bool $overlap): void
    {
        $campaign = $this->seedDeliverableCampaign();
        $campaign->invitationDelayPeriod = 'PT1H';
        $this->saveTestElement($campaign, false, true, false);
        $ready = $this->seedPendingRecipient($campaign);
        $later = $this->seedPendingRecipient($campaign);
        $db = Craft::$app->getDb();
        $db->createCommand()->update($ready::tableName(), ['dateCreated' => gmdate('Y-m-d H:i:s', time() - 7200)], ['id' => $ready->id])->execute();
        $id = (int)$campaign->id;
        $queue = Craft::$app->getQueue();
        self::assertInstanceOf(Queue::class, $queue);
        $parent = new ProcessCampaignJob(['campaignId' => $id, 'siteId' => $this->siteId, 'sendEmail' => false]);
        $row = (string)$queue->ttr(1)->push($parent);
        $db->close();
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            $count = 0;
            $queue->on(Queue::EVENT_AFTER_PUSH, static function(PushEvent $event) use (&$count, $stopAfter, $db, $overlap): void {
                if (!$event->job instanceof SendBatchJob) {
                    return;
                }
                if ($stopAfter === 0) {
                    // The child INSERT ran, but its admission transaction is still open.
                    posix_kill(posix_getpid(), SIGKILL);
                }
                if (++$count !== $stopAfter) {
                    return;
                }
                $armed = true;
                $stop = static function() use ($overlap, &$armed): void {
                    if (!$armed) {
                        return;
                    }
                    $armed = false;
                    posix_kill(posix_getpid(), $overlap ? SIGSTOP : SIGKILL);
                };
                if ($db->getTransaction() === null) {
                    $stop();
                } else {
                    $db->on(Connection::EVENT_COMMIT_TRANSACTION, $stop);
                }
            });
            try {
                if (TransportIsolation::executeCampaignRow($row, $id) && $overlap) {
                    // Exit without running inherited fixture shutdown handlers.
                    pcntl_exec('/bin/true');
                }
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }
        $reaped = !$overlap;
        try {
            self::assertSame($pid, pcntl_waitpid($pid, $status, WUNTRACED));
            self::assertSame($overlap ? SIGSTOP : SIGKILL, $overlap ? pcntl_wstopsig($status) : pcntl_wtermsig($status));
            $initial = $this->childRows($queue, $id);
            self::assertCount($stopAfter, $initial);
            self::assertSame(1, (int)(new Query())->from($queue->tableName)->select('attempt')->where(['id' => $row])->scalar());
            if ($finishFirst) {
                $this->smsProvider->answers = [['success' => false, 'failureCode' => 'account-unavailable', 'failureScope' => 'account', 'retryAfterSeconds' => null]];
                self::assertTrue(TransportIsolation::executeCampaignRow((string)array_key_first($initial), $id));
                self::assertSame([$ready->sms], $this->sentTo(self::SMS));
                self::assertNull($this->sendDate($ready, self::SMS));
                self::assertSame([], $this->childRows($queue, $id));
            }

            DateTimeHelper::pause(new \DateTime('@' . (time() + $id + ($overlap ? 86400 : 5))));
            try {
                self::assertTrue(TransportIsolation::executeCampaignRow($row, $id));
                if ($overlap) {
                    posix_kill($pid, SIGCONT);
                    self::assertSame($pid, pcntl_waitpid($pid, $status));
                    $reaped = true;
                    self::assertTrue(pcntl_wifexited($status));
                    self::assertSame(0, pcntl_wexitstatus($status));
                }
                $all = $initial + $this->childRows($queue, $id);
                self::assertSame([[(int)$ready->id], [(int)$later->id]], array_values($all));
                self::assertFalse((new Query())->from($queue->tableName)->where(['id' => $row])->exists());
                // A fresh explicit run of the same pending campaign remains independent.
                $newParent = (string)$queue->push($parent);
                self::assertTrue(TransportIsolation::executeCampaignRow($newParent, $id));
                $new = array_diff_key($this->childRows($queue, $id), $all);
                $expected = $overlap ? [[(int)$ready->id, (int)$later->id]] : array_values($all);
                self::assertSame($expected, array_values($new));
            } finally {
                DateTimeHelper::resume();
            }
        } finally {
            if (!$reaped) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    public function testLongRunRefreshesItsLeaseForEveryBatch(): void
    {
        $campaign = $this->seedDeliverableCampaign();
        $id = (int)$campaign->id;
        $queue = Craft::$app->getQueue();
        self::assertInstanceOf(Queue::class, $queue);
        $table = RecipientRecord::tableName();
        $rows = [];
        // More batches than percentage points exercises repeated rounded progress.
        for ($i = 0; $i < 101 * ProcessCampaignJob::BATCH_SIZE; $i++) {
            $rows[] = [$id, $this->siteId, "owned-$i@example.test", bin2hex(random_bytes(16)), bin2hex(random_bytes(16))];
        }
        $clock = time();
        DateTimeHelper::pause(new \DateTime('@' . $clock));
        try {
            Db::batchInsert($table, ['campaignId', 'siteId', 'email', 'emailInvitationCode', 'smsInvitationCode'], $rows);
            $row = (string)$queue->ttr(120)->push(new ProcessCampaignJob(['campaignId' => $id, 'siteId' => $this->siteId]));
            $leases = [];
            $advance = static function(PushEvent $event) use (&$leases, &$clock, $row, $queue): void {
                if ($event->job instanceof SendBatchJob) {
                    $leases[] = (int)(new Query())->from($queue->tableName)->select('timeUpdated')->where(['id' => $row])->scalar();
                    DateTimeHelper::resume();
                    $clock += 60;
                    DateTimeHelper::pause(new \DateTime('@' . $clock));
                }
            };
            $queue->on(Queue::EVENT_AFTER_PUSH, $advance);
            try {
                self::assertTrue(TransportIsolation::executeCampaignRow($row, $id));
            } finally {
                $queue->off(Queue::EVENT_AFTER_PUSH, $advance);
            }
            self::assertCount(101, array_unique($leases));
            $orderedIds = array_map('intval', (new Query())->from($table)->select('id')->where(['campaignId' => $id])->orderBy('id')->column());
            self::assertSame(array_chunk($orderedIds, ProcessCampaignJob::BATCH_SIZE), array_values($this->childRows($queue, $id)));
        } finally {
            DateTimeHelper::resume();
            Craft::$app->getDb()->createCommand()->delete($table, ['campaignId' => $id])->execute();
        }
    }

    public function testLostProxyAcknowledgementRenotifiesTheSameCommittedChild(): void
    {
        $campaign = $this->seedDeliverableCampaign();
        $recipient = $this->seedPendingRecipient($campaign);
        $id = (int)$campaign->id;
        $queue = Craft::$app->getQueue();
        self::assertInstanceOf(Queue::class, $queue);
        $row = (string)$queue->ttr(1)->push(new ProcessCampaignJob(['campaignId' => $id, 'siteId' => $this->siteId]));
        $previous = $queue->proxyQueue;
        $recorder = new \yii\queue\sync\Queue();
        $seen = [];
        $recorder->on(Queue::EVENT_AFTER_PUSH, function(PushEvent $event) use ($queue, $id, &$seen): void {
            self::assertInstanceOf(\craft\queue\jobs\Proxy::class, $event->job);
            self::assertNull($queue->db->getTransaction());
            self::assertArrayHasKey($event->job->jobId, $this->childRows($queue, $id));
            $seen[] = $event->job->jobId;
            if (count($seen) === 1) {
                throw new \RuntimeException('Lost fixture proxy acknowledgement.');
            }
        });
        $queue->proxyQueue = $recorder;
        try {
            self::assertTrue(TransportIsolation::executeCampaignRow($row, $id));
            self::assertCount(1, $seen);
            DateTimeHelper::pause(new \DateTime('@' . (time() + $id + 10)));
            try {
                self::assertTrue(TransportIsolation::executeCampaignRow($row, $id));
            } finally {
                DateTimeHelper::resume();
            }
            self::assertCount(2, $seen);
            self::assertSame($seen[0], $seen[1]);
            self::assertSame([[(int)$recipient->id]], array_values($this->childRows($queue, $id)));
            self::assertTrue(TransportIsolation::executeCampaignRow((string)$seen[0], $id));
            self::assertFalse(TransportIsolation::executeCampaignRow((string)$seen[1], $id));
            self::assertSame([$recipient->sms], $this->sentTo(self::SMS));
            self::assertSame([$recipient->email], $this->sentTo(self::EMAIL));
        } finally {
            $queue->proxyQueue = $previous;
        }
    }

    /** @return array<int, list<int>> Immutable queue IDs mapped to the recipients in each child. */
    private function childRows(Queue $queue, int $campaign): array
    {
        $result = [];
        foreach ((new Query())->from($queue->tableName)->select(['id', 'job'])->orderBy('id')->all() as $row) {
            $job = $queue->serializer->unserialize($row['job']);
            if ($job instanceof SendBatchJob && $job->campaignId === $campaign) {
                $result[(int)$row['id']] = $job->recipientIds;
            }
        }
        return $result;
    }
}
