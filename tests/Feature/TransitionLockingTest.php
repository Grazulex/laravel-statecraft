<?php

declare(strict_types=1);

use Grazulex\LaravelStatecraft\Contracts\Action;
use Grazulex\LaravelStatecraft\Exceptions\InvalidTransitionException;
use Grazulex\LaravelStatecraft\Traits\HasStateHistory;
use Grazulex\LaravelStatecraft\Traits\HasStateMachine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class LockingInvoice extends Model
{
    use HasStateHistory, HasStateMachine;

    protected $table = 'locking_invoices';

    protected $guarded = [];

    protected function getStateMachineDefinitionName(): string
    {
        return 'LockingInvoiceWorkflow';
    }
}

class LockingInvoicePay implements Action
{
    public static int $calls = 0;

    public function execute(Model $model, string $from, string $to): void
    {
        self::$calls++;
    }
}

beforeEach(function () {
    $this->lockingDir = sys_get_temp_dir().'/statecraft-locking-'.uniqid();
    File::ensureDirectoryExists($this->lockingDir);

    File::put($this->lockingDir.'/locking_invoice_workflow.yaml', <<<'YAML'
state_machine:
  name: LockingInvoiceWorkflow
  model: LockingInvoice
  states: [pending, approved, rejected, cancelled, paid]
  initial: pending
  transitions:
    - from: pending
      to: approved
    - from: pending
      to: rejected
    - from: pending
      to: cancelled
    - from: approved
      to: paid
      action: LockingInvoicePay
YAML);

    config([
        'database.default' => 'testing',
        'statecraft.state_machines_path' => $this->lockingDir,
        'statecraft.history.enabled' => true,
        'statecraft.history.table' => 'state_machine_history',
    ]);

    $migration = include __DIR__.'/../../database/migrations/2024_01_01_000000_create_state_machine_history_table.php';
    $migration->up();

    Schema::create('locking_invoices', function (Blueprint $table) {
        $table->id();
        $table->string('state')->nullable();
        $table->timestamps();
    });

    LockingInvoicePay::$calls = 0;
});

afterEach(function () {
    Schema::dropIfExists('locking_invoices');
    Schema::dropIfExists('state_machine_history');
    File::deleteDirectory($this->lockingDir);
});

describe('transition locking', function () {
    test('a stale copy of the record cannot run the same transition again', function () {
        $invoice = LockingInvoice::create(['state' => 'approved']);

        $first = LockingInvoice::find($invoice->id);
        $second = LockingInvoice::find($invoice->id);

        expect($first->transition('paid'))->toBeTrue();
        expect(fn () => $second->transition('paid'))->toThrow(InvalidTransitionException::class, 'changed since it was loaded');

        expect(LockingInvoicePay::$calls)->toBe(1)
            ->and($invoice->stateHistory()->count())->toBe(1)
            ->and($invoice->fresh()->state)->toBe('paid');
    });

    test('a stale copy of the record cannot run another transition from the same state', function () {
        $invoice = LockingInvoice::create(['state' => 'pending']);

        $first = LockingInvoice::find($invoice->id);
        $second = LockingInvoice::find($invoice->id);

        $first->transition('rejected');

        expect(fn () => $second->transition('cancelled'))->toThrow(InvalidTransitionException::class);
        expect($invoice->fresh()->state)->toBe('rejected')
            ->and($second->state)->toBe('pending');
    });

    test('the magic transition methods are protected as well', function () {
        $invoice = LockingInvoice::create(['state' => 'pending']);

        $first = LockingInvoice::find($invoice->id);
        $second = LockingInvoice::find($invoice->id);

        $first->approve();

        expect(fn () => $second->approve())->toThrow(InvalidTransitionException::class);
    });

    test('a refreshed record can transition again', function () {
        $invoice = LockingInvoice::create(['state' => 'pending']);
        $stale = LockingInvoice::find($invoice->id);

        $invoice->transition('approved');

        expect(fn () => $stale->transition('approved'))->toThrow(InvalidTransitionException::class);

        $stale->refresh();
        expect($stale->transition('paid'))->toBeTrue()
            ->and(LockingInvoicePay::$calls)->toBe(1);
    });

    test('successive transitions on the same instance keep working', function () {
        $invoice = LockingInvoice::create([]);

        expect($invoice->transition('approved'))->toBeTrue()
            ->and($invoice->transition('paid'))->toBeTrue()
            ->and($invoice->fresh()->state)->toBe('paid');
    });

    test('a record whose state column is still null starts from the initial state', function () {
        $invoice = LockingInvoice::create(['state' => 'pending']);
        LockingInvoice::query()->whereKey($invoice->id)->update(['state' => null]);

        $loaded = LockingInvoice::find($invoice->id);

        expect($loaded->transition('approved'))->toBeTrue()
            ->and($loaded->fresh()->state)->toBe('approved');
    });

    test('a failing action rolls the transition back', function () {
        $invoice = LockingInvoice::create(['state' => 'approved']);

        app()->bind('LockingInvoicePay', fn () => new class implements Action
        {
            public function execute(Model $model, string $from, string $to): void
            {
                throw new RuntimeException('payment provider down');
            }
        });

        expect(fn () => $invoice->transition('paid'))->toThrow(RuntimeException::class);
        expect($invoice->fresh()->state)->toBe('approved')
            ->and($invoice->stateHistory()->count())->toBe(0);
    });

    test('locking can be disabled', function () {
        config(['statecraft.lock_transitions' => false]);

        $invoice = LockingInvoice::create(['state' => 'approved']);

        $first = LockingInvoice::find($invoice->id);
        $second = LockingInvoice::find($invoice->id);

        $first->transition('paid');
        $second->transition('paid');

        expect(LockingInvoicePay::$calls)->toBe(2);
    });

    test('models that are not saved yet are not locked', function () {
        $invoice = new LockingInvoice();

        expect($invoice->transition('approved'))->toBeTrue()
            ->and($invoice->exists)->toBeTrue()
            ->and($invoice->fresh()->state)->toBe('approved');
    });
});
