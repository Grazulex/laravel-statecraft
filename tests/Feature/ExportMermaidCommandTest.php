<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->exportPath = sys_get_temp_dir().'/statecraft_export_mermaid_'.uniqid();
    File::makeDirectory($this->exportPath, 0755, true);

    File::put($this->exportPath.'/order-workflow.yaml', <<<'YAML'
state_machine:
  name: order-workflow
  model: Tests\Fixtures\Order
  states: [pending, approved, rejected, archived]
  initial: pending
  transitions:
    - from: pending
      to: approved
      guard: IsManager
      action: NotifyReviewer
    - from: pending
      to: rejected
      guard: IsManager
    - from: rejected
      to: archived
      action: NotifyReviewer
    - from: approved
      to: archived
YAML);
});

afterEach(function () {
    File::deleteDirectory($this->exportPath);
});

test('mermaid export labels transitions with their guard and action', function (string $expected) {
    $output = $this->exportPath.'/order-workflow.mmd';

    $this->artisan('statecraft:export', [
        'file' => 'order-workflow',
        'format' => 'mermaid',
        '--path' => $this->exportPath,
        '--output' => $output,
    ])->expectsOutputToContain('Exported to:')->assertExitCode(0);

    expect(File::get($output))->toContain($expected);
})->with([
    'guard and action' => ["    pending --> approved : [IsManager] / NotifyReviewer\n"],
    'guard only' => ["    pending --> rejected : [IsManager]\n"],
    'action only' => ["    rejected --> archived : [NotifyReviewer]\n"],
    'neither' => ["    approved --> archived\n"],
]);
