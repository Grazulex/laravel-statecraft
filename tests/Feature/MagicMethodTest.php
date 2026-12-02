<?php

declare(strict_types=1);

use Grazulex\LaravelStatecraft\Traits\HasStateMachine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class MagicMethodSubscription extends Model
{
    use HasStateMachine;

    protected $table = 'magic_method_subscriptions';

    protected $guarded = [];

    protected function getStateMachineDefinitionName(): string
    {
        return 'MagicMethodSubscriptionWorkflow';
    }
}

beforeEach(function () {
    $this->magicDir = sys_get_temp_dir().'/statecraft-magic-'.uniqid();
    File::ensureDirectoryExists($this->magicDir);

    File::put($this->magicDir.'/magic_method_subscription_workflow.yaml', <<<'YAML'
state_machine:
  name: MagicMethodSubscriptionWorkflow
  model: MagicMethodSubscription
  states: [active, cancelled]
  initial: active
  transitions:
    - from: active
      to: cancelled
YAML);

    config([
        'database.default' => 'testing',
        'statecraft.state_machines_path' => $this->magicDir,
    ]);

    Schema::create('magic_method_subscriptions', function (Blueprint $table) {
        $table->id();
        $table->string('state')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('magic_method_subscriptions');
    File::deleteDirectory($this->magicDir);
});

test('cancel() runs the transition to cancelled', function () {
    $subscription = MagicMethodSubscription::create([]);

    expect($subscription->canCancel())->toBeTrue();
    expect($subscription->cancel())->toBe($subscription);
    expect($subscription->fresh()->state)->toBe('cancelled');
});

test('cancel() is refused once cancelled', function () {
    $subscription = MagicMethodSubscription::create(['state' => 'cancelled']);

    expect($subscription->canCancel())->toBeFalse();
    expect(fn () => $subscription->cancel())->toThrow(BadMethodCallException::class);
    expect($subscription->fresh()->state)->toBe('cancelled');
});
