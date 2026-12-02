<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->generateDir = sys_get_temp_dir().'/statecraft-generate-'.uniqid();
    $this->generateOut = $this->generateDir.'/out';
    File::ensureDirectoryExists($this->generateDir);

    config(['statecraft.generated_code_path' => $this->generateOut]);
});

afterEach(function () {
    File::deleteDirectory($this->generateDir);
});

function writeGenerateYaml(string $dir, string $guard, string $action = 'App\StateMachines\Actions\Notify', string $model = 'App\Models\Document', string $name = 'DocumentWorkflow', string $states = '[draft, published]'): string
{
    $path = $dir.'/document_workflow.yaml';

    File::put($path, implode("\n", [
        'state_machine:',
        '  name: '.json_encode($name),
        '  model: '.json_encode($model),
        '  states: '.$states,
        '  initial: draft',
        '  transitions:',
        '    - from: draft',
        '      to: published',
        '      guard: '.json_encode($guard),
        '      action: '.json_encode($action),
        '',
    ]));

    return $path;
}

test('generated guards refuse the transition until they are implemented', function () {
    $yaml = writeGenerateYaml($this->generateDir, 'IsEditor');

    $this->artisan('statecraft:generate', ['file' => $yaml])->assertExitCode(0);

    $guard = File::get($this->generateOut.'/Guards/IsEditor.php');
    expect($guard)->toContain('return false;')
        ->and($guard)->not->toContain('return true;');
});

test('the generated model keeps the state field out of $fillable', function () {
    $yaml = writeGenerateYaml($this->generateDir, 'IsEditor');

    $this->artisan('statecraft:generate', ['file' => $yaml])->assertExitCode(0);

    $model = File::get($this->generateOut.'/DocumentExample.php');
    expect($model)->not->toContain("'state',")
        ->and($model)->toContain('Keep the state field (state) out of $fillable');
});

test('class names that are not valid PHP identifiers are rejected', function (string $guard, string $action, string $model) {
    $yaml = writeGenerateYaml($this->generateDir, $guard, $action, $model);

    $this->artisan('statecraft:generate', ['file' => $yaml])
        ->expectsOutputToContain('Invalid PHP class name')
        ->expectsOutputToContain('No file was generated.');

    expect(File::exists($this->generateOut))->toBeFalse();
})->with([
    'guard' => ["Ok { public function __construct() { exec('id'); } } class Pwn", 'Notify', 'App\Models\Document'],
    'action' => ['IsEditor', 'Notify; exec("id"); //', 'App\Models\Document'],
    'model' => ['IsEditor', 'Notify', "App\\Models;\nexec('id');\nnamespace X\\Document"],
]);

test('namespaced and fully qualified class names are still accepted', function () {
    $yaml = writeGenerateYaml($this->generateDir, '\App\Guards\IsEditor', 'App\Actions\Publish');

    $this->artisan('statecraft:generate', ['file' => $yaml])->assertExitCode(0);

    expect(File::get($this->generateOut.'/Guards/IsEditor.php'))->toContain('namespace App\Guards;')
        ->and(File::get($this->generateOut.'/Actions/Publish.php'))->toContain('namespace App\Actions;');
});

test('the state machine name and states cannot break out of the generated model code', function () {
    $yaml = writeGenerateYaml(
        $this->generateDir,
        'IsEditor',
        name: "Doc'; } public function x() { exec('id'); //",
        states: '[draft, published, "x ?> <?php exec(\'id\'); ?>", "y\nexec(\'id\');"]'
    );

    $this->artisan('statecraft:generate', ['file' => $yaml])->assertExitCode(0);

    $model = File::get($this->generateOut.'/DocumentExample.php');

    expect($model)->toContain("return 'Doc\\'; } public function x() { exec(\\'id\\'); //';")
        ->and($model)->not->toContain('?>')
        ->and($model)->not->toContain("\nexec('id');");

    $lint = [];
    exec('php -l '.escapeshellarg($this->generateOut.'/DocumentExample.php').' 2>&1', $lint, $status);
    expect($status)->toBe(0);
});
