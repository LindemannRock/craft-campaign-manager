<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\campaignmanager\controllers;

use Craft;
use craft\web\Controller;
use lindemannrock\base\helpers\DateRangeHelper;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\base\helpers\PluginHelper;
use lindemannrock\campaignmanager\CampaignManager;
use lindemannrock\campaignmanager\helpers\CampaignExportHelper;
use lindemannrock\logginglibrary\traits\LoggingTrait;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Analytics Controller
 *
 * @author    LindemannRock
 * @package   CampaignManager
 * @since     5.2.0
 */
class AnalyticsController extends Controller
{
    use LoggingTrait;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        $this->setLoggingHandle(CampaignManager::$plugin->id);
    }

    /**
     * Analytics index page
     *
     * @return Response
     */
    public function actionIndex(): Response
    {
        $this->requirePermission('campaignManager:viewAnalytics');

        $request = Craft::$app->getRequest();
        $settings = CampaignManager::$plugin->getSettings();
        $analyticsService = CampaignManager::$plugin->analytics;

        // Get filter parameters
        $dateRange = $request->getQueryParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));
        $campaignId = $request->getQueryParam('campaign', 'all');
        $rawSiteId = $request->getQueryParam('siteId', 'all');
        $dateBasis = $request->getQueryParam('dateBasis', 'sent');

        // Validate dateBasis
        if (!in_array($dateBasis, ['sent', 'response'], true)) {
            $dateBasis = 'sent';
        }

        // Normalize campaign ID
        if ($campaignId !== 'all' && is_numeric($campaignId)) {
            $campaignId = (int)$campaignId;
        }

        // Resolve and validate site ID against editable sites
        $effectiveSiteId = $this->_resolveSiteId($rawSiteId);

        // Get overview stats
        $summaryStats = $analyticsService->getOverviewStats($campaignId, $effectiveSiteId, $dateRange);

        // Get campaign options for filter
        $campaignOptions = $analyticsService->getCampaignOptions($effectiveSiteId);

        // Get sites for filter (only editable)
        $sites = Craft::$app->getSites()->getEditableSites();

        // Get campaign breakdown (filtered by selected campaign)
        $campaignBreakdown = $analyticsService->getCampaignBreakdown($campaignId, $effectiveSiteId, $dateRange);

        // The funnel the Conversion tab's chart and table both show
        $conversionFunnel = $analyticsService->getConversionFunnel($campaignId, $effectiveSiteId, $dateRange);

        // Pass display-friendly siteId (string/int) for template filters/JS, not the array
        $displaySiteId = is_array($effectiveSiteId) ? 'all' : $effectiveSiteId;

        // Ratings tab data (only when formie-rating-field is enabled)
        $ratingFields = [];
        $ratingFieldId = null;
        $ratingStats = [];
        $campaignRatingBreakdown = ['fieldType' => null, 'rows' => []];
        $ratingFieldType = null;

        if (PluginHelper::isPluginEnabled('formie-rating-field')) {
            $rawRating = $request->getQueryParam('rating');
            $ratingFields = $analyticsService->getRatingFieldsInScope($campaignId, $effectiveSiteId, $dateRange, $dateBasis);

            if ($rawRating !== null && is_numeric($rawRating)) {
                $ratingFieldId = (int)$rawRating;
            } elseif (!empty($ratingFields)) {
                $ratingFieldId = $ratingFields[0]['fieldId'];
            }

            $ratingStats = $analyticsService->getRatingStats($campaignId, $effectiveSiteId, $dateRange, $dateBasis, $ratingFieldId);
            $campaignRatingBreakdown = $analyticsService->getCampaignRatingBreakdown($campaignId, $effectiveSiteId, $dateRange, $dateBasis, $ratingFieldId);
            $ratingFieldType = $ratingStats['fieldType'] ?? null;
        }

        return $this->renderTemplate('campaign-manager/analytics/index', [
            'settings' => $settings,
            'dateRange' => $dateRange,
            'campaignId' => $campaignId,
            'siteId' => $displaySiteId,
            'dateBasis' => $dateBasis,
            'summaryStats' => $summaryStats,
            'campaignOptions' => $campaignOptions,
            'campaignBreakdown' => $campaignBreakdown,
            'conversionFunnel' => $conversionFunnel,
            'sites' => $sites,
            'pluginHandle' => CampaignManager::$plugin->id,
            'ratingFields' => $ratingFields,
            'ratingFieldId' => $ratingFieldId,
            'ratingStats' => $ratingStats,
            'campaignRatingBreakdown' => $campaignRatingBreakdown,
            'ratingFieldType' => $ratingFieldType,
        ]);
    }

    /**
     * Get chart data via AJAX
     *
     * @return Response
     */
    public function actionGetData(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePermission('campaignManager:viewAnalytics');

        $request = Craft::$app->getRequest();
        $type = $request->getBodyParam('type', 'daily');

        $validTypes = ['daily', 'channels', 'engagement', 'funnel'];
        if (PluginHelper::isPluginEnabled('formie-rating-field')) {
            $validTypes[] = 'rating-distribution';
            $validTypes[] = 'rating-trend';
        }
        if (!in_array($type, $validTypes, true)) {
            throw new BadRequestHttpException('Invalid data type.');
        }

        $dateRange = $request->getBodyParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));
        $campaignId = $request->getBodyParam('campaignId', 'all');
        $rawSiteId = $request->getBodyParam('siteId', 'all');
        $dateBasis = $request->getBodyParam('dateBasis', 'sent');

        // Validate dateBasis
        if (!in_array($dateBasis, ['sent', 'response'], true)) {
            $dateBasis = 'sent';
        }

        // Normalize campaign ID
        if ($campaignId !== 'all' && is_numeric($campaignId)) {
            $campaignId = (int)$campaignId;
        }

        // Resolve and validate site ID against editable sites
        $effectiveSiteId = $this->_resolveSiteId($rawSiteId);

        // Rating field ID (optional, for rating-* types)
        $rawFieldId = $request->getBodyParam('fieldId');
        $fieldId = ($rawFieldId !== null && is_numeric($rawFieldId)) ? (int)$rawFieldId : null;

        $analyticsService = CampaignManager::$plugin->analytics;

        $data = match ($type) {
            'daily' => $analyticsService->getDailyTrend($campaignId, $effectiveSiteId, $dateRange),
            'channels' => $analyticsService->getChannelDistribution($campaignId, $effectiveSiteId, $dateRange),
            'engagement' => $analyticsService->getEngagementOverTime($campaignId, $effectiveSiteId, $dateRange),
            'funnel' => $analyticsService->getConversionFunnel($campaignId, $effectiveSiteId, $dateRange),
            'rating-distribution' => $analyticsService->getRatingDistribution($campaignId, $effectiveSiteId, $dateRange, $dateBasis, $fieldId),
            'rating-trend' => $analyticsService->getRatingTrend($campaignId, $effectiveSiteId, $dateRange, $dateBasis, $fieldId),
        };

        return $this->asJson([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Export analytics data
     *
     * @return Response
     * @throws BadRequestHttpException
     */
    public function actionExport(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:exportAnalytics');

        $request = Craft::$app->getRequest();
        $dateRange = $request->getBodyParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));
        $format = $request->getBodyParam('format', 'csv');
        $campaignId = $request->getBodyParam('campaign', 'all');
        $rawSiteId = $request->getBodyParam('siteId', 'all');

        // Read and validate export scope
        $scope = $request->getBodyParam('scope', 'campaigns');
        if (!in_array($scope, ['campaigns', 'ratings'], true)) {
            $scope = 'campaigns';
        }

        // Validate format is enabled
        if (!ExportHelper::isFormatEnabled($format, CampaignManager::$plugin->id)) {
            throw new BadRequestHttpException("Export format '{$format}' is not enabled.");
        }

        // Normalize campaign ID
        if ($campaignId !== 'all' && is_numeric($campaignId)) {
            $campaignId = (int)$campaignId;
        }

        // Resolve and validate site ID against editable sites
        $effectiveSiteId = $this->_resolveSiteId($rawSiteId);

        $analyticsService = CampaignManager::$plugin->analytics;
        $settings = CampaignManager::$plugin->getSettings();
        $extension = ExportHelper::extensionForFormat($format);
        $dateRangeLabel = $dateRange === 'all' ? 'alltime' : $dateRange;

        if ($scope === 'ratings') {
            return $this->_exportRatings($request, $analyticsService, $settings, $campaignId, $effectiveSiteId, $dateRange, $dateRangeLabel, $format, $extension);
        }

        // Get comprehensive stats for export
        $overviewStats = $analyticsService->getOverviewStats($campaignId, $effectiveSiteId, $dateRange);
        $campaignBreakdown = $analyticsService->getCampaignBreakdown($campaignId, $effectiveSiteId, $dateRange);

        // Check for empty data
        if (empty($campaignBreakdown) && $overviewStats['totalRecipients'] === 0) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'No analytics data to export for the selected filters.'));
            return $this->redirect(Craft::$app->getRequest()->getReferrer());
        }

        // Build export rows from the breakdown result directly (the per-campaign
        // metrics needed for export are now aggregated inside getCampaignBreakdown,
        // so we no longer need an additional getOverviewStats() call per row).
        $rows = [];
        foreach ($campaignBreakdown as $data) {
            $site = $data['siteId'] ? Craft::$app->getSites()->getSiteById($data['siteId']) : null;

            $rows[] = [
                'campaign' => $data['campaignName'],
                'site' => $site?->name ?? '—',
                'totalRecipients' => $data['totalRecipients'],
                'emailsSent' => $data['emailsSent'],
                'smsSent' => $data['smsSent'],
                'emailsOpened' => $data['emailsOpened'],
                'smsOpened' => $data['smsOpened'],
                'emailOpenRate' => $data['emailOpenRate'] . '%',
                'smsOpenRate' => $data['smsOpenRate'] . '%',
                'submissions' => $data['submissions'],
                'conversionRate' => $data['conversionRate'] . '%',
                'expired' => $data['expired'],
            ];
        }

        $headers = [
            Craft::t('campaign-manager', 'Campaign'),
            Craft::t('campaign-manager', 'Site'),
            Craft::t('campaign-manager', 'Total Recipients'),
            Craft::t('campaign-manager', 'Emails Sent'),
            Craft::t('campaign-manager', 'SMS Sent'),
            Craft::t('campaign-manager', 'Emails Opened'),
            Craft::t('campaign-manager', 'SMS Opened'),
            Craft::t('campaign-manager', 'Email Open Rate'),
            Craft::t('campaign-manager', 'SMS Open Rate'),
            Craft::t('campaign-manager', 'Submissions'),
            Craft::t('campaign-manager', 'Conversion Rate'),
            Craft::t('campaign-manager', 'Expired'),
        ];

        // Build filename
        $filenameParts = ['analytics'];

        if (is_int($campaignId)) {
            $filenameParts[] = CampaignExportHelper::campaignSegment($campaignId);
        }

        if (is_int($effectiveSiteId)) {
            $site = Craft::$app->getSites()->getSiteById($effectiveSiteId);
            if ($site) {
                $filenameParts[] = $site->handle;
            }
        }

        $filenameParts[] = $dateRangeLabel;

        $filename = ExportHelper::filename($settings, $filenameParts, $extension);

        return ExportHelper::dispatchTable(
            rows: $rows,
            headers: $headers,
            format: $format,
            filename: $filename,
            excelOptions: [
                'literalStrings' => true,
                'sheetTitle' => 'Analytics',
            ],
        );
    }

    /**
     * Handle ratings-scoped export branch.
     *
     * Every format returns all three sections:
     * - Summary: single aggregate row for the chosen field across all scope
     * - Per Campaign: one row per campaign × site breakdown
     * - Raw Responses: one row per recipient who submitted a rating
     *
     * Excel → multi-sheet .xlsx; CSV → ZIP of three CSVs; JSON → nested payload.
     *
     * @param \craft\web\Request $request
     * @param \lindemannrock\campaignmanager\services\AnalyticsService $analyticsService
     * @param object $settings
     * @param int|string $campaignId
     * @param int|array<int> $effectiveSiteId
     * @param string $dateRange
     * @param string $dateRangeLabel
     * @param string $format
     * @param string $extension
     * @return Response
     * @throws BadRequestHttpException
     */
    private function _exportRatings(
        \craft\web\Request $request,
        \lindemannrock\campaignmanager\services\AnalyticsService $analyticsService,
        object $settings,
        int|string $campaignId,
        int|array $effectiveSiteId,
        string $dateRange,
        string $dateRangeLabel,
        string $format,
        string $extension,
    ): Response {
        // Read ratings-specific params
        $rawFieldId = $request->getBodyParam('fieldId');
        $fieldId = ($rawFieldId !== null && is_numeric($rawFieldId) && (int)$rawFieldId > 0) ? (int)$rawFieldId : null;

        $dateBasis = $request->getBodyParam('dateBasis', 'sent');
        if (!in_array($dateBasis, ['sent', 'response'], true)) {
            $dateBasis = 'sent';
        }

        // Guard: plugin not enabled or no field selected
        if (!PluginHelper::isPluginEnabled('formie-rating-field') || $fieldId === null) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'No ratings data available to export.'));
            return $this->redirect(Craft::$app->getRequest()->getReferrer());
        }

        // Resolve rating field metadata
        $ratingFields = $analyticsService->getRatingFieldsInScope($campaignId, $effectiveSiteId, $dateRange, $dateBasis);
        $ratingFieldInfo = null;
        foreach ($ratingFields as $rf) {
            if ($rf['fieldId'] === $fieldId) {
                $ratingFieldInfo = $rf;
                break;
            }
        }

        if ($ratingFieldInfo === null) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'No ratings data available to export.'));
            return $this->redirect(Craft::$app->getRequest()->getReferrer());
        }

        // Build filename parts: ratings-[campaignSlug?]-[siteHandle?]-{fieldHandle}-{dateRange}-{dateBasis}
        $filenameParts = ['ratings'];

        if (is_int($campaignId)) {
            $filenameParts[] = CampaignExportHelper::campaignSegment($campaignId);
        }

        if (is_int($effectiveSiteId)) {
            $site = Craft::$app->getSites()->getSiteById($effectiveSiteId);
            if ($site) {
                $filenameParts[] = $site->handle;
            }
        }

        $fieldHandle = (string)$ratingFieldInfo['handle'];
        $filenameParts[] = $fieldHandle;
        $filenameParts[] = $dateRangeLabel;
        $filenameParts[] = $dateBasis;

        try {
            // Build all three sections
            $stats = $analyticsService->getRatingStats($campaignId, $effectiveSiteId, $dateRange, $dateBasis, $fieldId);
            $summary = $analyticsService->buildSummaryExportRow($ratingFields, $ratingFieldInfo, $stats, $dateRange, $dateBasis);

            $breakdownResult = $analyticsService->getCampaignRatingBreakdown($campaignId, $effectiveSiteId, $dateRange, $dateBasis, $fieldId);
            $perCampaign = $analyticsService->buildCampaignBreakdownExportRows($breakdownResult);

            $raw = $analyticsService->getRawRatingResponses($campaignId, $effectiveSiteId, $dateRange, $dateBasis, $fieldId);

            $normalizedFormat = ExportHelper::normalizeFormat($format);
            if ($normalizedFormat === 'excel') {
                // The raw export presents the final rating as text for CSV and JSON.
                foreach ($raw['rows'] as $index => $row) {
                    $score = array_key_last($row);
                    if ($score !== null && is_numeric($row[$score])) {
                        $raw['rows'][$index][$score] = (float)$row[$score];
                    }
                }
            }

            $filenameExtension = $normalizedFormat === 'csv' ? 'zip' : ExportHelper::extensionForFormat($format);
            $outputFilenameParts = $normalizedFormat === 'csv' ? array_merge($filenameParts, ['csv']) : $filenameParts;
            $filename = ExportHelper::filename($settings, $outputFilenameParts, $filenameExtension);

            $suffix = implode('-', array_filter([
                $fieldHandle,
                $dateRangeLabel,
                $dateBasis,
            ]));

            $sections = [
                [
                    'key' => 'summary',
                    'title' => Craft::t('campaign-manager', 'Summary'),
                    'options' => ['literalStrings' => true],
                    'filename' => "summary-{$suffix}.csv",
                    'headers' => $summary['headers'],
                    'rows' => $summary['rows'],
                ],
                [
                    'key' => 'perCampaign',
                    'title' => Craft::t('campaign-manager', 'Per Campaign'),
                    'options' => ['literalStrings' => true],
                    'filename' => "per-campaign-{$suffix}.csv",
                    'headers' => $perCampaign['headers'],
                    'rows' => $perCampaign['rows'],
                ],
                [
                    'key' => 'rawResponses',
                    'title' => Craft::t('campaign-manager', 'Raw Responses'),
                    'options' => ['literalStrings' => true],
                    'filename' => "raw-responses-{$suffix}.csv",
                    'headers' => $raw['headers'],
                    'rows' => $raw['rows'],
                ],
            ];

            $payload = [
                'exported' => date('c'),
                'ratingField' => [
                    'id' => $fieldId,
                    'handle' => $ratingFieldInfo['handle'],
                    'label' => $ratingFieldInfo['label'],
                    'type' => $stats['fieldType'] ?? null,
                ],
                'filters' => [
                    'campaignId' => $campaignId,
                    'siteId' => is_array($effectiveSiteId) ? 'all' : $effectiveSiteId,
                    'dateRange' => $dateRange,
                    'dateBasis' => $dateBasis,
                ],
                'summary' => ['columns' => $summary['headers'], 'rows' => $summary['rows']],
                'perCampaign' => ['columns' => $perCampaign['headers'], 'rows' => $perCampaign['rows']],
                'rawResponses' => ['columns' => $raw['headers'], 'rows' => $raw['rows']],
            ];

            return ExportHelper::dispatchSections($sections, $format, $filename, $payload);
        } catch (\Exception $e) {
            Craft::error('Ratings export failed: ' . $e->getMessage(), __METHOD__);

            Craft::$app->getSession()->setError(
                Craft::$app->getConfig()->getGeneral()->devMode
                    ? $e->getMessage()
                    : Craft::t('campaign-manager', 'Export failed. Please check the logs for details.')
            );

            return $this->redirect($request->getReferrer() ?? 'campaign-manager/analytics');
        }
    }

    /**
     * Resolve and validate the site ID parameter against editable sites.
     *
     * @param string|null $rawSiteId Raw site ID from request ('all', numeric ID, site handle, or null)
     * @return int|array<int> Validated site ID or array of editable site IDs
     * @throws ForbiddenHttpException if specific site is not editable
     */
    private function _resolveSiteId(?string $rawSiteId): int|array
    {
        $editableSiteIds = Craft::$app->getSites()->getEditableSiteIds();

        if ($rawSiteId === null || $rawSiteId === '' || $rawSiteId === 'all') {
            return $editableSiteIds;
        }

        // Convert handle to ID if needed
        if (is_numeric($rawSiteId)) {
            $siteId = (int)$rawSiteId;
        } else {
            $site = Craft::$app->getSites()->getSiteByHandle($rawSiteId);
            $siteId = $site ? $site->id : null;
        }

        if ($siteId === null || !in_array($siteId, $editableSiteIds, true)) {
            throw new ForbiddenHttpException(Craft::t('campaign-manager', 'User does not have permission to view analytics for this site.'));
        }

        return $siteId;
    }
}
