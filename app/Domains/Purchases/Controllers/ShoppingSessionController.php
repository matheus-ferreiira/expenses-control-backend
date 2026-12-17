<?php

namespace App\Domains\Purchases\Controllers;

use App\Domains\Purchases\Models\ShoppingSession;
use App\Domains\Purchases\Requests\FinishShoppingSessionRequest;
use App\Domains\Purchases\Requests\StoreShoppingSessionRequest;
use App\Domains\Purchases\Requests\UpdateShoppingSessionRequest;
use App\Domains\Purchases\Resources\ShoppingSessionResource;
use App\Domains\Purchases\Services\ShoppingSessionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShoppingSessionController extends Controller
{
    public function __construct(private readonly ShoppingSessionService $sessions) {}

    public function index(Request $request): JsonResponse
    {
        $sessions = ShoppingSession::forUser($request->user()->id)
            ->with('items')
            ->orderByDesc('created_at')
            ->get();

        return $this->success(ShoppingSessionResource::collection($sessions));
    }

    public function store(StoreShoppingSessionRequest $request): JsonResponse
    {
        // Toda a UI assume no máximo UMA lista ativa — duas ativas quebram
        // o card da página e o sheet (podem mostrar listas diferentes).
        $hasActive = ShoppingSession::forUser($request->user()->id)
            ->where('status', 'active')
            ->exists();

        if ($hasActive) {
            return $this->error('Já existe uma lista ativa. Finalize ou exclua a atual antes de criar outra.', 422);
        }

        $session = ShoppingSession::create([
            'user_id' => $request->user()->id,
            'title' => $request->title,
            'status' => 'active',
        ]);

        return $this->created(new ShoppingSessionResource($session->load('items')), 'Sessão criada');
    }

    public function show(Request $request, ShoppingSession $session): JsonResponse
    {
        $this->authorize('view', $session);

        return $this->success(new ShoppingSessionResource($session->load('items')));
    }

    public function finish(FinishShoppingSessionRequest $request, ShoppingSession $session): JsonResponse
    {
        $this->authorize('finish', $session);
        $session = $this->sessions->finish($request->user(), $session, $request->validated());

        return $this->success(new ShoppingSessionResource($session), 'Compra finalizada');
    }

    public function update(UpdateShoppingSessionRequest $request, ShoppingSession $session): JsonResponse
    {
        $this->authorize('update', $session);

        $session->update($request->validated());

        return $this->success(new ShoppingSessionResource($session->load('items')));
    }

    public function reopen(Request $request, ShoppingSession $session): JsonResponse
    {
        $this->authorize('update', $session);
        $session = $this->sessions->reopen($session);

        return $this->success(new ShoppingSessionResource($session), 'Sessão reaberta');
    }

    public function destroy(Request $request, ShoppingSession $session): JsonResponse
    {
        $this->authorize('delete', $session);
        $session->delete();

        return $this->noContent();
    }
}
