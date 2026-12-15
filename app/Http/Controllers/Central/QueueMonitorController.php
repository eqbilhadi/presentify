<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\BulkQueueActionRequest;
use App\Models\User;
use App\Services\Central\QueueMonitorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QueueMonitorController extends Controller
{
    public function __construct(
        private readonly QueueMonitorService $queueMonitorService,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $queue = is_string($request->query('queue')) ? $request->query('queue') : null;
        $search = is_string($request->query('search')) ? $request->query('search') : null;

        $data = $this->queueMonitorService->getWorkspaceData(
            queue: $queue,
            search: $search,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($data);
        }

        return Inertia::render('central/queue-monitor/index', $data);
    }

    public function retry(Request $request, string $uuid): RedirectResponse|JsonResponse
    {
        $actor = $request->user();
        $result = $this->queueMonitorService->retryJob(
            uuid: $uuid,
            actor: $actor instanceof User ? $actor : null,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($result);
        }

        return back()->with('success', $result['message']);
    }

    public function retryAll(BulkQueueActionRequest $request): RedirectResponse|JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validated();
        $queue = is_string($validated['queue'] ?? null) ? $validated['queue'] : null;

        $result = $this->queueMonitorService->retryAll(
            queue: $queue,
            actor: $actor instanceof User ? $actor : null,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($result);
        }

        return back()->with('success', $result['message']);
    }

    public function destroy(Request $request, string $uuid): RedirectResponse|JsonResponse
    {
        $actor = $request->user();
        $result = $this->queueMonitorService->deleteFailedJob(
            uuid: $uuid,
            actor: $actor instanceof User ? $actor : null,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($result);
        }

        return back()->with('success', $result['message']);
    }

    public function flush(BulkQueueActionRequest $request): RedirectResponse|JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validated();
        $queue = is_string($validated['queue'] ?? null) ? $validated['queue'] : null;

        $result = $this->queueMonitorService->flushFailedJobs(
            queue: $queue,
            actor: $actor instanceof User ? $actor : null,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($result);
        }

        return back()->with('success', $result['message']);
    }
}
