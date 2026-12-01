<?php

declare(strict_types=1);

namespace Grazulex\LaravelStatecraft\Traits;

use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Grazulex\LaravelStatecraft\Models\StateTransition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

trait HasStateHistory
{
    /**
     * Get the state transition history for this model.
     */
    public function stateHistory(): MorphMany
    {
        return $this->morphMany(StateTransition::class, 'model');
    }

    /**
     * Get the latest state transition.
     */
    public function latestStateTransition(): ?StateTransition
    {
        /** @var StateTransition|null $result */
        $result = $this->stateHistory()->latest()->first();

        return $result;
    }

    /**
     * Record a state transition.
     */
    public function recordStateTransition(string $fromState, string $toState, ?string $guard = null, ?string $action = null, array $metadata = []): void
    {
        if (config('statecraft.history.enabled', false)) {
            $this->stateHistory()->create([
                'from_state' => $fromState,
                'to_state' => $toState,
                'guard' => $guard,
                'action' => $action,
                'metadata' => $metadata,
                'state_machine' => $this->getStateMachineName(),
                'transition' => $action, // Use action as transition name for now
            ]);
        }
    }

    /**
     * Get the moment the model entered its current state.
     *
     * Uses the latest recorded transition into the current state. When no
     * transition has been recorded, falls back to the model's creation date
     * (null when the model has no created_at value).
     */
    public function enteredCurrentStateAt(): ?CarbonInterface
    {
        $currentState = $this->getAttribute($this->getStateFieldForHistory());

        /** @var StateTransition|null $transition */
        $transition = $this->stateHistory()
            ->where('to_state', $currentState)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($transition !== null) {
            return Carbon::parse($transition->created_at);
        }

        $createdAt = $this->getAttribute('created_at');

        return $createdAt === null ? null : Carbon::parse($createdAt);
    }

    /**
     * Get how long the model has been in its current state.
     *
     * Returns null when the entry date cannot be determined.
     */
    public function timeInCurrentState(): ?CarbonInterval
    {
        $enteredAt = $this->enteredCurrentStateAt();

        if (! $enteredAt instanceof CarbonInterface) {
            return null;
        }

        return CarbonInterval::seconds(max(0, (int) $enteredAt->diffInSeconds(Carbon::now(), true)))->cascade();
    }

    /**
     * Get the total time the model has spent in a given state, based on the history.
     *
     * Every stay in the state is added up. A stay that is still in progress counts
     * until now. The time before the first recorded transition is counted from the
     * model's creation date when available.
     */
    public function timeInState(string $state): CarbonInterval
    {
        return CarbonInterval::seconds($this->secondsInState($state))->cascade();
    }

    /**
     * Get the total number of seconds the model has spent in a given state.
     */
    public function secondsInState(string $state): int
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, StateTransition> $transitions */
        $transitions = $this->stateHistory()
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $now = Carbon::now();
        $total = 0;

        if ($transitions->isEmpty()) {
            $createdAt = $this->getAttribute('created_at');

            if ($createdAt !== null && $this->getAttribute($this->getStateFieldForHistory()) === $state) {
                $total += (int) Carbon::parse($createdAt)->diffInSeconds($now, true);
            }

            return $total;
        }

        $first = $transitions->first();
        $createdAt = $this->getAttribute('created_at');

        if ($createdAt !== null && $first->from_state === $state) {
            $start = Carbon::parse($createdAt);
            $end = Carbon::parse($first->created_at);

            if ($end->greaterThan($start)) {
                $total += (int) $start->diffInSeconds($end, true);
            }
        }

        $values = $transitions->values();
        $count = $values->count();

        for ($i = 0; $i < $count; $i++) {
            /** @var StateTransition $transition */
            $transition = $values[$i];

            if ($transition->to_state !== $state) {
                continue;
            }

            $start = Carbon::parse($transition->created_at);

            /** @var StateTransition|null $next */
            $next = $values[$i + 1] ?? null;
            $end = $next !== null ? Carbon::parse($next->created_at) : $now;

            if ($end->greaterThan($start)) {
                $total += (int) $start->diffInSeconds($end, true);
            }
        }

        return $total;
    }

    /**
     * Scope: records currently in the given state whose last transition is older than the given number of days.
     *
     * Records without any recorded transition into that state are not returned.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeStuckInState(Builder $query, string $state, int $days): Builder
    {
        $threshold = Carbon::now()->subDays($days);

        return $query
            ->where($this->qualifyColumn($this->getStateFieldForHistory()), $state)
            ->whereHas('stateHistory', function (Builder $history) use ($state, $threshold): void {
                $history->where('to_state', $state)->where('created_at', '<=', $threshold);
            })
            ->whereDoesntHave('stateHistory', function (Builder $history) use ($threshold): void {
                $history->where('created_at', '>', $threshold);
            });
    }

    /**
     * Scope: records whose last transition, whatever the state, is older than the given number of days.
     *
     * Records without any recorded transition are not returned.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeStuckFor(Builder $query, int $days): Builder
    {
        $threshold = Carbon::now()->subDays($days);

        return $query
            ->whereHas('stateHistory', function (Builder $history) use ($threshold): void {
                $history->where('created_at', '<=', $threshold);
            })
            ->whereDoesntHave('stateHistory', function (Builder $history) use ($threshold): void {
                $history->where('created_at', '>', $threshold);
            });
    }

    /**
     * Get the name of the attribute holding the state.
     */
    private function getStateFieldForHistory(): string
    {
        // @phpstan-ignore-next-line
        if (method_exists($this, 'getStateMachineManager')) {
            return $this->getStateMachineManager()->getDefinition()->getField();
        }

        return 'state';
    }

    /**
     * Get the state machine name for history tracking.
     */
    private function getStateMachineName(): string
    {
        // @phpstan-ignore-next-line
        if (method_exists($this, 'getStateMachineDefinitionName')) {
            return $this->getStateMachineDefinitionName();
        }

        return class_basename(static::class).'Workflow';
    }
}
