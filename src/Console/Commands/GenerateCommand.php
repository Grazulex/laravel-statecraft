<?php

declare(strict_types=1);

namespace Grazulex\LaravelStatecraft\Console\Commands;

use Exception;
use Grazulex\LaravelStatecraft\Support\YamlStateMachineLoader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class GenerateCommand extends Command
{
    /**
     * A PHP class name, optionally namespaced.
     */
    private const CLASS_NAME_PATTERN = '/^\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/';

    protected $signature = 'statecraft:generate {file : The YAML file path}';

    protected $description = 'Generate PHP classes from a YAML state machine definition';

    public function handle(): void
    {
        $file = $this->argument('file');
        $outputDir = config('statecraft.generated_code_path', app_path('StateMachines'));

        if (! File::exists($file)) {
            $this->error("YAML file not found: {$file}");

            return;
        }

        try {
            $loader = new YamlStateMachineLoader(dirname($file));
            $filename = basename($file, '.yaml');
            $definition = $loader->load($filename);
        } catch (Exception $e) {
            $this->error("Error loading YAML file: {$e->getMessage()}");

            return;
        }

        $invalidNames = $this->findInvalidClassNames($definition);

        if ($invalidNames !== []) {
            foreach ($invalidNames as $invalidName) {
                $this->error("Invalid PHP class name in {$file}: {$invalidName}");
            }
            $this->error('No file was generated.');

            return;
        }

        if (! File::isDirectory($outputDir)) {
            File::makeDirectory($outputDir, 0755, true);
        }

        $this->generateGuards($definition, $outputDir);
        $this->generateActions($definition, $outputDir);
        $this->generateModelExample($definition, $outputDir);

        $this->info("Files generated successfully in {$outputDir}");
    }

    /**
     * List the guard, action and model names of the definition that are not valid PHP class names.
     *
     * These names end up in generated PHP code, so anything else could inject code into it.
     *
     * @return array<int, string>
     */
    private function findInvalidClassNames(\Grazulex\LaravelStatecraft\Definitions\StateMachineDefinition $definition): array
    {
        $names = array_merge(
            $this->collectGuards($definition)->all(),
            $this->collectActions($definition)->all(),
            [$definition->getModel()]
        );

        $invalid = [];

        foreach ($names as $name) {
            if (! is_string($name) || preg_match(self::CLASS_NAME_PATTERN, $name) !== 1) {
                $invalid[] = is_string($name) ? $name : (string) json_encode($name);
            }
        }

        return array_values(array_unique($invalid));
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function collectGuards(\Grazulex\LaravelStatecraft\Definitions\StateMachineDefinition $definition): \Illuminate\Support\Collection
    {
        return collect($definition->getTransitions())
            ->map(function (array $transition): string|array|null {
                $guard = $transition['guard'] ?? null;
                if (is_string($guard)) {
                    return $guard;
                }
                if (is_array($guard)) {
                    return $this->extractGuardsFromExpression($guard);
                }

                return null;
            })
            ->flatten()
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function collectActions(\Grazulex\LaravelStatecraft\Definitions\StateMachineDefinition $definition): \Illuminate\Support\Collection
    {
        return collect($definition->getTransitions())
            ->map(fn (array $transition): mixed => $transition['action'] ?? null)
            ->filter()
            ->unique()
            ->values();
    }

    private function generateGuards(\Grazulex\LaravelStatecraft\Definitions\StateMachineDefinition $definition, string $outputDir): void
    {
        $guards = $this->collectGuards($definition);

        foreach ($guards as $guard) {
            $guard = mb_ltrim($guard, '\\');
            $className = class_basename($guard);

            // Si le guard n'a pas de namespace, utiliser le namespace par défaut
            $namespace = str_contains($guard, '\\') ? Str::beforeLast($guard, '\\') : 'App\\StateMachines\\Guards';

            $content = $this->generateFromStub('guard', [
                'className' => $className,
                'namespace' => $namespace,
            ]);

            $guardDir = $outputDir.'/Guards';
            if (! File::isDirectory($guardDir)) {
                File::makeDirectory($guardDir, 0755, true);
            }

            File::put($guardDir.'/'.$className.'.php', $content);
            $this->line("Generated guard: {$className}");
        }
    }

    private function generateActions(\Grazulex\LaravelStatecraft\Definitions\StateMachineDefinition $definition, string $outputDir): void
    {
        $actions = $this->collectActions($definition);

        foreach ($actions as $action) {
            $action = mb_ltrim($action, '\\');
            $className = class_basename($action);

            // Si l'action n'a pas de namespace, utiliser le namespace par défaut
            if (str_contains($action, '\\')) {
                $namespace = Str::beforeLast($action, '\\');
            } else {
                $namespace = 'App\\StateMachines\\Actions';
            }

            $content = $this->generateFromStub('action', [
                'className' => $className,
                'namespace' => $namespace,
            ]);

            $actionDir = $outputDir.'/Actions';
            if (! File::isDirectory($actionDir)) {
                File::makeDirectory($actionDir, 0755, true);
            }

            File::put($actionDir.'/'.$className.'.php', $content);
            $this->line("Generated action: {$className}");
        }
    }

    private function generateModelExample(\Grazulex\LaravelStatecraft\Definitions\StateMachineDefinition $definition, string $outputDir): void
    {
        $model = mb_ltrim($definition->getModel(), '\\');
        $modelName = class_basename($model);
        $namespace = str_contains($model, '\\') ? Str::beforeLast($model, '\\') : 'App\\Models';

        $content = $this->generateFromStub('model', [
            'className' => $modelName,
            'namespace' => $namespace,
            'field' => $this->toCommentText($definition->getField()),
            'states' => $this->toCommentText(implode(', ', array_map(strval(...), $definition->getStates()))),
            'stateMachineName' => addcslashes($definition->getName(), "\\'"),
        ]);

        File::put($outputDir.'/'.$modelName.'Example.php', $content);
        $this->line("Generated model example: {$modelName}Example");
    }

    /**
     * Make a value safe to put in a single-line PHP comment.
     */
    private function toCommentText(string $value): string
    {
        return str_replace(["\r\n", "\r", "\n", '?>'], [' ', ' ', ' ', '? >'], $value);
    }

    private function generateFromStub(string $stubName, array $replacements): string
    {
        $stub = File::get(__DIR__."/stubs/{$stubName}.php.stub");

        foreach ($replacements as $key => $value) {
            $stub = str_replace("{{ \${$key} }}", $value, $stub);
        }

        return $stub;
    }

    private function extractGuardsFromExpression(array $expression): array
    {
        $guards = [];

        foreach ($expression as $key => $value) {
            if (in_array($key, ['and', 'or', 'not'])) {
                if (is_array($value)) {
                    foreach ($value as $item) {
                        if (is_string($item)) {
                            $guards[] = $item;
                        } elseif (is_array($item)) {
                            $guards = array_merge($guards, $this->extractGuardsFromExpression($item));
                        }
                    }
                } elseif (is_string($value)) {
                    $guards[] = $value;
                }
            }
        }

        return $guards;
    }
}
