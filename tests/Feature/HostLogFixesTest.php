<?php

namespace Tests\Feature;

use App\Exceptions\UploadFinalizingException;
use App\Models\User;
use App\Services\FileActivityLogger;
use App\Services\FileManagerService;
use App\Services\FileNameService;
use App\Services\FileTransferService;
use App\Services\HostHealthService;
use App\Services\PermissionService;
use App\Services\SanjadSyncService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HostLogFixesTest extends TestCase
{
    public function test_unauthenticated_api_request_without_accept_json_returns_401_instead_of_route_login_error(): void
    {
        $response = $this->get('/api/host-health');

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Unauthenticated.',
            ]);
    }

    public function test_sanjad_fetch_classes_retries_on_connection_exception_and_forces_ipv4(): void
    {
        config([
            'services.sanjad.base_url' => 'https://sanjad.ir/api/external/v1',
            'services.sanjad.token' => 'test-token',
        ]);

        $attempts = 0;

        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;

            if ($attempts === 1) {
                throw new ConnectionException('cURL error 28: Resolving timed out');
            }

            return Http::response([
                ['id' => 1, 'name' => 'Class A'],
            ], 200);
        });

        $service = new SanjadSyncService($this->createMock(FileManagerService::class));
        $result = $service->fetchClassesFromSanjad();

        $this->assertSame(2, $attempts);
        $this->assertCount(1, $result);
        $this->assertSame('Class A', $result[0]['name']);
    }

    public function test_concurrent_finalize_throws_upload_finalizing_exception_when_lock_is_held(): void
    {
        $uploadId = 'test_lock_' . uniqid();
        $lockDir = storage_path('app/temp_uploads');
        if (! is_dir($lockDir)) {
            mkdir($lockDir, 0775, true);
        }

        $lockPath = "{$lockDir}/{$uploadId}.lock";
        $handle = fopen($lockPath, 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        try {
            $service = new FileTransferService($this->createMock(FileNameService::class));

            $this->expectException(UploadFinalizingException::class);
            $service->finalizeAndTransfer($uploadId, 2, 'sample.pdf', '1405-07/ریاضی/9');
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            @unlink($lockPath);
        }
    }

    public function test_upload_returns_200_finalizing_when_another_request_is_already_finalizing(): void
    {
        Storage::fake('local');

        $user = new User();
        $user->id = 3;

        $permissionService = $this->createMock(PermissionService::class);
        $permissionService->method('normalizeBrowsePath')->willReturn('1405-07/ریاضی/9');
        $permissionService->method('checkAccess')->willReturn(true);
        $this->app->instance(PermissionService::class, $permissionService);

        $transferService = $this->createMock(FileTransferService::class);
        $transferService->expects($this->once())->method('storeChunk');
        $transferService->method('checkUploadStatus')->willReturn([
            'received_count' => 123,
            'missing_chunks' => [],
            'complete' => true,
        ]);
        $transferService->method('finalizeAndTransfer')
            ->willThrowException(new UploadFinalizingException('پردازش نهایی این فایل در حال انجام است.'));
        $this->app->instance(FileTransferService::class, $transferService);

        $activityLogger = $this->createMock(FileActivityLogger::class);
        $activityLogger->expects($this->never())->method('log');
        $this->app->instance(FileActivityLogger::class, $activityLogger);

        $response = $this->actingAs($user, 'sanctum')
            ->post('/api/files/upload', [
                'upload_id' => 'upload_123',
                'chunk_index' => 122,
                'total_chunks' => 123,
                'filename' => 'lesson.pdf',
                'season' => '1405-07',
                'lesson' => 'ریاضی',
                'grade' => '9',
                'chunk' => UploadedFile::fake()->create('chunk_122', 10),
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'upload_id' => 'upload_123',
                'chunk_index' => '122',
                'complete' => false,
                'finalizing' => true,
            ]);
    }

    public function test_host_health_service_auto_clears_temp_uploads_only_when_disk_usage_exceeds_90_percent(): void
    {
        $serviceOver90 = $this->getMockBuilder(HostHealthService::class)
            ->onlyMethods(['getDiskUsageMetrics', 'clearTempUploads'])
            ->getMock();

        $serviceOver90->method('getDiskUsageMetrics')->willReturn([
            'used_percentage' => 92.5,
            'used_gb' => 0.93,
            'free_gb' => 0.07,
            'total_gb' => 1.0,
            'source' => 'test',
            'scanned_path' => '/tmp',
        ]);
        $serviceOver90->expects($this->once())
            ->method('clearTempUploads')
            ->willReturn([
                'deleted_files' => 3,
                'deleted_directories' => 1,
                'message' => 'cleaned',
            ]);

        $resOver90 = $serviceOver90->cleanupTempUploadsIfDiskFull(90.0, false);
        $this->assertTrue($resOver90['cleaned']);
        $this->assertSame(92.5, $resOver90['used_percentage']);
        $this->assertSame(3, $resOver90['cleanup_result']['deleted_files']);

        $serviceUnder90 = $this->getMockBuilder(HostHealthService::class)
            ->onlyMethods(['getDiskUsageMetrics', 'clearTempUploads'])
            ->getMock();

        $serviceUnder90->method('getDiskUsageMetrics')->willReturn([
            'used_percentage' => 89.9,
            'used_gb' => 0.9,
            'free_gb' => 0.1,
            'total_gb' => 1.0,
            'source' => 'test',
            'scanned_path' => '/tmp',
        ]);
        $serviceUnder90->expects($this->never())->method('clearTempUploads');

        $resUnder90 = $serviceUnder90->cleanupTempUploadsIfDiskFull(90.0, false);
        $this->assertFalse($resUnder90['cleaned']);
        $this->assertSame(89.9, $resUnder90['used_percentage']);
    }
}
