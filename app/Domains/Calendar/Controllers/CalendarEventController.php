<?php

namespace App\Domains\Calendar\Controllers;

use App\Domains\Calendar\DTOs\CalendarEventDTO;
use App\Domains\Calendar\Models\CalendarEvent;
use App\Domains\Calendar\Requests\CalendarEventFilterRequest;
use App\Domains\Calendar\Requests\DeleteCalendarEventRequest;
use App\Domains\Calendar\Requests\StoreCalendarEventRequest;
use App\Domains\Calendar\Requests\UpdateCalendarEventRequest;
use App\Domains\Calendar\Resources\CalendarEventResource;
use App\Domains\Calendar\Resources\CalendarOccurrenceResource;
use App\Domains\Calendar\Services\CalendarService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CalendarEventController extends Controller
{
    public function __construct(
        private readonly CalendarService $calendarService,
    ) {}

    /** Occurrences in the window: recurring events appear once per repetition. */
    public function index(CalendarEventFilterRequest $request): JsonResponse
    {
        [$from, $to] = $request->range();
        $occurrences = $this->calendarService->occurrencesInRange($request->user(), $from, $to);

        return $this->success(CalendarOccurrenceResource::collection($occurrences));
    }

    public function upcoming(Request $request): JsonResponse
    {
        $days = max(1, min(365, (int) $request->query('days', 7)));
        $occurrences = $this->calendarService->upcomingOccurrences($request->user(), $days);

        return $this->success(CalendarOccurrenceResource::collection($occurrences));
    }

    public function store(StoreCalendarEventRequest $request): JsonResponse
    {
        $event = $this->calendarService->create(
            $request->user(),
            CalendarEventDTO::fromArray($request->validated())
        );

        return $this->created(new CalendarEventResource($event), 'Event created');
    }

    public function show(Request $request, CalendarEvent $calendarEvent): JsonResponse
    {
        $this->authorize('view', $calendarEvent);

        return $this->success(new CalendarEventResource($calendarEvent));
    }

    public function update(UpdateCalendarEventRequest $request, CalendarEvent $calendarEvent): JsonResponse
    {
        $this->authorize('update', $calendarEvent);
        $occurrenceDate = $request->validated('occurrence_date');

        if ($request->validated('scope') === 'occurrence') {
            $event = $this->calendarService->detachOccurrence($calendarEvent, $occurrenceDate, $request->fields());

            return $this->created(new CalendarEventResource($event), 'Occurrence updated');
        }

        $data = array_merge([
            'title' => $calendarEvent->title,
            'description' => $calendarEvent->description,
            'location' => $calendarEvent->location,
            'start_date' => $calendarEvent->start_date,
            'end_date' => $calendarEvent->end_date,
            'is_all_day' => $calendarEvent->is_all_day,
            'color' => $calendarEvent->color,
            'recurrence_rule' => $calendarEvent->recurrence_rule,
        ], $request->fields());

        $event = $this->calendarService->updateSeries($calendarEvent, CalendarEventDTO::fromArray($data), $occurrenceDate);

        return $this->success(new CalendarEventResource($event), 'Event updated');
    }

    public function destroy(DeleteCalendarEventRequest $request, CalendarEvent $calendarEvent): JsonResponse
    {
        $this->authorize('delete', $calendarEvent);

        if ($request->validated('scope') === 'occurrence') {
            $this->calendarService->deleteOccurrence($calendarEvent, $request->validated('occurrence_date'));
        } else {
            $this->calendarService->delete($calendarEvent);
        }

        return $this->noContent();
    }
}
