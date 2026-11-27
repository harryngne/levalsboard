<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PxNode;

/**
 * Quan sát viên cho máy chủ proxy (`PxNode`): phát sự kiện đồng bộ cấu hình node tới Plugin và làm mới phiên bản người dùng.
 */
class ServerObserver
{
    /**
     * Phát sự kiện khi thêm máy chủ node mới.
     */
    public function created(PxNode $node): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('server.created', $node);
        }
    }

    /**
     * Phát sự kiện khi cập nhật cấu hình máy chủ node.
     */
    public function updated(PxNode $node): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('server.updated', $node);
        }
    }

    /**
     * Phát sự kiện chung sau khi lưu node và báo đồng bộ danh sách người dùng nếu thay đổi nhóm phân quyền.
     */
    public function saved(PxNode $node): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('server.saved', $node);
        }

        if ($node->wasChanged('group_ids') && function_exists('pxUsersTouched')) {
            pxUsersTouched();
        }
    }

    /**
     * Phát sự kiện sau khi xoá máy chủ node.
     */
    public function deleted(PxNode $node): void
    {
        if (function_exists('plugin_action')) {
            plugin_action('server.deleted', $node);
        }

        if (function_exists('pxUsersTouched')) {
            pxUsersTouched();
        }
    }
}
