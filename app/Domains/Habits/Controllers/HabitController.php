<?php

namespace App\Domains\Habits\Controllers;

use App\Domains\Habits\DTOs\HabitDTO;
use App\Domains\Habits\DTOs\HabitLogDTO;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Requests\LogHabitRequest;
use App\Domains\Habits\Requests\StoreHabitRequest;
use App\Domains\Habits\Requests\UnlogHabitRequest;
use App\Domains\Habits\Requests\UpdateHabitRequest;
use App\Domains\Habits\Resources\HabitResource;
use App\Domains\Habits\Services\HabitService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HabitController extends Controller
{
    public function __construct(
        private readonly HabitService $habitService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $habits = $this->habitService->list($request->user(), $request->query());

        return $this->paginatedSuccess(HabitResource::collection($habits));
    }

    public function today(Request $request): JsonResponse
    {
        $habits = $this->habitService->getTodayHabits($request->user());

        return $this->success(HabitResource::collection($habits));
    }

    public function store(StoreHabitRequest $request): JsonResponse
    {
        $habit = $this->habitService->create(
            $request->user(),
            HabitDTO::fromArray($request->validated())
        );

        return $this->created(new HabitResource($this->habitService->forDisplay($habit)), 'Habit created');
    }

    public function show(Request $request, Habit $habit): JsonResponse
    {
        $this->authorize('view', $habit);

        return $this->success(new HabitResource($this->habitService->forDisplay($habit)));
    }

    public function update(UpdateHabitRequest $request, Habit $habit): JsonResponse
    {
        $this->authorize('update', $habit);
        $habit = $this->habitService->update($habit, HabitDTO::fromArray($request->validated()));

        return $this->success(new HabitResource($this->habitService->forDisplay($habit)), 'Habit updated');
    }

    public function destroy(Request $request, Habit $habit): JsonResponse
    {
        $this->authorize('delete', $habit);
        $this->habitService->delete($habit);

        return $this->noContent();
    }

    public function archive(Request $request, Habit $habit): JsonResponse
    {
        $this->authorize('update', $habit);
        $habit = $this->habitService->archive($habit, true);

        return $this->success(new HabitResource($this->habitService->forDisplay($habit)), 'Habit archived');
    }

    public function unarchive(Request $request, Habit $habit): JsonResponse
    {
        $this->authorize('update', $habit);
        $habit = $this->habitService->archive($habit, false);

        return $this->success(new HabitResource($this->habitService->forDisplay($habit)), 'Habit unarchived');
    }

    public function log(LogHabitRequest $request, Habit $habit): JsonResponse
    {
        $this->authorize('update', $habit);
        $this->habitService->log($habit, HabitLogDTO::fromArray($request->validated()));

        return $this->success(new HabitResource($this->habitService->forDisplay($habit->fresh())), 'Habit logged');
    }

    public function unlog(UnlogHabitRequest $request, Habit $habit): JsonResponse
    {
        $this->authorize('update', $habit);
        $this->habitService->unlog($habit, $request->validated()['date']);

        return $this->success(new HabitResource($this->habitService->forDisplay($habit->fresh())), 'Log removed');
    }

    public function stats(Request $request, Habit $habit): JsonResponse
    {
        $this->authorize('view', $habit);

        return $this->success([
            'habit' => new HabitResource($habit),
            'stats' => $this->habitService->getStats($habit),
        ]);
    }

    public function heatmap(Request $request, Habit $habit): JsonResponse
    {
        $this->authorize('view', $habit);
        $days = min(max((int) $request->query('days', 365), 1), 730);

        return $this->success($this->habitService->getHeatmap($habit, $days));
    }
}
