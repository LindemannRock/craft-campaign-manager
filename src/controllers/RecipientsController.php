<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\campaignmanager\controllers;

use Craft;
use craft\helpers\Queue;
use craft\web\Controller;
use craft\web\UploadedFile;
use lindemannrock\base\helpers\CsvImportHelper;
use lindemannrock\base\helpers\DateRangeHelper;
use lindemannrock\base\helpers\ExportHelper;
use lindemannrock\base\helpers\GeoHelper;
use lindemannrock\campaignmanager\CampaignManager;
use lindemannrock\campaignmanager\elements\Campaign;
use lindemannrock\campaignmanager\exceptions\InvalidInvitationDelayException;
use lindemannrock\campaignmanager\helpers\CampaignExportHelper;
use lindemannrock\campaignmanager\helpers\InvitationScheduleHelper;
use lindemannrock\campaignmanager\helpers\PhoneHelper;
use lindemannrock\campaignmanager\helpers\SiteAccessHelper;
use lindemannrock\campaignmanager\jobs\ProcessCampaignJob;
use lindemannrock\campaignmanager\jobs\SendBatchJob;
use lindemannrock\campaignmanager\records\ActivityLogRecord;
use lindemannrock\campaignmanager\records\CampaignRecord;
use lindemannrock\campaignmanager\records\RecipientRecord;
use lindemannrock\formieratingfield\fields\Rating;
use verbb\formie\fields\Password;
use verbb\formie\Formie;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * Recipients Controller
 *
 * @author    LindemannRock
 * @package   CampaignManager
 * @since     5.0.0
 */
class RecipientsController extends Controller
{
    /**
     * Global recipient index (all recipients across all campaigns)
     *
     * @since 5.1.0
     */
    public function actionGlobalIndex(): Response
    {
        $this->requireLogin();
        $this->requirePermission('campaignManager:manageRecipients');

        $settings = CampaignManager::$plugin->getSettings();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser();

        // ---- Param parsing + allowlist validation -------------------------
        // Every parameter that controls filtering or sorting goes through an
        // explicit allowlist. Off-list values snap back to the default.

        $statusFilter = (string) $request->getParam('status', 'all');
        $validStatuses = ['all', 'pending', 'sent'];
        if (!in_array($statusFilter, $validStatuses, true)) {
            $statusFilter = 'all';
        }

        // 64-char defensive clamp on free-text search. Keeps a runaway payload
        // (URL of any length) from reaching the LIKE comparison.
        $search = trim((string) $request->getParam('search', ''));
        if (mb_strlen($search) > 64) {
            $search = mb_substr($search, 0, 64);
        }

        $dateRange = (string) $request->getParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));

        // `campaign` and `siteFilter` accept dynamic id values; validated below
        // after we know the legal value space. Default 'all' for both.
        $campaignFilter = (string) $request->getParam('campaign', 'all');
        $siteFilter = (string) $request->getParam('siteFilter', 'all');

        $validSortFields = ['name', 'campaign', 'sent', 'opened'];
        $sort = (string) $request->getParam('sort', 'sent');
        if (!in_array($sort, $validSortFields, true)) {
            $sort = 'sent';
        }
        $dir = strtolower((string) $request->getParam('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $page = max(1, (int) $request->getParam('page', 1));
        $limit = max(1, (int) ($settings->itemsPerPage ?? 50));
        $offset = ($page - 1) * $limit;

        // Scope to editable sites. `siteFilter` is validated against the
        // editable-sites allowlist below before reaching SQL.
        $editableSiteIds = Craft::$app->getSites()->getEditableSiteIds();
        if ($siteFilter !== 'all') {
            $siteId = (int) $siteFilter;
            if (!in_array($siteId, $editableSiteIds, true)) {
                throw new \yii\web\ForbiddenHttpException(Craft::t('campaign-manager', 'User does not have permission to view recipients for this site.'));
            }
        }

        // Get campaigns for filter dropdown (scoped to editable sites)
        $campaigns = $editableSiteIds === [] ? [] : \lindemannrock\campaignmanager\elements\Campaign::find()
            ->siteId($siteFilter === 'all' ? $editableSiteIds : [(int)$siteFilter])
            ->status(null)
            ->preferSites($this->campaignSitePreference($editableSiteIds))
            ->unique()
            ->all();

        $campaignOptions = [];
        $validCampaignIds = [];
        foreach ($campaigns as $campaign) {
            $campaignOptions[] = [
                'value' => $campaign->id,
                'label' => $campaign->title,
            ];
            $validCampaignIds[] = (string) $campaign->id;
        }

        // Validate `campaign` against the in-scope campaign IDs so stale URL
        // params (or values for campaigns the user can't see) snap to 'all'.
        if ($campaignFilter !== 'all' && !in_array($campaignFilter, $validCampaignIds, true)) {
            $campaignFilter = 'all';
        }

        // ---- Load + filter ------------------------------------------------
        $query = RecipientRecord::find()->where([
            'siteId' => $siteFilter === 'all' ? $editableSiteIds : [(int)$siteFilter],
        ]);

        if ($campaignFilter !== 'all') {
            $query->andWhere(['campaignId' => $campaignFilter]);
        }

        if ($statusFilter === 'pending') {
            $query->andWhere(['smsSendDate' => null])
                ->andWhere(['emailSendDate' => null]);
        } elseif ($statusFilter === 'sent') {
            $query->andWhere(['or',
                ['not', ['smsSendDate' => null]],
                ['not', ['emailSendDate' => null]],
            ]);
        }

        if ($dateRange !== 'all') {
            $bounds = DateRangeHelper::getBounds($dateRange);
            if ($bounds['start']) {
                $query->andWhere(['>=', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['start'])]);
            }
            if ($bounds['end']) {
                $query->andWhere(['<', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['end'])]);
            }
        }

        if ($search !== '') {
            $query->andWhere(['or',
                ['like', 'LOWER([[name]])', mb_strtolower($search)],
                ['like', 'LOWER([[email]])', mb_strtolower($search)],
                ['like', 'LOWER([[sms]])', mb_strtolower($search)],
            ]);
        }

        // ---- Sort + paginate ----------------------------------------------
        $direction = $dir === 'asc' ? 'ASC' : 'DESC';
        $sortField = match ($sort) {
            'name' => 'name',
            'campaign' => 'campaignId',
            'opened' => 'opened',
            default => 'sent',
        };

        if ($sortField === 'sent' || $sortField === 'opened') {
            // Pin MySQL's NULL placement on both engines (PostgreSQL's default is
            // inverted): DESC keeps pending (NULL) rows last, ASC keeps them first.
            $sortExpr = $sortField === 'sent'
                ? 'COALESCE([[smsSendDate]], [[emailSendDate]])'
                : 'COALESCE([[smsOpenDate]], [[emailOpenDate]])';
            $nullsFlag = $direction === 'DESC' ? 'ASC' : 'DESC';
            $query->orderBy(new \yii\db\Expression("($sortExpr IS NULL) $nullsFlag, $sortExpr $direction"));
        } else {
            $query->orderBy([$sortField => $direction === 'ASC' ? SORT_ASC : SORT_DESC]);
        }

        $totalCount = (clone $query)->count();
        /** @var RecipientRecord[] $recipients */
        $recipients = $query
            ->offset($offset)
            ->limit($limit)
            ->all();

        // Pre-fetch related campaigns, sites, and submissions to avoid N+1 queries
        // in the Twig template (which previously fired up to 4 per-row queries).
        $campaignIds = [];
        $siteIds = [];
        $submissionIds = [];
        foreach ($recipients as $recipient) {
            if ($recipient->campaignId) {
                $campaignIds[$recipient->campaignId] = true;
            }
            if ($recipient->siteId) {
                $siteIds[$recipient->siteId] = true;
            }
            if ($recipient->submissionId) {
                $submissionIds[$recipient->submissionId] = true;
            }
        }

        $campaignMap = $this->loadCampaignVariants(array_keys($campaignIds), array_keys($siteIds));

        $siteMap = [];
        foreach (array_keys($siteIds) as $sId) {
            $site = Craft::$app->getSites()->getSiteById((int)$sId);
            if ($site) {
                $siteMap[$sId] = $site;
            }
        }

        $submissionMap = [];
        if ($submissionIds !== []) {
            $submissions = \verbb\formie\elements\Submission::find()
                ->id(array_keys($submissionIds))
                ->all();
            foreach ($submissions as $submission) {
                $submissionMap[$submission->id] = $submission;
            }
        }

        return $this->renderTemplate('campaign-manager/recipients/index', [
            'recipients' => $recipients,
            'totalCount' => $totalCount,
            'page' => $page,
            'limit' => $limit,
            'search' => $search,
            'campaignFilter' => $campaignFilter,
            'statusFilter' => $statusFilter,
            'siteFilterParam' => $siteFilter,
            'dateRange' => $dateRange,
            'sort' => $sort,
            'dir' => $dir,
            'campaignOptions' => $campaignOptions,
            'campaignMap' => $campaignMap,
            'siteMap' => $siteMap,
            'submissionMap' => $submissionMap,
            'settings' => $settings,
            'pluginHandle' => CampaignManager::$plugin->id,
            'defaultDateRange' => DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id),
            'canManage' => $user->checkPermission('campaignManager:manageRecipients'),
            'canDelete' => $user->checkPermission('campaignManager:deleteRecipients'),
            'canExport' => $user->checkPermission('campaignManager:exportRecipients'),
        ]);
    }

    /**
     * Export all recipients (global view)
     *
     * @throws BadRequestHttpException
     * @since 5.1.0
     */
    public function actionExport(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:exportRecipients');
        $this->requirePermission('campaignManager:manageRecipients');

        $request = Craft::$app->getRequest();
        $format = $request->getBodyParam('format', 'csv');
        $dateRange = $request->getBodyParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));
        $campaignFilter = $request->getBodyParam('campaign', 'all');
        $siteFilter = $request->getBodyParam('siteFilter', 'all');
        $statusFilter = $request->getBodyParam('status', 'all');

        // Validate format is enabled
        if (!ExportHelper::isFormatEnabled($format, CampaignManager::$plugin->id)) {
            throw new BadRequestHttpException("Export format '{$format}' is not enabled.");
        }

        $query = RecipientRecord::find()
            ->orderBy(['dateCreated' => SORT_DESC]);

        // Campaign filter
        if ($campaignFilter !== 'all') {
            $query->andWhere(['campaignId' => $campaignFilter]);
        }

        // Scope to editable sites
        $editableSiteIds = Craft::$app->getSites()->getEditableSiteIds();
        if ($siteFilter !== 'all') {
            $siteId = (int)$siteFilter;
            if (!in_array($siteId, $editableSiteIds, true)) {
                throw new \yii\web\ForbiddenHttpException(Craft::t('campaign-manager', 'User does not have permission to export recipients for this site.'));
            }
            $query->andWhere(['siteId' => $siteId]);
        } else {
            $query->andWhere(['siteId' => $editableSiteIds]);
        }

        // Status filter
        if ($statusFilter === 'pending') {
            $query->andWhere(['smsSendDate' => null])
                ->andWhere(['emailSendDate' => null]);
        } elseif ($statusFilter === 'sent') {
            $query->andWhere(['or',
                ['not', ['smsSendDate' => null]],
                ['not', ['emailSendDate' => null]],
            ]);
        }

        // Date range filter
        if ($dateRange !== 'all') {
            $bounds = DateRangeHelper::getBounds($dateRange);
            if ($bounds['start']) {
                $query->andWhere(['>=', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['start'])]);
            }
            if ($bounds['end']) {
                $query->andWhere(['<', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['end'])]);
            }
        }

        /** @var RecipientRecord[] $recipients */
        $recipients = $query->all();

        // Pre-fetch all referenced campaigns in one query (was per-recipient).
        // Sites stay inline — getSiteById() is an in-memory hit against Craft's cache.
        $campaignIds = array_map('intval', array_column($recipients, 'campaignId'));
        $siteIds = array_map('intval', array_column($recipients, 'siteId'));
        $campaignMap = $this->loadCampaignVariants($campaignIds, $siteIds);

        // Build export rows
        $rows = [];
        foreach ($recipients as $recipient) {
            $campaign = $campaignMap[$recipient->campaignId][$recipient->siteId] ?? null;
            $site = Craft::$app->getSites()->getSiteById($recipient->siteId);

            // Determine status
            $status = ($recipient->smsSendDate || $recipient->emailSendDate) ? 'Sent' : 'Pending';

            $rows[] = [
                'name' => $recipient->name,
                'email' => $recipient->email,
                'sms' => $recipient->sms,
                'campaign' => $campaign?->title ?? 'Unknown',
                'site' => $site?->name ?? 'Unknown',
                'status' => $status,
                'emailSendDate' => $recipient->emailSendDate,
                'smsSendDate' => $recipient->smsSendDate,
                'emailOpenDate' => $recipient->emailOpenDate,
                'smsOpenDate' => $recipient->smsOpenDate,
                'submissionId' => $recipient->submissionId,
                'dateCreated' => $recipient->dateCreated,
            ];
        }

        // Check for empty data
        if (empty($rows)) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'No recipients to export for the selected filters.'));
            return $this->redirect(Craft::$app->getRequest()->getReferrer());
        }

        $headers = [
            'Name',
            'Email',
            'SMS',
            'Campaign',
            'Site',
            'Status',
            'Email Sent',
            'SMS Sent',
            'Email Opened',
            'SMS Opened',
            'Submission ID',
            'Date Created',
        ];

        // Build filename
        $settings = CampaignManager::$plugin->getSettings();
        $dateRangeLabel = $dateRange === 'all' ? 'alltime' : $dateRange;
        $extension = ExportHelper::extensionForFormat($format);
        $filenameParts = ['recipients'];

        if ($campaignFilter !== 'all') {
            $filenameParts[] = CampaignExportHelper::campaignSegment((int)$campaignFilter);
        }

        if ($siteFilter !== 'all') {
            $site = null;
            if (is_numeric($siteFilter)) {
                $site = Craft::$app->getSites()->getSiteById((int)$siteFilter);
            } else {
                $site = Craft::$app->getSites()->getSiteByHandle((string)$siteFilter);
            }
            if ($site) {
                $filenameParts[] = $site->handle;
            }
        }

        if ($statusFilter !== 'all') {
            $filenameParts[] = strtolower($statusFilter);
        }

        $filenameParts[] = $dateRangeLabel;

        $filename = ExportHelper::filename($settings, $filenameParts, $extension);

        $dateColumns = ['emailSendDate', 'smsSendDate', 'emailOpenDate', 'smsOpenDate', 'dateCreated'];

        return $this->recipientDownload($rows, $headers, $format, $filename, $dateColumns, 'recipients_exported', [
            'source' => 'manual',
            'summary' => Craft::t('campaign-manager', 'Recipients exported'),
            'details' => [
                'format' => $format,
                'dateRange' => $dateRange,
                'campaign' => $campaignFilter,
                'site' => $siteFilter,
                'status' => $statusFilter,
                'count' => count($rows),
            ],
            // Every site whose recipients went into the file
            'siteScope' => ActivityLogRecord::SCOPE_SITES,
            'siteIds' => array_values(array_unique(array_map(static fn(RecipientRecord $recipient): int => (int)$recipient->siteId, $recipients))),
        ]);
    }

    /**
     * Export responses (recipients with form submissions)
     *
     * @throws BadRequestHttpException
     * @since 5.1.0
     */
    public function actionExportResponses(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:exportRecipients');
        $this->requirePermission('campaignManager:manageRecipients');

        $request = Craft::$app->getRequest();
        $format = $request->getBodyParam('format', 'csv');
        $campaignId = (int)$request->getBodyParam('campaignId');
        $siteFilter = $request->getBodyParam('siteFilter', 'all');
        $dateRange = $request->getBodyParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));

        if (!$campaignId) {
            throw new BadRequestHttpException('Campaign ID is required.');
        }

        // Validate format is enabled
        if (!ExportHelper::isFormatEnabled($format, CampaignManager::$plugin->id)) {
            throw new BadRequestHttpException("Export format '{$format}' is not enabled.");
        }

        // Scope to editable sites
        $editableSiteIds = Craft::$app->getSites()->getEditableSiteIds();
        if ($siteFilter !== 'all') {
            $filterSiteId = (int)$siteFilter;
            if (!in_array($filterSiteId, $editableSiteIds, true)) {
                throw new \yii\web\ForbiddenHttpException(Craft::t('campaign-manager', 'User does not have permission to export responses for this site.'));
            }
        } else {
            $filterSiteId = null;
        }

        // Get recipients with submissions (filtered by site if specified)
        $recipients = CampaignManager::$plugin->recipients->getWithSubmissions($campaignId, $filterSiteId, $dateRange, $editableSiteIds);

        // Check for empty data
        if (empty($recipients)) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'No responses to export.'));
            return $this->redirect(Craft::$app->getRequest()->getReferrer());
        }

        // Resolve the shared form from a campaign variant within the export scope.
        $campaign = $this->findCampaignForFilter($campaignId, $filterSiteId === null ? $editableSiteIds : [$filterSiteId]);

        if (!$campaign) {
            throw new BadRequestHttpException('Campaign not found.');
        }

        // Get the Formie form and its fields
        $form = Formie::$plugin->getForms()->getFormById($campaign->formId);
        $formFields = $form ? $form->getFields() : [];

        // Filter to only include displayable field types
        $displayableFields = [];
        $excludedTypes = [
            'verbb\\formie\\fields\\Section',
            'verbb\\formie\\fields\\Html',
            'verbb\\formie\\fields\\Hidden',
            'verbb\\formie\\fields\\Heading',
            'verbb\\formie\\fields\\Group',
            'verbb\\formie\\fields\\Repeater',
        ];

        foreach ($formFields as $field) {
            $fieldClass = get_class($field);
            if (!in_array($fieldClass, $excludedTypes)) {
                $displayableFields[] = $field;
            }
        }

        // Build headers
        $headers = ['Name', 'Email', 'Phone', 'Site', 'Submitted'];
        foreach ($displayableFields as $field) {
            $headers[] = $field->label;
        }

        $isExcel = ExportHelper::normalizeFormat($format) === 'excel';

        // Build rows
        $rows = [];
        foreach ($recipients as $recipient) {
            $submission = $recipient->submission;
            $recipientSite = Craft::$app->getSites()->getSiteById($recipient->siteId);

            $row = [
                'name' => $recipient->name ?? '-',
                'email' => $recipient->email ?? '-',
                'phone' => $recipient->sms ?? '-',
                'site' => $recipientSite?->name ?? '-',
                'submitted' => $submission ? $submission->dateCreated : null,
            ];

            // Add form field values
            foreach ($displayableFields as $field) {
                if ($submission) {
                    $fieldValue = $submission->getFieldValue($field->handle);
                    if ($field instanceof Password && $fieldValue !== null) {
                        $fieldValue = $field->getValueForExport($fieldValue, $submission);
                    }

                    if ($fieldValue instanceof \verbb\formie\fields\values\MultiOptionFieldValue) {
                        $labels = $fieldValue->labels();
                        $row[$field->handle] = $labels ? implode(', ', $labels) : '-';
                    } elseif ($fieldValue instanceof \verbb\formie\fields\values\SingleOptionFieldValue) {
                        $row[$field->handle] = $fieldValue->isEmpty() ? '-' : $fieldValue->getDisplayLabel();
                    } elseif ($isExcel && $field instanceof Rating && (is_float($fieldValue) || is_int($fieldValue))) {
                        $row[$field->handle] = $fieldValue;
                    } elseif (is_array($fieldValue)) {
                        $row[$field->handle] = implode(', ', $fieldValue);
                    } else {
                        $row[$field->handle] = $fieldValue !== null ? (string)$fieldValue : '-';
                    }
                } else {
                    $row[$field->handle] = '-';
                }
            }

            $rows[] = $row;
        }

        // Build filename
        $settings = CampaignManager::$plugin->getSettings();
        $extension = ExportHelper::extensionForFormat($format);
        $dateRangeLabel = $dateRange === 'all' ? 'alltime' : $dateRange;
        $filenameParts = ['responses', CampaignExportHelper::campaignSegment($campaignId)];

        if ($siteFilter !== 'all') {
            $site = null;
            if (is_numeric($siteFilter)) {
                $site = Craft::$app->getSites()->getSiteById((int)$siteFilter);
            } else {
                $site = Craft::$app->getSites()->getSiteByHandle((string)$siteFilter);
            }
            if ($site) {
                $filenameParts[] = $site->handle;
            }
        }

        $filenameParts[] = $dateRangeLabel;

        $filename = ExportHelper::filename($settings, $filenameParts, $extension);

        $dateColumns = ['submitted'];

        return ExportHelper::dispatchTable(
            rows: $rows,
            headers: $headers,
            format: $format,
            filename: $filename,
            dateColumns: $dateColumns,
            excelOptions: [
                'literalStrings' => true,
                'sheetTitle' => 'Responses',
            ],
        );
    }

    /**
     * Recipient index for a campaign
     */
    public function actionIndex(int $campaignId): Response
    {
        $this->requireLogin();
        $this->requirePermission('campaignManager:manageRecipients');

        $settings = CampaignManager::$plugin->getSettings();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser();

        $site = SiteAccessHelper::requireEditableSite($request->getQueryParam('site'));

        $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->siteId($site->id)
            ->status(null)
            ->one();

        if (!$campaign) {
            throw new \yii\web\NotFoundHttpException(Craft::t('campaign-manager', 'Campaign not found'));
        }

        // ---- Param parsing + allowlist validation -------------------------
        // Every parameter that controls filtering or sorting goes through an
        // explicit allowlist. Off-list values snap back to the default.

        $statusFilter = (string) $request->getParam('status', 'all');
        $validStatuses = ['all', 'pending', 'sent'];
        if (!in_array($statusFilter, $validStatuses, true)) {
            $statusFilter = 'all';
        }

        // 64-char defensive clamp on free-text search.
        $search = trim((string) $request->getParam('search', ''));
        if (mb_strlen($search) > 64) {
            $search = mb_substr($search, 0, 64);
        }

        $dateRange = (string) $request->getParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));

        $validSortFields = ['name', 'sent', 'opened'];
        $sort = (string) $request->getParam('sort', 'sent');
        if (!in_array($sort, $validSortFields, true)) {
            $sort = 'sent';
        }
        $dir = strtolower((string) $request->getParam('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $page = max(1, (int) $request->getParam('page', 1));
        $limit = max(1, (int) ($settings->itemsPerPage ?? 50));
        $offset = ($page - 1) * $limit;

        // ---- Load + filter ------------------------------------------------
        $query = RecipientRecord::find()
            ->where([
                'campaignId' => $campaignId,
                'siteId' => $site->id,
            ]);

        if ($statusFilter === 'pending') {
            $query->andWhere(['smsSendDate' => null])
                ->andWhere(['emailSendDate' => null]);
        } elseif ($statusFilter === 'sent') {
            $query->andWhere(['or',
                ['not', ['smsSendDate' => null]],
                ['not', ['emailSendDate' => null]],
            ]);
        }

        if ($dateRange !== 'all') {
            $bounds = DateRangeHelper::getBounds($dateRange);
            if ($bounds['start']) {
                $query->andWhere(['>=', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['start'])]);
            }
            if ($bounds['end']) {
                $query->andWhere(['<', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['end'])]);
            }
        }

        if ($search !== '') {
            $query->andWhere(['or',
                ['like', 'LOWER([[name]])', mb_strtolower($search)],
                ['like', 'LOWER([[email]])', mb_strtolower($search)],
                ['like', 'LOWER([[sms]])', mb_strtolower($search)],
            ]);
        }

        // ---- Sort + paginate ----------------------------------------------
        $direction = $dir === 'asc' ? 'ASC' : 'DESC';

        if ($sort === 'sent' || $sort === 'opened') {
            // Pin MySQL's NULL placement on both engines (PostgreSQL's default is
            // inverted): DESC keeps pending (NULL) rows last, ASC keeps them first.
            $sortExpr = $sort === 'sent'
                ? 'COALESCE([[smsSendDate]], [[emailSendDate]])'
                : 'COALESCE([[smsOpenDate]], [[emailOpenDate]])';
            $nullsFlag = $direction === 'DESC' ? 'ASC' : 'DESC';
            $query->orderBy(new \yii\db\Expression("($sortExpr IS NULL) $nullsFlag, $sortExpr $direction"));
        } else {
            $query->orderBy(['name' => $direction === 'ASC' ? SORT_ASC : SORT_DESC]);
        }

        $totalCount = (clone $query)->count();
        /** @var RecipientRecord[] $recipients */
        $recipients = $query
            ->offset($offset)
            ->limit($limit)
            ->all();

        // Pre-fetch submissions for the page to avoid an N+1 in the template.
        $submissionIds = [];
        foreach ($recipients as $recipient) {
            if ($recipient->submissionId) {
                $submissionIds[$recipient->submissionId] = true;
            }
        }
        $submissionMap = [];
        if ($submissionIds !== []) {
            $submissions = \verbb\formie\elements\Submission::find()
                ->id(array_keys($submissionIds))
                ->all();
            foreach ($submissions as $submission) {
                $submissionMap[$submission->id] = $submission;
            }
        }

        return $this->renderTemplate('campaign-manager/recipients/list', [
            'campaign' => $campaign,
            'campaignId' => $campaignId,
            'site' => $site,
            'recipients' => $recipients,
            'submissionMap' => $submissionMap,
            'totalCount' => $totalCount,
            'page' => $page,
            'limit' => $limit,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'dateRange' => $dateRange,
            'sort' => $sort,
            'dir' => $dir,
            'settings' => $settings,
            'pluginHandle' => CampaignManager::$plugin->id,
            'defaultDateRange' => DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id),
            'canAdd' => $user->checkPermission('campaignManager:addRecipients'),
            'canImport' => $user->checkPermission('campaignManager:importRecipients'),
            'canDelete' => $user->checkPermission('campaignManager:deleteRecipients'),
            'canRun' => $user->checkPermission('campaignManager:runCampaigns'),
            'canExport' => $user->checkPermission('campaignManager:exportRecipients'),
        ]);
    }

    /**
     * Add recipient form
     */
    public function actionAddForm(int $campaignId): Response
    {
        $this->requireLogin();
        $this->requirePermission('campaignManager:addRecipients');

        $site = SiteAccessHelper::requireEditableSite(Craft::$app->getRequest()->getQueryParam('site'));

        $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->siteId($site->id)
            ->status(null)
            ->one();

        if (!$campaign) {
            throw new \yii\web\NotFoundHttpException(Craft::t('campaign-manager', 'Campaign not found'));
        }

        return $this->renderTemplate('campaign-manager/recipients/add', [
            'campaign' => $campaign,
            'campaignId' => $campaignId,
            'site' => $site,
            'allowedCountries' => CampaignManager::$plugin->sms->resolveAllowedCountriesForSender($campaign->senderHandle),
        ]);
    }

    /**
     * Import recipients form
     */
    public function actionImportForm(int $campaignId): Response
    {
        $this->requireLogin();
        $this->requirePermission('campaignManager:importRecipients');

        $site = SiteAccessHelper::requireEditableSite(Craft::$app->getRequest()->getQueryParam('site'));

        $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->siteId($site->id)
            ->status(null)
            ->one();

        if (!$campaign) {
            throw new \yii\web\NotFoundHttpException(Craft::t('campaign-manager', 'Campaign not found'));
        }

        return $this->renderTemplate('campaign-manager/recipients/import', [
            'campaign' => $campaign,
            'campaignId' => $campaignId,
            'site' => $site,
            'importLimits' => [
                'maxRows' => CsvImportHelper::DEFAULT_MAX_ROWS,
                'maxBytes' => CsvImportHelper::DEFAULT_MAX_BYTES,
            ],
        ]);
    }

    /**
     * Add a recipient
     */
    public function actionAdd(): ?Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:addRecipients');

        // Check if campaign is enabled
        $campaignId = (int)$this->request->getRequiredParam('campaignId');
        $site = SiteAccessHelper::requireEditableSite($this->request->getRequiredParam('siteId'));
        $siteId = (int)$site->id;

        // Load campaign for the specific site being added to
        $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->siteId($siteId)
            ->status(null)
            ->one();

        if (!$campaign || !$campaign->getEnabledForSite()) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Cannot add recipients to a disabled campaign.'));
            return $this->redirect(Craft::$app->getRequest()->getReferrer());
        }

        $sms = $this->request->getParam('sms');
        $smsCountry = $this->request->getParam('smsCountry');
        $email = $this->request->getParam('email');

        // Create recipient record with submitted data first (for form re-population)
        $recipient = new RecipientRecord([
            'campaignId' => $campaignId,
            'siteId' => $siteId,
            'name' => $this->request->getParam('name'),
            'email' => $email,
            'sms' => $sms,
        ]);

        // Validate name is provided
        if (empty($recipient->name)) {
            $recipient->addError('name', Craft::t('campaign-manager', 'Name is required.'));
        }

        // Validate email format (if provided)
        $emailValid = true;
        if ($email !== null && $email !== '') {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipient->addError('email', Craft::t('campaign-manager', 'Invalid email address.'));
                $emailValid = false;
            }
        }

        // Validate and sanitize phone number with explicit country (if provided)
        $smsValid = true;
        if ($sms !== null && $sms !== '') {
            // Validate country is provided
            if (empty($smsCountry)) {
                $recipient->addError('sms', Craft::t('campaign-manager', 'Please select a phone country.'));
                $smsValid = false;
            } else {
                // Verify the country is allowed for the provider this campaign
                // sends through, resolved from its sender. Without a provider
                // the form offers no country, so there is nothing to check here.
                $allowedCountries = CampaignManager::$plugin->sms->resolveAllowedCountriesForSender($campaign->senderHandle);
                $countryAllowed = true;

                if ($allowedCountries !== null && $allowedCountries !== ['*'] && !in_array(strtoupper((string)$smsCountry), $allowedCountries, true)) {
                    $recipient->addError('sms', Craft::t('campaign-manager', 'Country {country} is not allowed for this campaign\'s SMS provider.', ['country' => $smsCountry]));
                    $smsValid = false;
                    $countryAllowed = false;
                }

                // Validate phone with explicit country code (only if country is allowed)
                if ($countryAllowed) {
                    $phoneValidation = PhoneHelper::validateWithCountry($sms, $smsCountry);
                    if (!$phoneValidation['valid']) {
                        $recipient->addError('sms', $phoneValidation['error'] ?? Craft::t('campaign-manager', 'Invalid phone number'));
                        $smsValid = false;
                    } else {
                        $recipient->sms = $phoneValidation['e164'];
                    }
                }
            }
        }

        // Must have at least one valid contact method (email or SMS)
        $hasValidEmail = $email !== null && $email !== '' && $emailValid;
        $hasValidSms = $sms !== null && $sms !== '' && $smsValid;

        if (empty($email) && empty($sms)) {
            // Neither provided
            $recipient->addError('email', Craft::t('campaign-manager', 'Email or phone number is required.'));
        } elseif (!$hasValidEmail && !$hasValidSms) {
            // Both provided but both invalid - errors already added above
            // No additional error needed
        }

        $hasErrors = $recipient->hasErrors();

        if ($hasErrors) {
            return $this->renderAddRecipientFormWithErrors($recipient, Craft::t('campaign-manager', 'Couldn\'t add recipient.'));
        }

        if (!$recipient->save()) {
            return $this->renderAddRecipientFormWithErrors($recipient, Craft::t('campaign-manager', 'Could not save recipient.'));
        }

        CampaignManager::$plugin->activityLogs->log('recipient_added', [
            'campaignId' => $recipient->campaignId,
            'recipientId' => $recipient->id,
            'source' => 'manual',
            'summary' => Craft::t('campaign-manager', 'Recipient added'),
            'details' => [
                'campaignName' => $campaign->title ?? null,
                'name' => $recipient->name,
                'email' => $recipient->email,
                'sms' => $recipient->sms,
                'siteId' => $recipient->siteId,
                'siteName' => $site->name,
                'sendInvitation' => (bool)$this->request->getBodyParam('sendInvitation'),
            ],
            'siteScope' => ActivityLogRecord::SCOPE_SITES,
            'siteIds' => [(int)$recipient->siteId],
        ]);

        // Queue invitation if requested, after the campaign's invitation
        // delay when it has one. A delay that cannot be read queues nothing:
        // the recipient waits for the campaign to be corrected, and the
        // administrator is told so
        $sendInvitation = $this->request->getBodyParam('sendInvitation');
        $warning = null;
        if ($sendInvitation) {
            $campaign = CampaignRecord::findOneForSite($recipient->campaignId, $recipient->siteId);
            if ($campaign && $this->invitationDelayIsReadable((int)$campaign->id, $campaign->invitationDelayPeriod)) {
                Queue::push(new SendBatchJob([
                    'campaignId' => $recipient->campaignId,
                    'siteId' => $recipient->siteId,
                    'recipientIds' => [$recipient->id],
                    'sendSms' => !empty($recipient->sms),
                    'sendEmail' => !empty($recipient->email),
                    'triggeredByUserId' => Craft::$app->getUser()->getIdentity()?->id,
                    // Nothing is sent if the campaign is disabled for the
                    // site by the time the batch runs
                    'onlyWhileCampaignEnabled' => true,
                ]), null, InvitationScheduleHelper::secondsUntilEligible($recipient->dateCreated, $campaign->invitationDelayPeriod));
            } elseif ($campaign) {
                $warning = Craft::t('campaign-manager', 'Recipient added, but the invitation was not queued: the campaign\'s invitation delay is invalid. Correct the delay on the campaign, then send the invitation by running the campaign.');
            }
        }

        return $this->returnSuccessResponse($recipient, $warning);
    }

    /**
     * Download sample CSV. Streamed inline (not from disk) so fresh installs
     * don't 500 because the plugin doesn't ship a file under `config/`.
     */
    public function actionDownloadSample(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:importRecipients');

        $rows = [
            ['Name', 'Email', 'Phone', 'Site'],
            ['John Doe', 'john@example.com', '+15550100001', 'en'],
            ['Ahmed Ali', 'ahmed@example.com', '+15550100002', 'ar'],
        ];
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '\\');
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return Craft::$app->getResponse()->sendContentAsFile(
            $content,
            'recipients-import-template.csv',
            ['mimeType' => 'text/csv']
        );
    }

    /**
     * Delete a recipient from the CP
     */
    public function actionDeleteFromCp(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:deleteRecipients');

        $recipientId = (int)Craft::$app->request->getRequiredBodyParam('id');

        $recipient = RecipientRecord::findOne([
            'id' => $recipientId,
            'siteId' => SiteAccessHelper::editableSiteIds(),
        ]);
        if (!$recipient) {
            // Row already gone — treat as idempotent success so the UI converges
            // (user clicked delete on a row that's no longer there). A recipient
            // on a site the user cannot edit gets the same answer and stays.
            return $this->asJson(['success' => true]);
        }

        if (!CampaignManager::$plugin->recipients->deleteRecipientById($recipientId)) {
            return $this->asJson([
                'success' => false,
                'error' => Craft::t('campaign-manager', 'Failed to delete recipient {id}', ['id' => $recipientId]),
            ]);
        }

        // Log the deletion but never let a logging failure mask a successful delete.
        try {
            $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
                ->id($recipient->campaignId)
                ->siteId($recipient->siteId)
                ->status(null)
                ->one();
            CampaignManager::$plugin->activityLogs->log('recipient_deleted', [
                'campaignId' => $recipient->campaignId,
                // The recipient row is gone, so its ID can only live in the
                // details; the log's recipient reference would fail the FK
                'recipientId' => null,
                'source' => 'manual',
                'summary' => Craft::t('campaign-manager', 'Recipient deleted'),
                'details' => [
                    'recipientId' => (int)$recipient->id,
                    'campaignName' => $campaign?->title,
                    'name' => $recipient->name,
                    'email' => $recipient->email,
                    'sms' => $recipient->sms,
                    'siteId' => $recipient->siteId,
                    'siteName' => Craft::$app->getSites()->getSiteById($recipient->siteId)?->name,
                ],
                'siteScope' => ActivityLogRecord::SCOPE_SITES,
                'siteIds' => [(int)$recipient->siteId],
            ]);
        } catch (\Throwable $e) {
            Craft::error('Failed to log recipient_deleted activity: ' . $e->getMessage(), __METHOD__);
        }

        return $this->asJson(['success' => true]);
    }

    /**
     * Bulk delete recipients
     *
     * @since 5.1.0
     */
    public function actionBulkDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:deleteRecipients');

        $recipientIds = Craft::$app->request->getRequiredBodyParam('recipientIds');
        $count = 0;
        $errors = [];
        $deleted = [];

        // Pre-fetch all selected recipients in one query so the activity log
        // payload (name/email/sms/site/campaign) doesn't fire findOne() per row.
        // Only recipients on sites the user can edit are loaded. Any other ID is
        // reported like a recipient that no longer exists, and nothing is deleted.
        $normalizedIds = array_map('intval', (array)$recipientIds);
        /** @var RecipientRecord[] $recipientMap */
        $recipientMap = RecipientRecord::find()
            ->where(['id' => $normalizedIds, 'siteId' => SiteAccessHelper::editableSiteIds()])
            ->indexBy('id')
            ->all();

        foreach ((array)$recipientIds as $recipientId) {
            $recipient = $recipientMap[(int)$recipientId] ?? null;
            if ($recipient && CampaignManager::$plugin->recipients->deleteRecipientById((int)$recipientId)) {
                $count++;
                $deleted[] = [
                    'id' => $recipient->id,
                    'campaignId' => $recipient->campaignId,
                    'siteId' => $recipient->siteId,
                    'siteName' => Craft::$app->getSites()->getSiteById($recipient->siteId)?->name,
                    'name' => $recipient->name,
                    'email' => $recipient->email,
                    'sms' => $recipient->sms,
                ];
            } else {
                $errors[] = Craft::t('campaign-manager', 'Failed to delete recipient {id}', ['id' => $recipientId]);
            }
        }

        if ($count > 0) {
            $campaignIds = array_values(array_unique(array_column($deleted, 'campaignId')));
            $campaignMap = $this->loadCampaignVariants($campaignIds, array_column($deleted, 'siteId'));
            // Preserve the ID-keyed summary contract; individual recipients keep
            // their own localized title even when a campaign spans sites.
            $campaignNames = [];
            foreach ($this->campaignSitePreference(array_column($deleted, 'siteId')) as $siteId) {
                foreach ($campaignMap as $campaignId => $variants) {
                    if (isset($variants[$siteId]) && !isset($campaignNames[$campaignId])) {
                        $campaignNames[$campaignId] = $variants[$siteId]->title;
                    }
                }
            }

            CampaignManager::$plugin->activityLogs->log('recipients_deleted', [
                'source' => 'manual',
                'summary' => Craft::t('campaign-manager', 'Recipients deleted ({count})', ['count' => $count]),
                'details' => [
                    'count' => $count,
                    'recipientIds' => array_slice(array_column($deleted, 'id'), 0, 50),
                    'recipients' => array_slice(array_map(fn($row) => [
                        'id' => $row['id'],
                        'name' => $row['name'],
                        'email' => $row['email'],
                        'sms' => $row['sms'],
                        'siteId' => $row['siteId'],
                        'siteName' => $row['siteName'] ?? null,
                        'campaignId' => $row['campaignId'],
                        'campaignName' => $campaignMap[$row['campaignId']][$row['siteId']]->title ?? null,
                    ], $deleted), 0, 10),
                    'campaignIds' => $campaignIds,
                    'campaignNames' => $campaignNames,
                ],
                // Every site a recipient was deleted from, not only the ones
                // shown in the details above
                'siteScope' => ActivityLogRecord::SCOPE_SITES,
                'siteIds' => array_values(array_unique(array_map('intval', array_column($deleted, 'siteId')))),
            ]);
        }

        return $this->asJson([
            'success' => $count > 0,
            'count' => $count,
            'errors' => $errors,
        ]);
    }

    /**
     * Upload and parse CSV file (step 1 of import)
     *
     * @since 5.1.0
     */
    public function actionUpload(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:importRecipients');

        $file = UploadedFile::getInstanceByName('csvFile');
        $campaignId = (int)$this->request->getRequiredParam('campaignId');

        if (!$this->_isCampaignEnabledForAnyEditableSite($campaignId)) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Cannot import recipients to a disabled campaign.'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/recipients");
        }

        if (!$file) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Please select a CSV file to upload'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
        }

        $queueSending = (bool)$this->request->getBodyParam('queueSending', true);

        // Get delimiter (auto-detect by default)
        $delimiter = $this->request->getBodyParam('delimiter', 'auto');
        $detectDelimiter = true;
        if ($delimiter !== 'auto') {
            if ($delimiter === "\t") {
                $delimiter = "\t"; // Handle tab character
            }
            $detectDelimiter = false;
        } else {
            $delimiter = null;
        }

        try {
            $parsed = CsvImportHelper::parseUpload($file, [
                'maxRows' => CsvImportHelper::DEFAULT_MAX_ROWS,
                'maxBytes' => CsvImportHelper::DEFAULT_MAX_BYTES,
                'delimiter' => $delimiter,
                'detectDelimiter' => $detectDelimiter,
            ]);

            // Store parsed data in session
            Craft::$app->getSession()->set('recipient-import', [
                'headers' => $parsed['headers'],
                'allRows' => $parsed['allRows'],
                'rowCount' => $parsed['rowCount'],
                'campaignId' => $campaignId,
                'queueSending' => $queueSending,
                'filename' => $file->name,
            ]);

            // Redirect to column mapping
            $siteHandle = $this->request->getParam('site', 'en');
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/map-recipients?site={$siteHandle}");
        } catch (\Exception $e) {
            Craft::error('Failed to parse campaign recipients CSV: ' . $e->getMessage(), __METHOD__);
            $error = Craft::$app->getConfig()->getGeneral()->devMode
                ? $e->getMessage()
                : Craft::t('campaign-manager', 'An unexpected error occurred.');
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Failed to parse CSV: {error}', ['error' => $error]));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
        }
    }

    /**
     * Map CSV columns (step 2 of import)
     *
     * @since 5.1.0
     */
    public function actionMap(int $campaignId): Response
    {
        $this->requireLogin();
        $this->requirePermission('campaignManager:importRecipients');

        $site = SiteAccessHelper::requireEditableSite(Craft::$app->getRequest()->getQueryParam('site'));

        $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->siteId($site->id)
            ->status(null)
            ->one();

        if (!$campaign) {
            throw new \yii\web\NotFoundHttpException(Craft::t('campaign-manager', 'Campaign not found'));
        }

        // Get data from session
        $importData = Craft::$app->getSession()->get('recipient-import');

        if (!$importData || !isset($importData['allRows'])) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'No import data found. Please upload a CSV file.'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
        }

        // Verify campaign ID matches
        if ($importData['campaignId'] !== $campaignId) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Campaign mismatch. Please upload the CSV file again.'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
        }

        // Get first 5 rows for preview
        $previewRows = array_slice($importData['allRows'], 0, 5);

        return $this->renderTemplate('campaign-manager/recipients/map', [
            'campaign' => $campaign,
            'campaignId' => $campaignId,
            'site' => $site,
            'headers' => $importData['headers'],
            'previewRows' => $previewRows,
            'rowCount' => $importData['rowCount'],
            'queueSending' => $importData['queueSending'],
            'allowedCountries' => CampaignManager::$plugin->sms->resolveAllowedCountriesForSender($campaign->senderHandle),
        ]);
    }

    /**
     * Preview import (step 3 of import - validates and shows preview)
     *
     * @since 5.1.0
     */
    public function actionPreview(): Response
    {
        $this->requireLogin();
        $this->requirePermission('campaignManager:importRecipients');

        // Handle GET request (page refresh) - check for existing preview data
        if ($this->request->getIsGet()) {
            $previewData = Craft::$app->getSession()->get('recipient-import-preview');

            if ($previewData && isset($previewData['validRows']) && SiteAccessHelper::canEditSite((int)$previewData['siteId'])) {
                // Re-fetch campaign and site objects (don't store in session)
                $campaignId = $previewData['campaignId'];
                $siteId = $previewData['siteId'];
                $site = Craft::$app->getSites()->getSiteById($siteId);
                $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
                    ->id($campaignId)
                    ->siteId($siteId)
                    ->status(null)
                    ->one();

                if ($campaign && $site) {
                    return $this->renderTemplate('campaign-manager/recipients/preview', [
                        'campaign' => $campaign,
                        'campaignId' => $campaignId,
                        'site' => $site,
                        'summary' => $previewData['summary'],
                        'validRows' => $previewData['validRows'],
                        'duplicateRows' => $previewData['duplicateRows'],
                        'errorRows' => $previewData['errorRows'],
                        'queueSending' => $previewData['queueSending'],
                    ]);
                }
            }

            // No preview data - redirect to import page
            $campaignId = $this->request->getParam('campaignId');
            if ($campaignId) {
                Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Preview session expired. Please upload the file again.'));
                return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
            }

            // Fallback to main plugin page
            return $this->redirect('campaign-manager');
        }

        $campaignId = (int)$this->request->getRequiredParam('campaignId');
        $queueSending = (bool)$this->request->getParam('queueSending', true);
        $mapping = $this->request->getBodyParam('mapping', []);

        // Get site and campaign
        $site = SiteAccessHelper::requireEditableSite($this->request->getParam('site'));

        $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->siteId($site->id)
            ->status(null)
            ->one();

        if (!$campaign) {
            throw new \yii\web\NotFoundHttpException(Craft::t('campaign-manager', 'Campaign not found'));
        }

        // Get data from session
        $importData = Craft::$app->getSession()->get('recipient-import');

        if (!$importData || !isset($importData['allRows'])) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Import session expired. Please upload the file again.'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
        }

        // Create reverse mapping (column index => field name)
        $columnMap = [];
        foreach ($mapping as $colIndex => $fieldName) {
            if (!empty($fieldName)) {
                $columnMap[(int)$colIndex] = $fieldName;
            }
        }

        // Validate required fields are mapped
        $mappedFields = array_values($columnMap);
        $errors = [];

        if (!in_array('name', $mappedFields)) {
            $errors[] = 'Name';
        }

        if (!in_array('email', $mappedFields) && !in_array('sms', $mappedFields)) {
            $errors[] = 'Email or Phone';
        }

        if (!empty($errors)) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Required fields not mapped: {fields}', ['fields' => implode(', ', $errors)]));
            $siteHandle = $this->request->getParam('site', 'en');
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/map-recipients?site={$siteHandle}");
        }

        // Determine default site ID from form
        $defaultSiteId = (int)$this->request->getBodyParam('defaultSiteId', 1);
        $hasSiteMapping = in_array('site', $mappedFields);

        // Get phone country for validation
        $phoneCountry = $this->request->getBodyParam('phoneCountry', '');

        // Get allowed countries for the provider this campaign sends through,
        // resolved from its sender, as the Add Recipient form and the mapping
        // step do. Only a provider with countries selected restricts rows.
        $allowedCountries = CampaignManager::$plugin->sms->resolveAllowedCountriesForSender($campaign->senderHandle);
        $restrictedCountries = $allowedCountries !== null && $allowedCountries !== ['*'] ? $allowedCountries : [];

        // Build the dial-code detection map. A restricted provider detects its
        // allowed countries; an unrestricted provider detects every supported
        // country, but only from numbers written in international format (+ or
        // 00), because a national number's leading digits can coincide with
        // another country's dial code (a US "212…" number is not Moroccan).
        // Countries sharing a dial code (+1, +44, +7) are kept together and
        // told apart by libphonenumber once a number matches.
        $detectsEveryCountry = $restrictedCountries === [] && $allowedCountries === ['*'];
        $detectableCountries = $restrictedCountries !== [] ? $restrictedCountries : ($detectsEveryCountry ? array_keys(GeoHelper::getAllDialCodes()) : []);
        $dialCodeToCountries = [];
        foreach ($detectableCountries as $code) {
            $dialCode = GeoHelper::getDialCode($code);
            if ($dialCode) {
                $dialCodeToCountries[$dialCode][] = $code;
            }
        }
        // Sort by dial code length descending (longer codes first)
        uksort($dialCodeToCountries, fn($a, $b) => strlen((string)$b) - strlen((string)$a));

        // Track duplicates within this CSV batch
        $batchPhoneKeys = [];
        $batchEmailKeys = [];

        // Process rows and categorize them
        $validRows = [];
        $duplicateRows = [];
        $errorRows = [];
        $rowNumber = 0;

        foreach ($importData['allRows'] as $row) {
            $rowNumber++;

            // Map CSV row to recipient fields
            $recipientData = [
                'name' => null,
                'email' => null,
                'sms' => null,
                'site' => '',
            ];

            foreach ($columnMap as $colIndex => $fieldName) {
                if (isset($row[$colIndex])) {
                    $value = CsvImportHelper::stripFormulaEscapePrefix(trim($row[$colIndex]));
                    if ($value !== '') {
                        $recipientData[$fieldName] = $value;
                    }
                }
            }

            // Check for missing name
            if (empty($recipientData['name'])) {
                $errorRows[] = [
                    'rowNumber' => $rowNumber,
                    'name' => $recipientData['name'] ?? '-',
                    'error' => Craft::t('campaign-manager', 'Missing required field: Name'),
                ];
                continue;
            }

            // Check for missing contact method
            if (empty($recipientData['email']) && empty($recipientData['sms'])) {
                $errorRows[] = [
                    'rowNumber' => $rowNumber,
                    'name' => $recipientData['name'],
                    'error' => Craft::t('campaign-manager', 'Missing required field: Email or Phone'),
                ];
                continue;
            }

            // Determine site ID from site column or use fallback. Craft looks
            // handles up exactly as spelled, and a handle may be mixed-case,
            // so only surrounding whitespace is removed.
            $siteValue = $hasSiteMapping ? trim($recipientData['site'] ?? '') : '';
            $siteId = $defaultSiteId;

            if ($siteValue !== '') {
                // Try to find site by handle first
                $matchedSite = Craft::$app->getSites()->getSiteByHandle($siteValue);

                // If not found by handle, try by ID
                if ($matchedSite === null && is_numeric($siteValue)) {
                    $matchedSite = Craft::$app->getSites()->getSiteById((int)$siteValue);
                }

                if ($matchedSite !== null) {
                    $siteId = $matchedSite->id;
                }
            }

            // Get site for display
            $siteForDisplay = Craft::$app->getSites()->getSiteById($siteId);

            // Validate and sanitize phone number
            $sms = $recipientData['sms'];
            if ($sms !== null && $sms !== '') {
                // Sanitize the phone number first
                $cleanedSms = PhoneHelper::sanitize($sms);

                if ($cleanedSms === null || $cleanedSms === '') {
                    $errorRows[] = [
                        'rowNumber' => $rowNumber,
                        'name' => $recipientData['name'],
                        'error' => Craft::t('campaign-manager', 'Phone number is empty after sanitization'),
                    ];
                    continue;
                }

                // Determine the country to use for validation
                $detectedCountry = null;
                $numberToValidate = $cleanedSms;
                $phoneValidation = null;

                // Strip + or 00 prefix for detection
                $digitsOnly = preg_replace('/[^0-9]/', '', $cleanedSms);
                $isInternational = str_starts_with($cleanedSms, '+');

                // A number without an international mark is first taken as a
                // local number of the selected country. Only when it is not
                // valid there are its leading digits read as a dial code (the
                // country-code-without-+ form), so a local number is never
                // taken for another allowed country whose dial code its first
                // digits happen to spell (a US 212… number is not Moroccan).
                if (!$isInternational && $restrictedCountries !== [] && is_string($phoneCountry) && $phoneCountry !== '') {
                    $localValidation = PhoneHelper::validateWithCountry($cleanedSms, $phoneCountry);
                    if ($localValidation['valid']) {
                        $phoneValidation = $localValidation;
                    }
                }

                // Try to auto-detect country from dial code: always for
                // international input, and for unmarked input only when a
                // restricted provider's selected country did not accept it
                if ($phoneValidation === null && ($isInternational || $restrictedCountries !== [])) {
                    foreach ($dialCodeToCountries as $dialCode => $countries) {
                        if (str_starts_with($digitsOnly, (string)$dialCode)) {
                            $detectedCountry = count($countries) === 1
                                ? $countries[0]
                                : (PhoneHelper::getCountry('+' . $digitsOnly) ?? end($countries));
                            if (!in_array($detectedCountry, $countries, true)) {
                                $detectedCountry = end($countries);
                            }
                            break;
                        }
                    }
                }

                if ($phoneValidation === null) {
                    // Use detected country or fall back to selected phone country
                    $countryForValidation = $detectedCountry ?? $phoneCountry;

                    if (empty($countryForValidation)) {
                        $errorRows[] = [
                            'rowNumber' => $rowNumber,
                            'name' => $recipientData['name'],
                            'error' => Craft::t('campaign-manager', 'No phone country configured'),
                        ];
                        continue;
                    }

                    // Validate with the determined country
                    $phoneValidation = PhoneHelper::validateWithCountry($cleanedSms, $countryForValidation);
                }

                if (!$phoneValidation['valid']) {
                    $errorRows[] = [
                        'rowNumber' => $rowNumber,
                        'name' => $recipientData['name'],
                        'error' => $phoneValidation['error'] ?? Craft::t('campaign-manager', 'Invalid phone number'),
                    ];
                    continue;
                }

                // Verify the validated number's country is in allowed list
                if ($restrictedCountries !== []) {
                    $validatedCountry = $phoneValidation['country'];
                    if ($validatedCountry && !in_array(strtoupper((string)$validatedCountry), $restrictedCountries, true)) {
                        $errorRows[] = [
                            'rowNumber' => $rowNumber,
                            'name' => $recipientData['name'],
                            'error' => Craft::t('campaign-manager', 'Phone country {country} not allowed for this provider', ['country' => $validatedCountry]),
                        ];
                        continue;
                    }
                }

                $sms = $phoneValidation['e164'];
            }

            // Validate email format
            $email = !empty($recipientData['email']) ? strtolower(trim($recipientData['email'])) : null;
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errorRows[] = [
                    'rowNumber' => $rowNumber,
                    'name' => $recipientData['name'],
                    'error' => Craft::t('campaign-manager', 'Invalid email address: {email}', ['email' => $email]),
                ];
                continue;
            }

            // If we have no valid phone and no valid email, skip
            $hasValidSms = $sms !== null && $sms !== '';
            $hasValidEmail = $email !== null;
            if (!$hasValidSms && !$hasValidEmail) {
                $errorRows[] = [
                    'rowNumber' => $rowNumber,
                    'name' => $recipientData['name'],
                    'error' => Craft::t('campaign-manager', 'No valid contact method (email or phone)'),
                ];
                continue;
            }

            // Check for duplicates within CSV by phone number (same site)
            if (!empty($sms)) {
                $phoneKey = $siteId . '|' . strtolower($sms);

                if (isset($batchPhoneKeys[$phoneKey])) {
                    $duplicateRows[] = [
                        'rowNumber' => $rowNumber,
                        'name' => $recipientData['name'],
                        'identifier' => $sms,
                        'reason' => Craft::t('campaign-manager', 'Same phone as row {row}', ['row' => $batchPhoneKeys[$phoneKey]]),
                    ];
                    continue;
                }

                $batchPhoneKeys[$phoneKey] = $rowNumber;
            }

            // Check for duplicates within CSV by email (same site) - only if no phone
            if (empty($sms) && !empty($email)) {
                $emailKey = $siteId . '|' . $email;

                if (isset($batchEmailKeys[$emailKey])) {
                    $duplicateRows[] = [
                        'rowNumber' => $rowNumber,
                        'name' => $recipientData['name'],
                        'identifier' => $email,
                        'reason' => Craft::t('campaign-manager', 'Same email as row {row}', ['row' => $batchEmailKeys[$emailKey]]),
                    ];
                    continue;
                }

                $batchEmailKeys[$emailKey] = $rowNumber;
            }

            // Row is valid - add to valid rows
            $validRows[] = [
                'name' => $recipientData['name'],
                'email' => $email,
                'sms' => $sms,
                'siteId' => $siteId,
                'siteName' => $siteForDisplay?->name ?? '',
            ];
        }

        // Build summary
        $summary = [
            'totalRows' => count($importData['allRows']),
            'validRows' => count($validRows),
            'duplicates' => count($duplicateRows),
            'errors' => count($errorRows),
        ];

        // Store validated data in session for import step (only serializable data, no objects)
        Craft::$app->getSession()->set('recipient-import-preview', [
            'validRows' => $validRows,
            'campaignId' => $campaignId,
            'siteId' => $site->id,
            'queueSending' => $queueSending,
            'summary' => $summary,
            'duplicateRows' => $duplicateRows,
            'errorRows' => $errorRows,
            // Preserved through upload → preview → import so the activity log
            // for `recipients_imported` records the original CSV name (was
            // always `null` before because preview never carried it forward).
            'filename' => $importData['filename'] ?? null,
        ]);

        return $this->renderTemplate('campaign-manager/recipients/preview', [
            'campaign' => $campaign,
            'campaignId' => $campaignId,
            'site' => $site,
            'summary' => $summary,
            'validRows' => $validRows,
            'duplicateRows' => $duplicateRows,
            'errorRows' => $errorRows,
            'queueSending' => $queueSending,
        ]);
    }

    /**
     * Import recipients from preview (step 4 of import - actual import)
     *
     * @since 5.1.0
     */
    public function actionImport(): ?Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:importRecipients');

        $campaignId = (int)$this->request->getRequiredParam('campaignId');

        if (!$this->_isCampaignEnabledForAnyEditableSite($campaignId)) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Cannot import recipients to a disabled campaign.'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/recipients");
        }

        // Get validated data from preview session
        $previewData = Craft::$app->getSession()->get('recipient-import-preview');

        if (!$previewData || !isset($previewData['validRows'])) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Import session expired. Please upload the file again.'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
        }

        // Verify campaign ID matches
        if ($previewData['campaignId'] !== $campaignId) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Campaign mismatch. Please upload the CSV file again.'));
            return $this->redirect("campaign-manager/campaigns/{$campaignId}/import-recipients");
        }

        $queueSending = $previewData['queueSending'];
        $validRows = $previewData['validRows'];

        // Set of sites where the campaign is enabled for this user — used to
        // reject rows targeting disabled sites at commit time (the upload-time
        // gate only confirms "enabled somewhere", which lets a row's mapped
        // siteId silently land recipients on a site where the campaign is off).
        $enabledSiteIds = $this->_getCampaignEnabledEditableSiteIds($campaignId);

        // Import validated rows
        $imported = 0;
        $failed = 0;
        $errorMessages = [];
        // The recipients this import creates, by site; only they are sent
        /** @var array<int, list<int>> $importedRecipientIdsBySite */
        $importedRecipientIdsBySite = [];
        // How long each of them still has to wait for the campaign's invitation delay
        /** @var array<int, int> $waitByRecipientId */
        $waitByRecipientId = [];
        $invitationDelayPeriod = CampaignRecord::findOne($campaignId)?->invitationDelayPeriod;
        // A delay that cannot be read queues nothing: the recipients are
        // still imported and wait for the campaign to be corrected, and the
        // administrator is told so once the import is done
        $invitationDelayIsReadable = $this->invitationDelayIsReadable($campaignId, $invitationDelayPeriod);
        $queueSendingDeclined = $queueSending && !$invitationDelayIsReadable;
        $queueSending = $queueSending && $invitationDelayIsReadable;

        foreach ($validRows as $index => $rowData) {
            $rowSiteId = (int)$rowData['siteId'];
            if (!in_array($rowSiteId, $enabledSiteIds, true)) {
                $failed++;
                $siteHandle = Craft::$app->getSites()->getSiteById($rowSiteId)?->handle ?? (string)$rowSiteId;
                $errorMessages[] = 'Row ' . ($index + 1) . ': ' . Craft::t('campaign-manager', 'Campaign is disabled for site {site}.', ['site' => $siteHandle]);
                continue;
            }

            $recipient = new RecipientRecord([
                'campaignId' => $campaignId,
                'siteId' => $rowSiteId,
                'name' => $rowData['name'],
                'email' => $rowData['email'],
                'sms' => $rowData['sms'],
            ]);

            try {
                if ($recipient->save()) {
                    $imported++;
                    $importedRecipientIdsBySite[$rowSiteId][] = (int)$recipient->id;
                    if ($queueSending) {
                        $waitByRecipientId[(int)$recipient->id] = InvitationScheduleHelper::secondsUntilEligible($recipient->dateCreated, $invitationDelayPeriod);
                    }
                } else {
                    $failed++;
                    $errorMessages[] = 'Row ' . ($index + 1) . ': ' . implode(', ', $recipient->getErrorSummary(true));
                }
            } catch (\Exception $e) {
                $failed++;
                $errorMessages[] = 'Row ' . ($index + 1) . ': ' . $e->getMessage();
            }
        }

        // Clean up session data
        Craft::$app->getSession()->remove('recipient-import');
        Craft::$app->getSession()->remove('recipient-import-preview');

        // Build result message
        $message = Craft::t('campaign-manager', 'Successfully imported {imported} recipient(s).', ['imported' => $imported]);
        if ($failed > 0) {
            $message .= ' ' . Craft::t('campaign-manager', '{failed} failed.', ['failed' => $failed]);
        }

        $campaignElement = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->status(null)
            ->one();
        $campaignName = $campaignElement?->title;
        $fileName = $previewData['filename'] ?? null;

        CampaignManager::$plugin->activityLogs->log('recipients_imported', [
            'campaignId' => $campaignId,
            'source' => 'import',
            'summary' => Craft::t('campaign-manager', 'Recipients imported'),
            'details' => [
                'campaignName' => $campaignName,
                'fileName' => $fileName,
                'imported' => $imported,
                'failed' => $failed,
                'queueSending' => (bool)$queueSending,
                'errors' => array_slice($errorMessages, 0, 10),
            ],
            // Every site a recipient was imported to; the site the import was
            // started on when no row was imported
            'siteScope' => ActivityLogRecord::SCOPE_SITES,
            'siteIds' => $importedRecipientIdsBySite !== [] ? array_keys($importedRecipientIdsBySite) : [(int)$previewData['siteId']],
        ]);

        // Queue sending if requested and we imported recipients. Only the
        // recipients this import created are sent; the campaign's other
        // pending recipients are left to a campaign run. A batch waits as
        // long as the recipient in it who has to wait longest for the
        // campaign's invitation delay.
        if ($queueSending && $imported > 0) {
            $triggeredByUserId = Craft::$app->getUser()->getIdentity()?->id;
            $siteNames = [];
            $batchesQueued = 0;

            foreach ($importedRecipientIdsBySite as $siteId => $recipientIds) {
                $siteNames[$siteId] = Craft::$app->getSites()->getSiteById($siteId)?->name;

                foreach (array_chunk($recipientIds, ProcessCampaignJob::BATCH_SIZE) as $batchIds) {
                    $wait = max(array_map(static fn(int $id): int => $waitByRecipientId[$id] ?? 0, $batchIds));
                    Queue::push(new SendBatchJob([
                        'campaignId' => $campaignId,
                        'siteId' => $siteId,
                        'recipientIds' => $batchIds,
                        'sendSms' => true,
                        'sendEmail' => true,
                        'triggeredByUserId' => $triggeredByUserId,
                        // As the campaign run did: nothing is sent if the
                        // campaign is disabled for the site by the time the
                        // batch runs
                        'onlyWhileCampaignEnabled' => true,
                    ]), null, $wait);
                    $batchesQueued++;
                }
            }

            CampaignManager::$plugin->activityLogs->log('campaign_invitations_queued', [
                'campaignId' => $campaignId,
                // The queueing is part of the import the user ran
                'source' => 'import',
                'summary' => Craft::t('campaign-manager', 'Invitation sending queued after import'),
                'userId' => $triggeredByUserId,
                'details' => [
                    'siteIds' => array_keys($importedRecipientIdsBySite),
                    'siteNames' => $siteNames,
                    'recipientCount' => $imported,
                    'batches' => $batchesQueued,
                    'triggeredByUserId' => $triggeredByUserId,
                ],
                // Every site a batch was queued for
                'siteScope' => ActivityLogRecord::SCOPE_SITES,
                'siteIds' => array_keys($importedRecipientIdsBySite),
            ]);

            $message .= ' ' . Craft::t('campaign-manager', 'Invitation sending has been queued.');
        }

        if ($failed > 0) {
            // Match the "message | {json-context}" format the LoggingTrait emits,
            // so the plugin log viewer renders the structured context box instead of "No context data available."
            $context = json_encode([
                'campaignId' => $campaignId,
                'imported' => $imported,
                'failed' => $failed,
                'errors' => array_slice($errorMessages, 0, 10),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            Craft::warning('Recipient import had failures | ' . $context, 'campaign-manager');
        }

        Craft::$app->getSession()->setNotice($message);

        if ($queueSendingDeclined) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'Invitations were not queued: the campaign\'s invitation delay is invalid. Correct the delay on the campaign, then send the invitations by running the campaign.'));
        }

        $siteHandle = $this->request->getParam('site', 'en');
        return $this->redirect("campaign-manager/campaigns/{$campaignId}/recipients?site={$siteHandle}");
    }

    /**
     * Export recipients
     *
     * @throws BadRequestHttpException
     */
    public function actionExportRecipients(): Response
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $this->requirePermission('campaignManager:exportRecipients');
        $this->requirePermission('campaignManager:manageRecipients');

        $request = Craft::$app->getRequest();
        $campaignId = (int)$request->getRequiredBodyParam('campaignId');
        // The requested site, or the user's current site, must be one the
        // user may edit; a site that does not exist is refused the same way
        $site = SiteAccessHelper::requireEditableSite($request->getBodyParam('site'));
        $dateRange = $request->getBodyParam('dateRange', DateRangeHelper::getDefaultDateRange(CampaignManager::$plugin->id));
        $format = $request->getBodyParam('format', 'csv');

        // Validate format is enabled
        if (!ExportHelper::isFormatEnabled($format, CampaignManager::$plugin->id)) {
            throw new BadRequestHttpException("Export format '{$format}' is not enabled.");
        }

        $query = RecipientRecord::find()
            ->where([
                'campaignId' => $campaignId,
                'siteId' => $site->id,
            ])
            ->orderBy(['dateCreated' => SORT_DESC]);

        if ($dateRange !== 'all') {
            $bounds = DateRangeHelper::getBounds($dateRange);
            if ($bounds['start']) {
                $query->andWhere(['>=', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['start'])]);
            }
            if ($bounds['end']) {
                $query->andWhere(['<', 'dateCreated', \craft\helpers\Db::prepareDateForDb($bounds['end'])]);
            }
        }

        /** @var RecipientRecord[] $recipients */
        $recipients = $query->all();

        // Check for empty data
        if (empty($recipients)) {
            Craft::$app->getSession()->setError(Craft::t('campaign-manager', 'No recipients to export.'));
            return $this->redirect(Craft::$app->getRequest()->getReferrer());
        }

        // Build rows
        $rows = [];
        foreach ($recipients as $recipient) {
            $rows[] = [
                'id' => $recipient->id,
                'name' => $recipient->name,
                'email' => $recipient->email,
                'phone' => $recipient->sms,
                'emailSendDate' => $recipient->emailSendDate,
                'smsSendDate' => $recipient->smsSendDate,
                'emailOpenDate' => $recipient->emailOpenDate,
                'smsOpenDate' => $recipient->smsOpenDate,
                'submissionId' => $recipient->submissionId,
                'dateCreated' => $recipient->dateCreated,
            ];
        }

        $headers = [
            Craft::t('campaign-manager', 'ID'),
            Craft::t('campaign-manager', 'Name'),
            Craft::t('campaign-manager', 'Email'),
            Craft::t('campaign-manager', 'Phone'),
            Craft::t('campaign-manager', 'Email Sent Date'),
            Craft::t('campaign-manager', 'SMS Sent Date'),
            Craft::t('campaign-manager', 'Email Opened Date'),
            Craft::t('campaign-manager', 'SMS Opened Date'),
            Craft::t('campaign-manager', 'Submission ID'),
            Craft::t('campaign-manager', 'Date Created'),
        ];

        // Build filename
        $settings = CampaignManager::$plugin->getSettings();
        $dateRangeLabel = $dateRange === 'all' ? 'alltime' : $dateRange;
        $extension = ExportHelper::extensionForFormat($format);
        $filename = ExportHelper::filename($settings, ['recipients', CampaignExportHelper::campaignSegment($campaignId), $site->handle, $dateRangeLabel], $extension);

        $dateColumns = ['emailSendDate', 'smsSendDate', 'emailOpenDate', 'smsOpenDate', 'dateCreated'];

        return $this->recipientDownload($rows, $headers, $format, $filename, $dateColumns, 'campaign_recipients_exported', [
            'campaignId' => $campaignId,
            'source' => 'manual',
            'summary' => Craft::t('campaign-manager', 'Campaign recipients exported'),
            'details' => [
                'format' => $format,
                'dateRange' => $dateRange,
                'siteId' => $site->id,
                'count' => count($rows),
            ],
            'siteScope' => ActivityLogRecord::SCOPE_SITES,
            'siteIds' => [(int)$site->id],
        ]);
    }

    /**
     * Activity records a prepared download. Leave the shared response ready
     * for Craft's error handler if preparation or activity logging fails.
     */
    private function recipientDownload(
        array $rows,
        array $headers,
        string $format,
        string $filename,
        array $dateColumns,
        string $action,
        array $context,
    ): Response {
        $response = Craft::$app->getResponse();
        $previous = [$response->format, $response->data, $response->content];
        $responseHeaders = $response->getHeaders();
        $previousHeaders = [];
        foreach (['Content-Type', 'Content-Disposition', 'Cache-Control', 'Pragma', 'Expires'] as $name) {
            $previousHeaders[$name] = $responseHeaders->get($name, null, false);
        }

        try {
            $download = ExportHelper::dispatchTable(
                rows: $rows,
                headers: $headers,
                format: $format,
                filename: $filename,
                dateColumns: $dateColumns,
                excelOptions: ['sheetTitle' => 'Recipients', 'literalStrings' => true],
            );
            CampaignManager::$plugin->activityLogs->log($action, $context);

            return $download;
        } catch (\Throwable $exception) {
            // Trimming may have failed after commit. Only undo response changes.
            try {
                [$response->format, $response->data, $response->content] = $previous;
                foreach ($previousHeaders as $name => $values) {
                    $responseHeaders->remove($name);
                    foreach ($values ?? [] as $value) {
                        $responseHeaders->add($name, $value);
                    }
                }
            } catch (\Throwable $restoreError) {
                Craft::error($restoreError, __METHOD__);
            } finally {
                throw $exception;
            }
        }
    }

    /**
     * Render the add recipient form with errors
     */
    protected function renderAddRecipientFormWithErrors(RecipientRecord $recipient, ?string $errorMessage = null): Response
    {
        if ($errorMessage) {
            Craft::$app->getSession()->setError($errorMessage);
        }

        $siteId = $recipient->siteId;
        $site = Craft::$app->getSites()->getSiteById($siteId);

        $campaign = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($recipient->campaignId)
            ->siteId($siteId)
            ->status(null)
            ->one();

        return $this->renderTemplate('campaign-manager/recipients/add', [
            'campaign' => $campaign,
            'campaignId' => $recipient->campaignId,
            'site' => $site,
            'recipient' => $recipient,
            'allowedCountries' => $campaign ? CampaignManager::$plugin->sms->resolveAllowedCountriesForSender($campaign->senderHandle) : null,
        ]);
    }

    /**
     * Return an error response
     *
     * @param array<string, mixed> $routeParams
     */
    protected function returnErrorResponse(string $errorMessage, array $routeParams = []): ?Response
    {
        if (Craft::$app->getRequest()->getAcceptsJson()) {
            return $this->asJson(['error' => $errorMessage]);
        }

        Craft::$app->getSession()->setError($errorMessage);

        Craft::$app->getUrlManager()->setRouteParams([
            'errorMessage' => $errorMessage,
        ] + $routeParams);

        return null;
    }

    /**
     * Whether the campaign's invitation delay can be read as a duration.
     * When it cannot, nothing may be queued for the campaign; the reason is
     * logged for the administrator who has to correct the campaign.
     */
    private function invitationDelayIsReadable(int $campaignId, ?string $invitationDelayPeriod): bool
    {
        try {
            InvitationScheduleHelper::delayInterval($invitationDelayPeriod);
        } catch (InvalidInvitationDelayException $e) {
            // Match the "message | {json-context}" format the LoggingTrait emits
            $context = json_encode([
                'campaignId' => $campaignId,
                'invitationDelayPeriod' => $invitationDelayPeriod,
                'error' => $e->getMessage(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            Craft::error('Invalid invitation delay period; invitations are not queued until the campaign is corrected | ' . $context, 'campaign-manager');

            return false;
        }

        return true;
    }

    /**
     * Return a success response. A warning names the part of the request
     * that did not happen although the action itself succeeded.
     */
    protected function returnSuccessResponse(mixed $returnUrlObject = null, ?string $warning = null): Response
    {
        if (Craft::$app->getRequest()->getAcceptsJson()) {
            return $this->asJson(['success' => true] + ($warning !== null ? ['warning' => $warning] : []));
        }

        if ($warning !== null) {
            Craft::$app->getSession()->setError($warning);
        }

        return $this->redirectToPostedUrl($returnUrlObject, Craft::$app->getRequest()->getReferrer());
    }

    /**
     * Load localized campaign variants in one batch, never outside editable sites.
     *
     * @param int[] $campaignIds
     * @param int[] $siteIds
     * @return array<int, array<int, Campaign>>
     */
    private function loadCampaignVariants(array $campaignIds, array $siteIds): array
    {
        $siteIds = array_values(array_intersect($siteIds, SiteAccessHelper::editableSiteIds()));
        if ($campaignIds === [] || $siteIds === []) {
            return [];
        }

        $map = [];
        foreach (Campaign::find()->id(array_values(array_unique($campaignIds)))
            ->siteId(array_values(array_unique($siteIds)))->status(null)->all() as $campaign) {
            $map[$campaign->id][$campaign->siteId] = $campaign;
        }

        return $map;
    }

    /**
     * Prefer the current site when allowed, then the supplied sites in order.
     *
     * @param int[] $siteIds
     * @return int[]
     */
    private function campaignSitePreference(array $siteIds): array
    {
        $siteIds = array_values(array_unique(array_map('intval', $siteIds)));
        $currentId = (int)Craft::$app->getSites()->getCurrentSite()->id;
        if (in_array($currentId, $siteIds, true)) {
            $siteIds = array_values(array_unique(array_merge([$currentId], $siteIds)));
        }

        return $siteIds;
    }

    /**
     * Resolve the campaign form within the response export scope.
     *
     * @param int[] $siteIds
     */
    private function findCampaignForFilter(int $campaignId, array $siteIds): ?Campaign
    {
        $siteIds = array_values(array_intersect($siteIds, SiteAccessHelper::editableSiteIds()));
        if ($siteIds === []) {
            return null;
        }

        return Campaign::find()->id($campaignId)->siteId($siteIds)->status(null)
            ->preferSites($this->campaignSitePreference($siteIds))->unique()->one();
    }

    /**
     * Get the site IDs where the campaign is enabled, scoped to editable sites.
     *
     * Fetches all variants of the campaign across editable sites in a single
     * query, filters to those enabled for their site.
     *
     * @return array<int>
     */
    private function _getCampaignEnabledEditableSiteIds(int $campaignId): array
    {
        $editableSiteIds = Craft::$app->getSites()->getEditableSiteIds();
        if ($editableSiteIds === []) {
            return [];
        }

        $variants = \lindemannrock\campaignmanager\elements\Campaign::find()
            ->id($campaignId)
            ->siteId($editableSiteIds)
            ->status(null)
            ->all();

        $enabledSiteIds = [];
        foreach ($variants as $variant) {
            if ($variant->getEnabledForSite()) {
                $enabledSiteIds[] = (int)$variant->siteId;
            }
        }

        return $enabledSiteIds;
    }

    /**
     * Whether the campaign is enabled for at least one site the current user can edit.
     */
    private function _isCampaignEnabledForAnyEditableSite(int $campaignId): bool
    {
        return $this->_getCampaignEnabledEditableSiteIds($campaignId) !== [];
    }
}
