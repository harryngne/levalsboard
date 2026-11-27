<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\ApiController;
use App\Http\Controllers\Controller;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\InterceptResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ điều khiển giao thức UniProxy dành cho máy chủ Node (`Xboard-Node` / `levals-node`)
 * tương thích chuẩn `/api/v1/server/UniProxy/{action}` và `/api/v2/server/UniProxy/{action}`.
 */
class UniProxyController extends Controller
{
    /**
     * Trả về cấu hình giao thức của máy chủ node (`GET /UniProxy/config`).
     */
    public function config(Request $request): Response
    {
        return $this->dispatchNodeAction($request, 'config');
    }

    /**
     * Trả về danh sách người dùng hợp lệ được phép kết nối vào node (`GET /UniProxy/user`).
     */
    public function user(Request $request): Response
    {
        return $this->dispatchNodeAction($request, 'user');
    }

    /**
     * Nhận lưu lượng tải lên / tải xuống do node báo cáo về (`POST /UniProxy/push`).
     */
    public function push(Request $request): Response
    {
        return $this->dispatchNodeAction($request, 'push');
    }

    /**
     * Nhận danh sách địa chỉ IP đang trực tuyến trên node (`POST /UniProxy/alive`).
     */
    public function alive(Request $request): Response
    {
        return $this->dispatchNodeAction($request, 'alive');
    }

    /**
     * Trả về danh sách số thiết bị đang trực tuyến toàn cụm để đồng bộ giới hạn thiết bị (`GET /UniProxy/alivelist`).
     */
    public function alivelist(Request $request): Response
    {
        return $this->dispatchNodeAction($request, 'alivelist');
    }

    /**
     * Nhận thông số tải CPU / RAM / Swap / Disk của máy chủ node (`POST /UniProxy/status`).
     */
    public function status(Request $request): Response
    {
        return $this->dispatchNodeAction($request, 'status');
    }

    /**
     * Điểm vào tổng quát cho mọi hành động UniProxy mở rộng.
     */
    public function handle(Request $request, string $what): Response
    {
        return $this->dispatchNodeAction($request, $what);
    }

    /**
     * Chuyển tiếp yêu cầu tới lõi xử lý node `px_node` kèm phát sự kiện HookManager.
     */
    protected function dispatchNodeAction(Request $request, string $what): Response
    {
        try {
            HookManager::call('server.uniproxy.before', $what, $request);
            return app(ApiController::class)->op($request, 'px_node', ['__px' => $what], false);
        } catch (InterceptResponseException $e) {
            return $e->getResponse();
        }
    }
}
