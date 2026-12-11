<?php
/**
 * Campaign Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\campaignmanager\migrations;

use craft\db\Migration;

/**
 * Add independent invitation attempt identities to existing recipients.
 *
 * @since 5.17.1
 */
class m261210_000000_add_invitation_attempt_uids extends Migration
{
    public function safeUp(): void
    {
        $table = '{{%campaignmanager_recipients}}';
        foreach (['emailAttemptUid', 'smsAttemptUid'] as $column) {
            if (!$this->db->columnExists($table, $column, true)) {
                $this->addColumn($table, $column, $this->char(36)->null());
            }
        }
    }

    public function safeDown(): bool
    {
        // Removing unresolved attempts would discard delivery evidence.
        return false;
    }
}
