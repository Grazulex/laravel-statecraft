<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->exportPath = sys_get_temp_dir().'/statecraft_export_dot_'.uniqid();
    File::makeDirectory($this->exportPath, 0755, true);

    File::put($this->exportPath.'/order-workflow.yaml', <<<'YAML'
state_machine:
  name: order-workflow
  model: Tests\Fixtures\Order
  states: [pending, approved, rejected, archived]
  initial: pending
  final: [archived]
  transitions:
    - from: pending
      to: approved
      guard: Tests\Fixtures\Guards\IsManager
      action: Tests\Fixtures\Actions\NotifyReviewer
    - from: pending
      to: rejected
    - from: rejected
      to: archived
      action: Tests\Fixtures\Actions\NotifyReviewer
    - from: approved
      to: archived
      guard:
        and:
          - Tests\Fixtures\Guards\IsManager
          - not: Tests\Fixtures\Guards\IsVIP
YAML);
});

afterEach(function () {
    File::deleteDirectory($this->exportPath);
});

function exportDot(Tests\TestCase $testCase, string $path): string
{
    $output = $path.'/order-workflow.dot';

    $testCase->artisan('statecraft:export', [
        'file' => 'order-workflow',
        'format' => 'dot',
        '--path' => $path,
        '--output' => $output,
    ])->expectsOutputToContain('Exported to:')->assertExitCode(0);

    return File::get($output);
}

describe('statecraft:export dot', function () {
    test('it produces a directed graph named after the workflow', function () {
        $dot = exportDot($this, $this->exportPath);

        expect($dot)
            ->toStartWith('digraph "order-workflow" {')
            ->toContain('rankdir=LR;')
            ->toContain('label="order-workflow";')
            ->toEndWith("}\n");
    });

    test('it marks the initial state', function () {
        $dot = exportDot($this, $this->exportPath);

        expect($dot)
            ->toContain('"__statecraft_initial__" [shape=point, label=""];')
            ->toContain('"__statecraft_initial__" -> "pending";');
    });

    test('it declares every state and double-borders final ones', function () {
        $dot = exportDot($this, $this->exportPath);

        expect($dot)
            ->toContain("    \"pending\";\n")
            ->toContain("    \"approved\";\n")
            ->toContain("    \"rejected\";\n")
            ->toContain("    \"archived\" [peripheries=2];\n");
    });

    test('it renders transitions with escaped guard and action labels', function () {
        $dot = exportDot($this, $this->exportPath);

        expect($dot)
            ->toContain('"pending" -> "approved" [label="[Tests\\\\Fixtures\\\\Guards\\\\IsManager] / Tests\\\\Fixtures\\\\Actions\\\\NotifyReviewer"];')
            ->toContain("\"pending\" -> \"rejected\";\n")
            ->toContain('"rejected" -> "archived" [label="/ Tests\\\\Fixtures\\\\Actions\\\\NotifyReviewer"];')
            ->toContain('"approved" -> "archived" [label="[{\\"and\\":');
    });

    test('it prints the graph to the console without --output', function () {
        $this->artisan('statecraft:export', [
            'file' => 'order-workflow',
            'format' => 'dot',
            '--path' => $this->exportPath,
        ])
            ->expectsOutputToContain('digraph "order-workflow" {')
            ->assertExitCode(0);
    });

    test('the invalid format error lists dot as supported', function () {
        $this->artisan('statecraft:export', [
            'file' => 'order-workflow',
            'format' => 'svg',
            '--path' => $this->exportPath,
        ])->expectsOutputToContain('Supported formats: json, mermaid, md, dot')->run();

        // Nothing is exported for an unsupported format
        expect(File::files($this->exportPath))->toHaveCount(1);
    });
});
