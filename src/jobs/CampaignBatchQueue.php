<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\campaignmanager\jobs;

use craft\queue\Queue;
use yii\base\Event;

/**
 * Writes a campaign child to the configured Craft queue without sending a proxy notification.
 *
 * @internal
 * @since 5.18.0
 */
final class CampaignBatchQueue extends Queue
{
    public function __construct(private readonly Queue $destination, string $componentId)
    {
        parent::__construct([
            'channel' => $destination->channel ?? $componentId,
            'db' => $destination->db,
            'tableName' => $destination->tableName,
            'mutex' => $destination->mutex,
            'serializer' => $destination->serializer,
            'strictJobType' => $destination->strictJobType,
            'ttr' => $destination->ttr,
        ]);
    }

    public function trigger($name, ?Event $event = null): void
    {
        // Preserve push listeners on the application's queue, including admission vetoes.
        $this->destination->trigger($name, $event);
    }
}
