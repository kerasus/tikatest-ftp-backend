<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\HostHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

class HostHealthController extends Controller
{
    public function __construct()
    {
        $this->middleware('role:admin');
    }

    public function index(Request $request, HostHealthService $hostHealthService): JsonResponse
    {
        $forceRefresh = $request->boolean('refresh', false);

        return response()->json($hostHealthService->runAll($forceRefresh));
    }

    public function clearTempUploads(HostHealthService $hostHealthService): JsonResponse
    {
        return response()->json($hostHealthService->clearTempUploads());
    }

    public function runOptimize(): JsonResponse
    {
        Artisan::call('config:cache');
        Artisan::call('route:cache');
        Artisan::call('view:cache');
        Artisan::call('event:cache');

        Cache::forget('server_disk_usage_info');

        return response()->json([
            'message' => 'سیستم با موفقیت بهینه‌سازی شد!',
            'output' => Artisan::output(),
        ]);
    }
}
