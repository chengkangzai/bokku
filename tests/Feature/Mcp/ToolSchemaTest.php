<?php

use App\Mcp\Servers\BokkuServer;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Tool;

/**
 * @return array<int, class-string<Tool>>
 */
function registeredBokkuTools(): array
{
    return (new ReflectionProperty(BokkuServer::class, 'tools'))->getDefaultValue();
}

it('registers every tool class in app/Mcp/Tools on the server', function () {
    $toolClasses = collect(File::allFiles(app_path('Mcp/Tools')))
        ->map(fn (SplFileInfo $file): string => 'App\\Mcp\\Tools\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
        ->filter(fn (string $class): bool => is_subclass_of($class, Tool::class))
        ->sort()
        ->values()
        ->all();

    expect(collect(registeredBokkuTools())->sort()->values()->all())->toBe($toolClasses);
});

it('describes a valid input schema for every tool', function (string $toolClass) {
    $definition = app($toolClass)->toArray();

    expect($definition['name'])->toBe(Str::kebab(class_basename($toolClass)))
        ->and($definition['description'])->not->toBeEmpty()
        ->and($definition['inputSchema']['type'])->toBe('object');

    foreach ($definition['inputSchema']['properties'] ?? [] as $property => $schema) {
        expect(array_key_exists('type', $schema))->toBeTrue("{$toolClass} property {$property} has no type");
    }

    foreach ($definition['inputSchema']['required'] ?? [] as $required) {
        expect($definition['inputSchema']['properties'])->toHaveKey($required);
    }
})->with(fn (): array => registeredBokkuTools());
