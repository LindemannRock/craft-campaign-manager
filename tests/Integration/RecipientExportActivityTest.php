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
use craft\errors\MissingComponentException;
use craft\web\Response;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\campaignmanager\CampaignManager;
use lindemannrock\campaignmanager\controllers\RecipientsController;
use lindemannrock\campaignmanager\records\ActivityLogRecord;
use lindemannrock\campaignmanager\records\ActivityLogSiteRecord;
use lindemannrock\campaignmanager\services\ActivityLogsService;
use lindemannrock\campaignmanager\tests\Stubs\NonTrimmingActivityLogsService;
use lindemannrock\campaignmanager\tests\Stubs\SiteRowsFailingActivityLogsService;
use lindemannrock\campaignmanager\tests\Support\SiteRestrictedUserTestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use yii\base\UnknownMethodException;
use yii\web\BadRequestHttpException;
use yii\web\Cookie;
use yii\web\ForbiddenHttpException;
use yii\web\HeaderCollection;

/**
 * A recipient export records the prepared file and its contributing sites.
 *
 * @since 5.18.0
 */
#[CoversClass(RecipientsController::class)]
#[CoversClass(ActivityLogsService::class)]
final class RecipientExportActivityTest extends SiteRestrictedUserTestCase
{
    private const PERMISSIONS = [
        'campaignManager:manageCampaigns',
        'campaignManager:manageRecipients',
        'campaignManager:exportRecipients',
    ];

    private int $site;
    private int $second;
    private int $hidden;
    private int $campaign;
    private array $previousSettings;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->site, $this->second, $this->hidden] = $this->siteIds(3);
        $campaign = $this->seedOwnedCampaign();
        $this->campaign = (int)$campaign->id;
        foreach ([$this->site, $this->second, $this->hidden] as $site) {
            $this->seedOwnedRecipient($campaign, $site, ['name' => 'Member ' . $site, 'sms' => '+971501234567']);
        }
        $this->actAsUserRestrictedTo([$this->site, $this->second], self::PERMISSIONS);
        $settings = CampaignManager::$plugin->getSettings();
        $this->previousSettings = [$settings->exportsJson, $settings->enableActivityLogs, $settings->activityAutoTrimLogs];
        $settings->exportsJson = true;
        $settings->enableActivityLogs = true;
        $settings->activityAutoTrimLogs = true;
        ExportHelper::clearConfigCache();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->previousSettings)) {
                $settings = CampaignManager::$plugin->getSettings();
                [$settings->exportsJson, $settings->enableActivityLogs, $settings->activityAutoTrimLogs] = $this->previousSettings;
                ExportHelper::clearConfigCache();
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function actions(): array
    {
        return ['filtered recipients' => [false], 'campaign recipients' => [true]];
    }

    #[DataProvider('actions')]
    public function testPreparedFilesRecordOnlyContributingSites(bool $specific): void
    {
        $count = 0;
        foreach (['csv', 'json', 'excel', 'xlsx', 'xls'] as $format) {
            foreach ([true, false] as $enabled) {
                CampaignManager::$plugin->getSettings()->enableActivityLogs = $enabled;
                $this->post($specific, $format);
                $sites = $specific ? [$this->site] : [$this->site, $this->second];
                $this->assertFile($this->download($specific), $format, $specific, $sites);
                if ($enabled) {
                    $count++;
                    $this->assertActivity($specific, $format, $sites);
                }
                self::assertSame($count, $this->ownedActivityLogCount());
            }
        }
    }

    public function testSingleSiteFilterNarrowsTheFileAndActivity(): void
    {
        $this->post(false, 'csv', ['siteFilter' => (string)$this->site]);
        $this->assertFile($this->download(false), 'csv', false, [$this->site]);
        $this->assertActivity(false, 'csv', [$this->site]);
        self::assertSame(1, $this->ownedActivityLogCount());
    }

    #[DataProvider('actions')]
    public function testFailedAttachmentPreparationLeavesNoActivityAndCanBeRetried(bool $specific): void
    {
        foreach (['csv', 'json', 'xlsx'] as $index => $format) {
            $this->post($specific, $format);
            // Fail at the attachment boundary after the real serializer ran.
            $response = new class() extends Response {
                private HeaderCollection $collection;

                public function getHeaders(): HeaderCollection
                {
                    return $this->collection ??= new class() extends HeaderCollection {
                        public function set($name, $value = '')
                        {
                            if ($name === 'Content-Disposition') {
                                throw new RuntimeException('Cannot prepare attachment.');
                            }

                            return parent::set($name, $value);
                        }
                    };
                }
            };
            Craft::$app->set('response', $response);
            $before = $this->state($response);
            $mappings = ActivityLogSiteRecord::find()->count();
            try {
                $this->download($specific);
                self::fail('Expected attachment preparation to fail.');
            } catch (RuntimeException $e) {
                self::assertSame('Cannot prepare attachment.', $e->getMessage());
            }
            self::assertSame($index, $this->ownedActivityLogCount());
            self::assertSame($mappings, ActivityLogSiteRecord::find()->count());
            self::assertSame($before, $this->state($response));
            $this->post($specific, $format);
            $this->assertFile($this->download($specific), $format, $specific, $specific ? [$this->site] : [$this->site, $this->second]);
            self::assertSame($index + 1, $this->ownedActivityLogCount());
        }
    }

    #[DataProvider('actions')]
    public function testLoggingFailuresRestoreTheResponseAndRespectCommitBoundaries(bool $specific): void
    {
        $count = 0;
        $trimFailure = new class() extends NonTrimmingActivityLogsService {
            public function trimLogs(): void
            {
                throw new RuntimeException('Trimming failed.');
            }
        };
        foreach ([false, true] as $committed) {
            $service = $committed ? $trimFailure : new SiteRowsFailingActivityLogsService();
            $this->swapPluginComponent('campaign-manager', 'activityLogs', $service);
            foreach (['html' => null, 'json' => ['key' => 'value'], 'raw' => 'original'] as $format => $data) {
                $this->post($specific, 'csv');
                $response = Craft::$app->getResponse();
                $response->format = $format;
                $response->data = $data;
                $response->content = 'Earlier content';
                $response->setStatusCode(202, 'Earlier status');
                $response->cookies->add(new Cookie(['name' => 'prior', 'value' => 'cookie']));
                $response->headers->set('X-Prior', 'unchanged');
                if ($format !== 'html') {
                    foreach (['Content-Type', 'Content-Disposition', 'Cache-Control', 'Pragma', 'Expires'] as $name) {
                        $response->headers->set($name, 'first');
                        if ($format === 'raw') {
                            $response->headers->add($name, 'second');
                        }
                    }
                }
                $before = $this->state($response);
                $mappings = (int)ActivityLogSiteRecord::find()->count();
                try {
                    $this->download($specific);
                    self::fail('Expected logging to fail.');
                } catch (RuntimeException $e) {
                    self::assertSame($committed ? 'Trimming failed.' : 'The site rows could not be written.', $e->getMessage());
                }
                self::assertSame($response, Craft::$app->getResponse());
                self::assertSame($before, $this->state($response));
                self::assertNull(Craft::$app->getDb()->getTransaction());
                if ($committed) {
                    $count++;
                    $sites = $specific ? [$this->site] : [$this->site, $this->second];
                    $mappings += count($sites);
                    $this->assertActivity($specific, 'csv', $sites);
                }
                self::assertSame($count, $this->ownedActivityLogCount());
                self::assertSame($mappings, (int)ActivityLogSiteRecord::find()->count());
            }
            $this->swapPluginComponent('campaign-manager', 'activityLogs', new NonTrimmingActivityLogsService());
            $this->post($specific, 'csv');
            $this->assertFile($this->download($specific), 'csv', $specific, $specific ? [$this->site] : [$this->site, $this->second]);
            self::assertSame(++$count, $this->ownedActivityLogCount());
        }
    }

    #[DataProvider('actions')]
    public function testRejectedRequestsDoNotRecordActivity(bool $specific): void
    {
        CampaignManager::$plugin->getSettings()->exportsJson = false;
        ExportHelper::clearConfigCache();
        $site = $specific ? 'site' : 'siteFilter';
        $campaign = $specific ? 'campaignId' : 'campaign';
        foreach ([
            [[$site => $this->hidden], ForbiddenHttpException::class],
            [[$site => 987654321], ForbiddenHttpException::class],
            [['format' => 'unknown'], BadRequestHttpException::class],
            [['format' => 'json'], BadRequestHttpException::class],
            // The console fixture has no flash session for the empty redirect.
            [[$campaign => 987654321], MissingComponentException::class],
        ] as [$params, $exception]) {
            $this->assertRejected($specific, $params, $exception);
        }
        $this->actAsUserRestrictedTo([$this->site], ['campaignManager:manageRecipients']);
        $this->assertRejected($specific, [], ForbiddenHttpException::class);
        $this->actAsAnonymousVisitor();
        // The console user has no web loginRequired() redirect.
        $this->assertRejected($specific, [], UnknownMethodException::class);
    }

    private function assertRejected(bool $specific, array $params, string $exception): void
    {
        $this->post($specific, 'csv', $params);
        try {
            $this->download($specific);
            self::fail('Expected rejection.');
        } catch (\Exception $e) {
            self::assertInstanceOf($exception, $e);
        }
        self::assertSame(0, $this->ownedActivityLogCount());
        self::assertNull(Craft::$app->getResponse()->headers->get('Content-Disposition'));
    }

    private function post(bool $specific, string $format, array $overrides = []): void
    {
        $selection = $specific
            ? ['campaignId' => (string)$this->campaign, 'site' => $this->siteHandle($this->site)]
            : ['campaign' => (string)$this->campaign, 'status' => 'pending'];
        $this->request('POST', [], $overrides + $selection + ['dateRange' => 'all', 'format' => $format]);
    }

    private function download(bool $specific): \yii\web\Response
    {
        $controller = $this->recipientsController();
        return $specific ? $controller->actionExportRecipients() : $controller->actionExport();
    }

    private function state(Response $response): array
    {
        $headers = $response->headers->toArray();
        ksort($headers);
        return [
            $response->format, $response->data, $response->content, $headers,
            $response->statusCode, $response->statusText, $response->cookies->get('prior'),
        ];
    }

    private function assertActivity(bool $specific, string $format, array $sites): void
    {
        $log = $this->latestOwnedLog($specific ? 'campaign_recipients_exported' : 'recipients_exported');
        self::assertNotNull($log);
        self::assertSame((int)Craft::$app->getUser()->getId(), (int)$log->userId);
        self::assertSame('manual', $log->source);
        self::assertSame($specific ? 'Campaign recipients exported' : 'Recipients exported', $log->summary);
        self::assertSame($specific ? $this->campaign : null, $log->campaignId);
        self::assertSame(ActivityLogRecord::SCOPE_SITES, $log->siteScope);
        $filters = $specific ? ['siteId' => $this->site] : [
            'campaign' => (string)$this->campaign,
            'site' => count($sites) === 1 ? (string)$this->site : 'all',
            'status' => 'pending',
        ];
        self::assertSame(['format' => $format, 'dateRange' => 'all', ...$filters, 'count' => count($sites)],
            json_decode($log->details, true, flags: JSON_THROW_ON_ERROR));
        sort($sites);
        self::assertSame($sites, $this->logSiteIds((int)$log->id));
    }

    private function assertFile(\yii\web\Response $response, string $format, bool $specific, array $sites): void
    {
        self::assertSame(Craft::$app->getResponse(), $response);
        $extension = ExportHelper::extensionForFormat($format);
        $mime = match ($extension) {
            'csv' => 'text/csv',
            'json' => 'application/json',
            default => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
        self::assertSame($mime . '; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        self::assertStringEndsWith('.' . $extension . '"', $response->headers->get('Content-Disposition'));
        $bytes = $response->content;
        if ($extension === 'json') {
            $names = array_column(json_decode($bytes, true, flags: JSON_THROW_ON_ERROR), 'name');
        } else {
            if ($extension === 'csv') {
                $rows = array_map(static fn($line) => str_getcsv($line, escape: '\\'), explode("\n", trim($bytes)));
            } else {
                $path = tempnam(sys_get_temp_dir(), 'cm-recipients-');
                self::assertNotFalse($path);
                try {
                    self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
                    $book = IOFactory::load($path);
                    try {
                        self::assertSame('Recipients', $book->getActiveSheet()->getTitle());
                        $rows = $book->getActiveSheet()->toArray(null, false, false);
                        self::assertSame(
                            array_fill(0, count($sites), '+971501234567'),
                            array_column(array_slice($rows, 1), $specific ? 3 : 2),
                        );
                    } finally {
                        $book->disconnectWorksheets();
                    }
                } finally {
                    unlink($path);
                }
            }
            self::assertCount(count($sites) + 1, $rows);
            $names = array_column(array_slice($rows, 1), $specific ? 1 : 0);
        }
        self::assertEqualsCanonicalizing(array_map(static fn($id) => 'Member ' . $id, $sites), $names);
    }
}
