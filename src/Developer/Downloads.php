<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\MembersAccess\Services\DownloadManager;

defined('ABSPATH') || exit;

/** Member-rule downloads only; native WooCommerce order permissions remain separate. */
final class Downloads extends MemberContext
{
    public function files(array $args = [])
    {
        $this->refreshEvaluation();
        return $this->rulePage((new DownloadManager())->previewDownloads($this->user_id, $this->subscription_id), $args, ['download_id', 'file_id', 'file_name', 'rule_id', 'eligible', 'reason', 'limit', 'used', 'remaining', 'granted_at', 'expires_at', 'expiry_days', 'download_url']);
    }

    public function data(array $fields = [])
    {
        return $this->selectGroups([
            'context' => $this->context(),
            'availability' => ['available' => true, 'enabled' => arraysubs_is_members_access_enabled()],
            'policy' => ['scope' => 'member_rule_files', 'renewals_reset_usage' => false, 'expiry_starts_on_availability' => true],
            'files' => fn() => $this->files(),
        ], $fields);
    }
}
