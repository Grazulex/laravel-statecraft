<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Grazulex\LaravelStatecraft\Traits\HasStateHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal model storing its state in a "state" column and recording history.
 */
class TimeInStateDocument extends Model
{
    use HasStateHistory;

    protected $table = 'time_in_state_documents';

    protected $guarded = [];

    /**
     * Move the document to another state and record the transition.
     */
    public function moveTo(string $state): void
    {
        $from = (string) $this->getAttribute('state');
        $this->setAttribute('state', $state);
        $this->save();
        $this->recordStateTransition($from, $state);
    }
}

beforeEach(function () {
    config([
        'database.default' => 'testing',
        'statecraft.history.enabled' => true,
        'statecraft.history.table' => 'state_machine_history',
    ]);

    $migration = include __DIR__.'/../../database/migrations/2024_01_01_000000_create_state_machine_history_table.php';
    $migration->up();

    Schema::create('time_in_state_documents', function (Blueprint $table) {
        $table->id();
        $table->string('state');
        $table->timestamps();
    });
});

afterEach(function () {
    Carbon::setTestNow();
    Schema::dropIfExists('time_in_state_documents');
    Schema::dropIfExists('state_machine_history');
});

describe('time in state', function () {
    test('timeInCurrentState is measured from the latest transition into the current state', function () {
        Carbon::setTestNow('2026-01-01 10:00:00');
        $document = TimeInStateDocument::create(['state' => 'draft']);

        Carbon::setTestNow('2026-01-02 10:00:00');
        $document->moveTo('review');

        Carbon::setTestNow('2026-01-05 10:00:00');

        expect($document->enteredCurrentStateAt()?->toDateTimeString())->toBe('2026-01-02 10:00:00');

        $interval = $document->timeInCurrentState();
        expect($interval)->toBeInstanceOf(CarbonInterval::class);
        expect((int) $interval->totalDays)->toBe(3);
    });

    test('timeInCurrentState falls back to the creation date without history', function () {
        Carbon::setTestNow('2026-01-01 10:00:00');
        $document = TimeInStateDocument::create(['state' => 'draft']);

        Carbon::setTestNow('2026-01-01 12:30:00');

        expect((int) $document->timeInCurrentState()?->totalSeconds)->toBe(9000);
    });

    test('timeInCurrentState returns null when no entry date is known', function () {
        $document = new TimeInStateDocument(['state' => 'draft']);

        expect($document->timeInCurrentState())->toBeNull();
        expect($document->enteredCurrentStateAt())->toBeNull();
    });

    test('timeInState adds up every stay in a state', function () {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $document = TimeInStateDocument::create(['state' => 'draft']);

        Carbon::setTestNow('2026-01-01 02:00:00');
        $document->moveTo('review');

        Carbon::setTestNow('2026-01-01 05:00:00');
        $document->moveTo('draft');

        Carbon::setTestNow('2026-01-01 06:00:00');
        $document->moveTo('review');

        Carbon::setTestNow('2026-01-01 10:00:00');

        // draft: 00:00 -> 02:00 and 05:00 -> 06:00
        expect($document->secondsInState('draft'))->toBe(3 * 3600);
        // review: 02:00 -> 05:00 and 06:00 -> now (10:00)
        expect($document->secondsInState('review'))->toBe(7 * 3600);
        expect((int) $document->timeInState('review')->totalHours)->toBe(7);
        expect($document->secondsInState('published'))->toBe(0);
    });

    test('timeInState counts from creation when no transition was recorded', function () {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $document = TimeInStateDocument::create(['state' => 'draft']);

        Carbon::setTestNow('2026-01-01 00:10:00');

        expect($document->secondsInState('draft'))->toBe(600);
        expect($document->secondsInState('review'))->toBe(0);
    });
});

describe('stuck records scopes', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-01-01 00:00:00');
        $this->old = TimeInStateDocument::create(['state' => 'draft']);
        $this->old->moveTo('review');

        $this->otherState = TimeInStateDocument::create(['state' => 'draft']);
        $this->otherState->moveTo('approved');

        $this->noHistory = TimeInStateDocument::create(['state' => 'review']);

        Carbon::setTestNow('2026-01-04 00:00:00');
        $this->recent = TimeInStateDocument::create(['state' => 'draft']);
        $this->recent->moveTo('review');

        Carbon::setTestNow('2026-01-05 00:00:00');
    });

    test('stuckInState returns records in the state for more than N days', function () {
        $ids = TimeInStateDocument::query()->stuckInState('review', 3)->pluck('id')->all();

        expect($ids)->toBe([$this->old->id]);
    });

    test('stuckInState ignores records that moved recently', function () {
        $ids = TimeInStateDocument::query()->stuckInState('review', 0)->pluck('id')->sort()->values()->all();

        expect($ids)->toBe([$this->old->id, $this->recent->id]);
    });

    test('stuckFor returns records whose last transition is older than N days', function () {
        $ids = TimeInStateDocument::query()->stuckFor(3)->pluck('id')->sort()->values()->all();

        expect($ids)->toBe([$this->old->id, $this->otherState->id]);
    });
});
