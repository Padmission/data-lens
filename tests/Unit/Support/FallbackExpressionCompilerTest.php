<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Support\CustomFieldExpressionCompiler;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Tests\Fixtures\Models\Post;

function compileFallback(array $sources, array $overrides = [], ColumnType $type = ColumnType::TEXT, string $driver = 'mysql')
{
    $definition = FallbackDefinition::from([
        'sources' => $sources,
        ...$overrides,
    ]);

    return FallbackExpressionCompiler::compile($definition, new Post, $type, $driver);
}

test('assembles sources into a coalesce in the configured order', function (): void {
    $compiled = compileFallback([
        ['type' => 'column', 'field' => 'title'],
        ['type' => 'column', 'field' => 'content'],
    ]);

    expect($compiled->sql)->toStartWith('COALESCE(')
        ->and(strpos($compiled->sql, 'title'))->toBeLessThan(strpos($compiled->sql, 'content'));
});

test('wraps text sources in NULLIF/TRIM when treating blanks as missing', function (): void {
    $compiled = compileFallback([['type' => 'column', 'field' => 'title']]);

    expect($compiled->sql)->toContain('NULLIF(TRIM(')->toContain("), '')");
});

test('omits the blank wrapper when treatBlankAsMissing is false', function (): void {
    $compiled = compileFallback(
        [['type' => 'column', 'field' => 'title']],
        ['treat_blank_as_missing' => false],
    );

    expect($compiled->sql)->not->toContain('NULLIF')
        ->and($compiled->sql)->not->toContain('TRIM');
});

test('never wraps a non-text output type in TRIM', function (ColumnType $type): void {
    $compiled = compileFallback([['type' => 'column', 'field' => 'id']], [], $type);

    expect($compiled->sql)->not->toContain('TRIM');
})->with([ColumnType::NUMBER, ColumnType::DATE, ColumnType::DATE_TIME, ColumnType::MONEY, ColumnType::BOOLEAN]);

test('skips a constant that is only spaces', function (): void {
    $definition = FallbackDefinition::from(['sources' => [['type' => 'literal', 'literal' => '  ']]]);

    expect(FallbackExpressionCompiler::unresolvableSources($definition, new Post))->toHaveCount(1)
        ->and(FallbackExpressionCompiler::compile($definition, new Post, ColumnType::TEXT)->isNull())->toBeTrue();
});

test('binds literal sources instead of interpolating them', function (): void {
    $malicious = "N/A'; DROP TABLE users; --";

    $compiled = compileFallback([
        ['type' => 'column', 'field' => 'title'],
        ['type' => 'literal', 'literal' => $malicious],
    ]);

    expect($compiled->sql)->not->toContain('DROP TABLE')
        ->and($compiled->sql)->toContain('?')
        ->and($compiled->bindings)->toContain($malicious);
});

test('does not wrap a literal in the blank handler', function (): void {
    $compiled = compileFallback([['type' => 'literal', 'literal' => 'N/A']]);

    expect($compiled->sql)->toBe('?')
        ->and($compiled->bindings)->toBe(['N/A']);
});

test('compiles on every supported driver', function (string $driver): void {
    $compiled = compileFallback([
        ['type' => 'column', 'field' => 'title'],
        ['type' => 'column', 'field' => 'content'],
    ], [], ColumnType::TEXT, $driver);

    expect($compiled->sql)->toStartWith('COALESCE(');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite']);

test('returns a NULL expression when no source resolves', function (): void {
    $compiled = compileFallback([['type' => 'literal', 'literal' => null]]);

    expect($compiled->sql)->toBe('NULL')
        ->and($compiled->isNull())->toBeTrue()
        ->and($compiled->bindings)->toBe([]);
});

test('skips a source with no field rather than emitting broken sql', function (): void {
    $withEmptySource = compileFallback([
        ['type' => 'column', 'field' => null],
        ['type' => 'column', 'field' => 'title'],
    ]);

    $titleOnly = compileFallback([
        ['type' => 'column', 'field' => 'title'],
    ]);

    expect($withEmptySource->sql)->toBe($titleOnly->sql)
        ->and($withEmptySource->sql)->toContain('title');
});

test('qualifies a column with the base table', function (): void {
    $compiled = compileFallback(
        [['type' => 'column', 'field' => 'title']],
        ['treat_blank_as_missing' => false],
    );

    expect($compiled->sql)->toContain('posts');
});

test('drops custom field sources when the integration is disabled', function (): void {
    config()->set('data-lens.integrations.custom_fields', false);

    $compiled = compileFallback([
        ['type' => 'column', 'field' => 'custom_fields::phone'],
        ['type' => 'column', 'field' => 'title'],
    ]);

    expect($compiled->sql)->not->toContain('custom_fields::')
        ->and($compiled->sql)->toContain('title');
});

test('the custom field compiler refuses a non custom field', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    expect(CustomFieldExpressionCompiler::compile(new Post, 'title'))->toBeNull();
});

test('the custom field compiler returns null when the integration is disabled', function (): void {
    config()->set('data-lens.integrations.custom_fields', false);

    expect(CustomFieldExpressionCompiler::compile(new Post, 'custom_fields::phone'))->toBeNull();
});

test('never emits a raw custom field identifier into sql', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $compiled = compileFallback([
        ['type' => 'column', 'field' => 'custom_fields::phone'],
        ['type' => 'literal', 'literal' => 'N/A'],
    ]);

    // No CustomField record exists here, so the source is skipped and only the
    // literal survives. Asserting the exact output keeps this from passing for
    // the wrong reason — a bare "does not contain" holds even when nothing at
    // all was compiled. Real resolution is covered by the integration tests.
    expect($compiled->sql)->toBe('?')
        ->and($compiled->bindings)->toBe(['N/A'])
        ->and($compiled->sql)->not->toContain('custom_fields::');
});

// SQLite rejects COALESCE with fewer than two arguments, and the suite runs on
// MySQL, which tolerates it — so the shape has to be asserted explicitly and
// then executed on a real SQLite connection.
test('a lone surviving branch is emitted without a COALESCE wrapper', function (array $sources): void {
    $compiled = compileFallback($sources, [], ColumnType::TEXT, 'sqlite');

    expect($compiled->sql)->not->toContain('COALESCE');
})->with([
    'single column' => [[['type' => 'column', 'field' => 'title']]],
    'single literal' => [[['type' => 'literal', 'literal' => 'N/A']]],
    'chain whose other sources drop out' => [[
        ['type' => 'column', 'field' => 'title'],
        ['type' => 'column', 'field' => null],
        ['type' => 'literal', 'literal' => ''],
    ]],
]);

test('a single source column runs on sqlite', function (): void {
    config()->set('database.connections.dl_sqlite_probe', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);

    $connection = DB::connection('dl_sqlite_probe');
    $connection->statement('create table posts (id integer primary key, title text)');
    $connection->statement("insert into posts (title) values ('  ')");

    $compiled = compileFallback(
        [['type' => 'column', 'field' => 'title']],
        [],
        ColumnType::TEXT,
        'sqlite',
    );

    $value = $connection->selectOne("select {$compiled->sql} as resolved from posts", $compiled->bindings);

    expect($value->resolved)->toBeNull();
});
