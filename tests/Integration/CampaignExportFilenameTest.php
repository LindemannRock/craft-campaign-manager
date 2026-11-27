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
use lindemannrock\campaignmanager\CampaignManager;
use lindemannrock\campaignmanager\controllers\AnalyticsController;
use lindemannrock\campaignmanager\elements\Campaign;
use lindemannrock\campaignmanager\helpers\CampaignExportHelper;
use lindemannrock\campaignmanager\tests\Support\SeedsRatedResponses;
use lindemannrock\campaignmanager\tests\Support\SiteRestrictedUserTestCase;

/**
 * Export filenames use English campaign titles and explicit site handles.
 *
 * @since 5.17.0
 */
final class CampaignExportFilenameTest extends SiteRestrictedUserTestCase
{
    use SeedsRatedResponses;

    private const PERMISSIONS = ['campaignManager:manageRecipients', 'campaignManager:exportRecipients', 'campaignManager:viewAnalytics', 'campaignManager:exportAnalytics'];
    private int $originalSiteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalSiteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
    }

    protected function cleanupExternalState(): void
    {
        Craft::$app->getSites()->setCurrentSite($this->originalSiteId);
        parent::cleanupExternalState();
    }

    public function testEveryCampaignExportUsesEnglishTitleAndSelectedSiteHandle(): void
    {
        [$englishSite, $otherSite] = $this->siteIds(2);
        [$form, $fieldId] = $this->seedRatingForm();
        $campaign = $this->seedRatedCampaign($form, $otherSite, [4]);
        $this->setTitle($campaign, $englishSite, 'Customer Feedback');
        $this->setTitle($campaign, $otherSite, 'آراء العملاء');
        $this->actAsUserRestrictedTo([$englishSite, $otherSite], self::PERMISSIONS);
        Craft::$app->getSites()->setCurrentSite($otherSite);
        $campaignId = (int)$campaign->id;
        $siteHandle = $this->siteHandle($otherSite);

        $cases = [
            ['recipients', ['campaign' => (string)$campaignId, 'siteFilter' => (string)$otherSite], fn() => $this->recipientsController()->actionExport(), '.csv'],
            ['recipients', ['campaignId' => (string)$campaignId, 'site' => $siteHandle], fn() => $this->recipientsController()->actionExportRecipients(), '.csv'],
            ['responses', ['campaignId' => (string)$campaignId, 'siteFilter' => (string)$otherSite], fn() => $this->recipientsController()->actionExportResponses(), '.csv'],
            ['analytics', ['campaign' => (string)$campaignId, 'siteId' => (string)$otherSite], fn() => (new AnalyticsController('analytics', CampaignManager::$plugin))->actionExport(), '.csv'],
            ['ratings', ['campaign' => (string)$campaignId, 'siteId' => (string)$otherSite, 'scope' => 'ratings', 'fieldId' => (string)$fieldId], fn() => (new AnalyticsController('analytics', CampaignManager::$plugin))->actionExport(), '.zip'],
        ];
        foreach ($cases as [$type, $params, $action, $extension]) {
            $this->request('POST', [], $params + ['format' => 'csv', 'dateRange' => 'all']);
            $response = $action();
            $filename = (string)$response->headers->get('Content-Disposition');
            self::assertStringContainsString('-' . $type . '-customer-feedback-' . strtolower($siteHandle) . '-', $filename);
            self::assertStringNotContainsString('campaign-' . $campaignId, $filename);
            self::assertStringContainsString($extension, $filename);
            if ($type === 'analytics' || ($type === 'recipients' && isset($params['campaign']))) {
                self::assertStringContainsString('آراء العملاء', (string)$response->content, 'File contents stay localized.');
            }
        }
    }

    public function testAllSitesOmitsTheSiteSegmentAndAllCampaignsOmitsTheCampaignSegment(): void
    {
        [$englishSite, $otherSite] = $this->siteIds(2);
        $campaign = $this->seedOwnedCampaign();
        $this->setTitle($campaign, $englishSite, 'Customer Feedback');
        $this->seedOwnedRecipient($campaign, $otherSite);
        $this->actAsUserRestrictedTo([$englishSite, $otherSite], self::PERMISSIONS);
        Craft::$app->getSites()->setCurrentSite($otherSite);
        foreach (['all', (string)$campaign->id] as $campaignFilter) {
            $this->request('POST', [], ['format' => 'csv', 'dateRange' => 'all', 'siteFilter' => 'all', 'campaign' => $campaignFilter]);
            $response = $this->recipientsController()->actionExport();
            $filename = (string)$response->headers->get('Content-Disposition');
            $expected = $campaignFilter === 'all' ? '-recipients-alltime-' : '-recipients-customer-feedback-alltime-';
            self::assertStringContainsString($expected, $filename);
            self::assertStringNotContainsString('-all-sites-', $filename);
        }
    }

    public function testInaccessibleOrUnusableEnglishTitleFallsBackToCampaignId(): void
    {
        [$englishSite, $otherSite] = $this->siteIds(2);
        $campaign = $this->seedOwnedCampaign();
        $this->setTitle($campaign, $englishSite, 'Private English Title');
        $this->seedOwnedRecipient($campaign, $otherSite);
        $this->actAsUserRestrictedTo([$otherSite], self::PERMISSIONS);
        self::assertSame('campaign-' . $campaign->id, CampaignExportHelper::campaignSegment((int)$campaign->id));
        $this->request('POST', [], ['format' => 'csv', 'dateRange' => 'all', 'campaignId' => (string)$campaign->id, 'site' => $this->siteHandle($otherSite)]);
        $filename = (string)$this->recipientsController()->actionExportRecipients()->headers->get('Content-Disposition');
        self::assertStringContainsString('-campaign-' . $campaign->id . '-' . strtolower($this->siteHandle($otherSite)) . '-alltime-', $filename);
        self::assertStringNotContainsString('private-english-title', $filename);

        $this->actAsUserRestrictedTo([$englishSite], self::PERMISSIONS);
        $this->setTitle($campaign, $englishSite, 'آراء العملاء');
        self::assertSame('campaign-' . $campaign->id, CampaignExportHelper::campaignSegment((int)$campaign->id));
    }

    private function setTitle(Campaign $campaign, int $siteId, string $title): void
    {
        $variant = Campaign::find()->id($campaign->id)->siteId($siteId)->status(null)->one();
        self::assertInstanceOf(Campaign::class, $variant);
        $variant->title = $title;
        $this->saveTestElement($variant, false, false, false);
    }
}
