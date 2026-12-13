<?php

declare(strict_types=1);

namespace App\AgentNative;

use App\Models\AgentNativeState;
use App\Models\User;
use App\Models\Workspace;
use App\Support\TraceSanitizer;
use Illuminate\Support\Facades\DB;

class ApplicationStateStore
{
    /**
     * @return array<string, array{value: array<mixed>, version: int, updated_by_surface: string, updated_at: string|null}>
     */
    public function snapshot(Workspace $workspace, User $user): array
    {
        $states = AgentNativeState::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $user->getKey())
            ->orderBy('key')
            ->get();

        $snapshot = [];

        foreach ($states as $state) {
            $snapshot[$state->key] = [
                'value' => $state->value ?? [],
                'version' => (int) $state->version,
                'updated_by_surface' => $state->updated_by_surface,
                'updated_at' => $state->updated_at?->toIso8601String(),
            ];
        }

        return $snapshot;
    }

    /**
     * @param  array<mixed>  $value
     */
    public function put(
        Workspace $workspace,
        User $user,
        string $key,
        array $value,
        string $surface = 'ui',
    ): AgentNativeState {
        $sanitizedValue = TraceSanitizer::sanitizeArray($value);

        return DB::transaction(function () use ($workspace, $user, $key, $sanitizedValue, $surface): AgentNativeState {
            $state = AgentNativeState::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('user_id', $user->getKey())
                ->where('key', $key)
                ->lockForUpdate()
                ->first();

            if ($state !== null) {
                $state->forceFill([
                    'value' => $sanitizedValue,
                    'version' => $state->version + 1,
                    'updated_by_surface' => $surface,
                ])->save();

                return $state->refresh();
            }

            return AgentNativeState::create([
                'workspace_id' => $workspace->getKey(),
                'user_id' => $user->getKey(),
                'key' => $key,
                'value' => $sanitizedValue,
                'version' => 1,
                'updated_by_surface' => $surface,
            ]);
        });
    }

    public function forget(Workspace $workspace, User $user, string $key): void
    {
        AgentNativeState::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $user->getKey())
            ->where('key', $key)
            ->delete();
    }
}
