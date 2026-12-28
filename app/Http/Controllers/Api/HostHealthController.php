<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\HostHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
}
