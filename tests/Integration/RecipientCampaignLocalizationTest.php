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
use craft\elements\db\ElementQuery;
use lindemannrock\campaignmanager\elements\Campaign;
use lindemannrock\campaignmanager\elements\db\CampaignQuery;
use lindemannrock\campaignmanager\tests\Support\ImportSessionSupport;
use lindemannrock\campaignmanager\tests\Support\SiteRestrictedUserTestCase;
use yii\base\Event;

/**
 * Recipient-facing titles follow the recipient site independently of the current site.
 *
 * @since 5.17.0
 */
final class RecipientCampaignLocalizationTest extends SiteRestrictedUserTestCase
{
    use ImportSessionSupport;

    private const ENGLISH = 'English campaign title';
    private const ARABIC = 'عنوان الحملة العربية';
    private const PERMISSIONS = ['campaignManager:manageRecipients', 'campaignManager:exportRecipients', 'campaignManager:deleteRecipients'];

    private int $originalSiteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalSiteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
        $this->installImportSession();
    }

    protected function cleanupExternalState(): void
    {
        Craft::$app->getSites()->setCurrentSite($this->originalSiteId);
        try {
            $this->removeIsolatedPublishPath();
        } finally {
            try {
                $this->dropImportSession();
            } finally {
                parent::cleanupExternalState();
            }
        }
    }

    public function testRowsAndOptionsFollowEachSelectedSiteDespiteOppositeCurrentSite(): void
    {
        [$campaign, $englishSite, $arabicSite] = $this->localizedCampaign();
        $this->seedOwnedRecipient($campaign, $englishSite);
        $this->seedOwnedRecipient($campaign, $arabicSite);
        $this->actAsUserRestrictedTo([$englishSite, $arabicSite], self::PERMISSIONS);

        foreach ([$englishSite => self::ENGLISH, $arabicSite => self::ARABIC] as $siteId => $title) {
            Craft::$app->getSites()->setCurrentSite($siteId === $englishSite ? $arabicSite : $englishSite);
            $this->request('GET', ['siteFilter' => (string)$siteId, 'dateRange' => 'all']);
            $page = $this->withSession(fn() => $this->recipientsController()->actionGlobalIndex())->data;
            $variables = $page['variables'];
            self::assertCount(1, $variables['recipients']);
            self::assertSame($title, $variables['campaignMap'][$campaign->id][$siteId]->title);
            self::assertSame($title, array_column($variables['campaignOptions'], 'label', 'value')[$campaign->id]);
            $rendered = $this->renderCpPageWithSession($page['template'], $variables);
            self::assertStringContainsString($title, $rendered['html']);
            self::assertStringNotContainsString($siteId === $englishSite ? self::ARABIC : self::ENGLISH, $rendered['html']);
        }
    }

    public function testAllSitesKeepsBothVariantsAndCampaignLoadingStaysBatched(): void
    {
        [$campaign, $englishSite, $arabicSite] = $this->localizedCampaign();
        $this->seedOwnedRecipient($campaign, $englishSite);
        $this->seedOwnedRecipient($campaign, $arabicSite);
        $this->actAsUserRestrictedTo([$englishSite, $arabicSite], self::PERMISSIONS);
        Craft::$app->getSites()->setCurrentSite($arabicSite);
        $counts = [];
        foreach ([0, 6] as $additional) {
            for ($i = 0; $i < $additional; $i++) {
                $this->seedOwnedRecipient($campaign, $englishSite);
            }
            $count = 0;
            $listener = static function() use (&$count): void {
                $count++;
            };
            Event::on(CampaignQuery::class, ElementQuery::EVENT_AFTER_PREPARE, $listener);
            try {
                $this->request('GET', ['dateRange' => 'all']);
                $page = $this->withSession(fn() => $this->recipientsController()->actionGlobalIndex())->data;
                $rendered = $this->renderCpPageWithSession($page['template'], $page['variables']);
                $this->request('POST', [], ['format' => 'csv', 'dateRange' => 'all']);
                $this->recipientsController()->actionExport();
            } finally {
                Event::off(CampaignQuery::class, ElementQuery::EVENT_AFTER_PREPARE, $listener);
            }
            $counts[] = $count;
            self::assertSame(self::ENGLISH, $page['variables']['campaignMap'][$campaign->id][$englishSite]->title);
            self::assertSame(self::ARABIC, $page['variables']['campaignMap'][$campaign->id][$arabicSite]->title);
            self::assertStringContainsString(self::ENGLISH, $rendered['html']);
            self::assertStringContainsString(self::ARABIC, $rendered['html']);
            self::assertSame(self::ARABIC, array_column($page['variables']['campaignOptions'], 'label', 'value')[$campaign->id]);
        }
        self::assertGreaterThan(0, $counts[0]);
        self::assertSame($counts[0], $counts[1]);
    }

    public function testGlobalExportsUseEachRecipientTitleAndSelectedSiteFilename(): void
    {
        [$campaign, $englishSite, $arabicSite] = $this->localizedCampaign();
        $english = $this->seedOwnedRecipient($campaign, $englishSite);
        $arabic = $this->seedOwnedRecipient($campaign, $arabicSite);
        $this->actAsUserRestrictedTo([$englishSite, $arabicSite], self::PERMISSIONS);
        Craft::$app->getSites()->setCurrentSite($arabicSite);
        foreach (['all', (string)$englishSite, (string)$arabicSite] as $filter) {
            $this->request('POST', [], ['format' => 'csv', 'campaign' => (string)$campaign->id, 'siteFilter' => $filter, 'dateRange' => 'all']);
            $response = $this->recipientsController()->actionExport();
            $csv = (string)$response->content;
            foreach ([$englishSite => [$english->email, self::ENGLISH], $arabicSite => [$arabic->email, self::ARABIC]] as $siteId => [$email, $title]) {
                if ($filter === 'all' || $filter === (string)$siteId) {
                    self::assertStringContainsString((string)$email, $csv);
                    self::assertStringContainsString($title, $csv);
                } else {
                    self::assertStringNotContainsString((string)$email, $csv);
                    self::assertStringNotContainsString($title, $csv);
                }
            }
            if ($filter === (string)$englishSite) {
                self::assertStringContainsString('english-campaign-title', strtolower((string)$response->headers->get('Content-Disposition')));
            }
        }
    }

    public function testRestrictedSitesNeverSupplyRowsVariantsOrOptions(): void
    {
        [$campaign, $englishSite, $arabicSite] = $this->localizedCampaign();
        $this->seedOwnedRecipient($campaign, $englishSite);
        $this->seedOwnedRecipient($campaign, $arabicSite);
        $this->actAsUserRestrictedTo([$englishSite], self::PERMISSIONS);
        Craft::$app->getSites()->setCurrentSite($arabicSite);
        $this->request('GET', ['dateRange' => 'all']);
        $variables = $this->withSession(fn() => $this->recipientsController()->actionGlobalIndex())->data['variables'];
        self::assertCount(1, $variables['recipients']);
        self::assertArrayNotHasKey($arabicSite, $variables['campaignMap'][$campaign->id]);
        self::assertSame(self::ENGLISH, array_column($variables['campaignOptions'], 'label', 'value')[$campaign->id]);
        $this->request('GET', ['siteFilter' => (string)$arabicSite]);
        $this->assertDenied(fn() => $this->recipientsController()->actionGlobalIndex());
        $this->request('POST', [], ['format' => 'csv', 'dateRange' => 'all']);
        self::assertStringNotContainsString(self::ARABIC, (string)$this->recipientsController()->actionExport()->content);
        $this->request('POST', [], ['format' => 'csv', 'siteFilter' => (string)$arabicSite]);
        $this->assertDenied(fn() => $this->recipientsController()->actionExport());
    }

    public function testResponseExportFilenameUsesTheSelectedSite(): void
    {
        [$campaign, $englishSite, $arabicSite] = $this->localizedCampaign();
        $recipient = $this->seedOwnedRecipient($campaign, $englishSite);
        $form = \verbb\formie\Formie::$plugin->getForms()->getFormById($campaign->formId);
        self::assertNotNull($form);
        $submission = $this->submitForm($form, $recipient->emailInvitationCode, $englishSite, ['comment' => 'Localized response']);
        $recipient->refresh();
        self::assertSame((int)$submission->id, (int)$recipient->submissionId);
        $this->actAsUserRestrictedTo([$englishSite], self::PERMISSIONS);
        Craft::$app->getSites()->setCurrentSite($arabicSite);
        $this->request('POST', [], ['format' => 'csv', 'campaignId' => (string)$campaign->id, 'siteFilter' => (string)$englishSite, 'dateRange' => 'all']);
        $response = $this->recipientsController()->actionExportResponses();
        self::assertStringContainsString('english-campaign-title', strtolower((string)$response->headers->get('Content-Disposition')));
        self::assertStringContainsString('Localized response', (string)$response->content);
    }

    public function testNoEditableSitesProducesNoRecipientsCampaignsOrOptions(): void
    {
        [$campaign, $englishSite] = $this->localizedCampaign();
        $this->seedOwnedRecipient($campaign, $englishSite);
        $this->actAsUserRestrictedTo([], self::PERMISSIONS);
        $this->request('GET', ['dateRange' => 'all']);
        $variables = $this->withSession(fn() => $this->recipientsController()->actionGlobalIndex())->data['variables'];
        self::assertSame([], $variables['recipients']);
        self::assertSame([], $variables['campaignMap']);
        self::assertSame([], $variables['campaignOptions']);
    }

    public function testNewDeletionDetailsKeepRecipientSiteTitles(): void
    {
        [$campaign, $englishSite, $arabicSite] = $this->localizedCampaign();
        $single = $this->seedOwnedRecipient($campaign, $englishSite);
        $english = $this->seedOwnedRecipient($campaign, $englishSite);
        $arabic = $this->seedOwnedRecipient($campaign, $arabicSite);
        $this->actAsUserRestrictedTo([$englishSite, $arabicSite], self::PERMISSIONS);
        Craft::$app->getSites()->setCurrentSite($arabicSite);
        $this->request('POST', [], ['id' => (string)$single->id]);
        $this->recipientsController()->actionDeleteFromCp();
        $log = $this->latestOwnedLog('recipient_deleted');
        self::assertNotNull($log);
        self::assertSame(self::ENGLISH, json_decode((string)$log->details, true)['campaignName']);
        $this->request('POST', [], ['recipientIds' => [$english->id, $arabic->id]]);
        $this->recipientsController()->actionBulkDelete();
        $log = $this->latestOwnedLog('recipients_deleted');
        self::assertNotNull($log);
        $details = json_decode((string)$log->details, true);
        self::assertSame([$englishSite => self::ENGLISH, $arabicSite => self::ARABIC], array_column($details['recipients'], 'campaignName', 'siteId'));
        self::assertSame(self::ARABIC, $details['campaignNames'][$campaign->id]);
    }

    /** @return array{Campaign, int, int} */
    private function localizedCampaign(): array
    {
        [$englishSite, $arabicSite] = $this->siteIds(2);
        $campaign = $this->seedOwnedCampaign();
        foreach ([$englishSite => self::ENGLISH, $arabicSite => self::ARABIC] as $siteId => $title) {
            $variant = Campaign::find()->id($campaign->id)->siteId($siteId)->status(null)->one();
            self::assertInstanceOf(Campaign::class, $variant);
            $variant->title = $title;
            $this->saveTestElement($variant, false, false, false);
        }
        return [$campaign, $englishSite, $arabicSite];
    }
}
