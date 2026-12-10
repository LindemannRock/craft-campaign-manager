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
use craft\queue\Queue;
use lindemannrock\campaignmanager\jobs\SendBatchJob;
use lindemannrock\campaignmanager\tests\Stubs\InterceptedRecipientWrite;
use lindemannrock\campaignmanager\tests\Support\InvitationDeliveryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Replay the same reserved invitation after losing its worker at handoff.
 *
 * @since 5.18.0
 */
final class InterruptedInvitationDeliveryTest extends InvitationDeliveryTestCase
{
    public static function channels(): iterable
    {
        yield 'email' => [self::EMAIL];
        yield 'sms' => [self::SMS];
    }

    #[DataProvider('channels')]
    public function testReplayLeavesUnknownDeliveryPendingAndContinues(string $channel): void
    {
        $db = Craft::$app->getDb();
        self::assertStringContainsString('/campaign-manager-fixture-', (string)constant('CRAFT_BASE_PATH'));
        $campaign = $this->seedDeliverableCampaign();
        $first = $this->seedPendingRecipient($campaign);
        $later = $this->seedPendingRecipient($campaign);
        $expiry = $this->reloadRecipient($first)->invitationExpiryDate;
        $queue = Craft::$app->getQueue();
        self::assertInstanceOf(Queue::class, $queue);
        $row = (string)$queue->ttr(1)->push($this->channelBatch($campaign, [$first, $later], $channel));
        $record = tempnam(sys_get_temp_dir(), 'cm-delivery-');
        self::assertIsString($record);
        try {
            $db->close();
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                try {
                    $db->commandClass = InterceptedRecipientWrite::class;
                    InterceptedRecipientWrite::$beforeWrite = function() use ($channel, $record): ?int {
                        file_put_contents($record, json_encode($this->sentTo($channel), JSON_THROW_ON_ERROR));
                        posix_kill(posix_getpid(), SIGKILL);
                        throw new \RuntimeException('Unable to interrupt the fixture worker.');
                    };
                    $this->runReservation($queue, $row, 1);
                } finally {
                    // Never run inherited PHPUnit/fixture shutdown handlers.
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }

            self::assertSame($pid, pcntl_waitpid($pid, $status));
            self::assertTrue(pcntl_wifsignaled($status));
            self::assertSame(SIGKILL, pcntl_wtermsig($status));
            self::assertSame([$this->contact($first, $channel)], json_decode((string)file_get_contents($record), true));
            self::assertNull($this->sendDate($first, $channel));
            $column = $channel . 'AttemptUid';
            $uid = $this->reloadRecipient($first)->getAttribute($column);
            self::assertIsString($uid);
            self::assertSame(36, strlen($uid));
            sleep(2);
            $logger = Craft::getLogger();
            $interval = $logger->flushInterval;
            try {
                $logger->flushInterval = 0;
                $this->runReservation($queue, $row, 2);
                $warnings = array_filter($logger->messages, static fn(array $entry): bool =>
                    $entry[1] === \yii\log\Logger::LEVEL_WARNING && $entry[2] === 'campaign-manager' &&
                    str_contains((string)$entry[0], 'unknown delivery outcome') && str_contains((string)$entry[0], $uid));
                self::assertCount(1, $warnings);
            } finally {
                $logger->flushInterval = $interval;
            }
            self::assertSame([$this->contact($later, $channel)], $this->sentTo($channel));
            self::assertNull($this->sendDate($first, $channel));
            self::assertEquals($expiry, $this->reloadRecipient($first)->invitationExpiryDate);
            self::assertNotNull($this->sendDate($later, $channel));

            // A different batch still skips the unknown channel, while the
            // other channel can establish its own confirmed delivery.
            $this->runBatch($this->batch($campaign, [$first, $later]));
            self::assertSame([$this->contact($later, $channel)], $this->sentTo($channel));
            $other = $channel === self::SMS ? self::EMAIL : self::SMS;
            self::assertSame([$this->contact($first, $other), $this->contact($later, $other)], $this->sentTo($other));
            $stored = $this->reloadRecipient($first);
            self::assertSame($uid, $stored->getAttribute($column));
            self::assertNotNull($stored->getAttribute($other . 'AttemptUid'));
            self::assertNotSame($uid, $stored->getAttribute($other . 'AttemptUid'));
        } finally {
            $queue->release($row);
            unlink($record);
        }
    }

    private function runReservation(Queue $queue, string $row, int $attempt): void
    {
        // Reserve only the fixture row. The suite's queue-worker isolation
        // stays installed while we invoke the deserialized batch directly.
        $payload = (new ReflectionMethod(Queue::class, 'reserve'))->invoke($queue, $row);
        self::assertIsArray($payload);
        self::assertSame($row, (string)$payload['id']);
        self::assertSame($attempt, $payload['attempt']);
        $job = $queue->serializer->unserialize($payload['job']);
        self::assertInstanceOf(SendBatchJob::class, $job);
        $this->runBatch($job);
    }
}
