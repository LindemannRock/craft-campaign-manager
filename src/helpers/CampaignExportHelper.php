<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\campaignmanager\helpers;

use Craft;
use lindemannrock\base\helpers\SafeSegmentHelper;
use lindemannrock\campaignmanager\elements\Campaign;

/**
 * Stable English campaign segments for export filenames.
 *
 * @since 5.17.0
 */
class CampaignExportHelper
{
    /**
     * Prefer the primary English site, then other editable English sites in
     * Craft's site order. Never use the current or exported site's language
     * to select the title, and never read a title from a forbidden site.
     */
    public static function campaignSegment(int $campaignId): string
    {
        $fallback = 'campaign-' . $campaignId;
        $editableSiteIds = SiteAccessHelper::editableSiteIds();
        $englishSiteIds = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (in_array((int)$site->id, $editableSiteIds, true)
                && preg_match('/^en(?:[-_]|$)/i', $site->language)) {
                $englishSiteIds[] = (int)$site->id;
            }
        }
        if ($englishSiteIds === []) {
            return $fallback;
        }

        $primaryId = (int)Craft::$app->getSites()->getPrimarySite()->id;
        if (in_array($primaryId, $englishSiteIds, true)) {
            $englishSiteIds = array_values(array_unique(array_merge([$primaryId], $englishSiteIds)));
        }

        $campaign = Campaign::find()->id($campaignId)->siteId($englishSiteIds)
            ->status(null)->preferSites($englishSiteIds)->unique()->one();

        return SafeSegmentHelper::filenamePart($campaign?->title, $fallback);
    }
}
