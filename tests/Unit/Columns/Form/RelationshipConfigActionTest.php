<?php

declare(strict_types=1);

use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Padmission\DataLens\Columns\Form\RelationshipConfigAction;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;

class RelationshipConfigActionPayableHolder extends Model
{
    protected $table = 'contacts';

    public function payable(): BelongsTo
    {
        return $this->belongsTo(Payable::class);
    }
}

beforeEach(function () {
    CacheManager::clear();
});

function relationshipConfigActionSelect(string $method, array $arguments): Select
{
    $reflectionMethod = new ReflectionMethod(RelationshipConfigAction::class, $method);
    $reflectionMethod->setAccessible(true);

    return $reflectionMethod->invokeArgs(new RelationshipConfigAction, $arguments);
}

function relationshipConfigActionSelectOptions(Select $select, array $state = []): array
{
    $reflectionProperty = new ReflectionProperty($select, 'options');
    $reflectionProperty->setAccessible(true);

    return $select->evaluate(
        $reflectionProperty->getValue($select),
        typedInjections: [Get::class => relationshipConfigActionGet($select, $state)],
    );
}

function relationshipConfigActionSelectIsVisible(Select $select, array $state = []): bool
{
    $reflectionProperty = new ReflectionProperty($select, 'isVisible');
    $reflectionProperty->setAccessible(true);

    return $select->evaluate(
        $reflectionProperty->getValue($select),
        typedInjections: [Get::class => relationshipConfigActionGet($select, $state)],
    );
}

function relationshipConfigActionGet(Select $select, array $state): Get
{
    return new class($select, $state) extends Get
    {
        public function __construct(Component $component, private readonly array $state)
        {
            parent::__construct($component);
        }

        public function __invoke(string | Component $path = '', bool $isAbsolute = false): mixed
        {
            return $this->state[$path] ?? null;
        }
    };
}

function relationshipConfigActionLevels(string $level1): array
{
    return ['level1' => $level1, 'level2' => null, 'level3' => null, 'level4' => null];
}

function relationshipConfigActionThroughData(string $modelClass, string $relationship): array
{
    $action = new RelationshipConfigAction;
    $method = new ReflectionMethod($action, 'getThroughRelationshipData');

    return $method->invoke($action, $modelClass, $relationship);
}

function relationshipConfigActionThroughDetails(array $throughData): ?TextEntry
{
    $action = new RelationshipConfigAction;
    $method = new ReflectionMethod($action, 'buildThroughDetailsPlaceholder');

    return $method->invoke($action, $throughData);
}

function relationshipConfigActionEntryState(TextEntry $entry): mixed
{
    $property = new ReflectionProperty($entry, 'getConstantStateUsing');

    return $entry->evaluate($property->getValue($entry));
}

function relationshipConfigActionRecordingSet(Select $select): Set
{
    return new class($select) extends Set
    {
        public array $calls = [];

        public function __construct(Component $component)
        {
            parent::__construct($component);
        }

        public function __invoke(string | Component $path, mixed $state, bool $isAbsolute = false, bool $shouldCallUpdatedHooks = false): mixed
        {
            $this->calls[] = [$path, $state];

            return $state;
        }
    };
}

function relationshipConfigActionExecute(string $savedRelationship, array $data): Set
{
    $action = new RelationshipConfigAction;
    $method = new ReflectionMethod($action, 'executeAction');

    $select = Select::make('relationship');
    $get = relationshipConfigActionGet($select, ['relationship' => $savedRelationship]);
    $set = relationshipConfigActionRecordingSet($select);

    $method->invoke($action, $data, $set, $get);

    return $set;
}

describe('RelationshipConfigAction', function () {
    describe('level selects', function () {
        test('level two includes terminal plural relationships for simple paths', function () {
            $select = relationshipConfigActionSelect('buildLevelSelect', [
                Order::class,
                relationshipConfigActionLevels('user'),
                2,
            ]);

            expect(relationshipConfigActionSelectOptions($select))
                ->toHaveKey('country')
                ->toHaveKey('posts');
        });

        test('level three is visible when level two is a plural relationship', function () {
            $select = relationshipConfigActionSelect('buildLevelSelect', [
                Order::class,
                relationshipConfigActionLevels('user'),
                3,
            ]);

            expect(relationshipConfigActionSelectIsVisible($select, ['level2' => 'posts']))
                ->toBeTrue();
        });

        test('level three is hidden until level two is selected', function () {
            $select = relationshipConfigActionSelect('buildLevelSelect', [
                Order::class,
                relationshipConfigActionLevels('user'),
                3,
            ]);

            expect(relationshipConfigActionSelectIsVisible($select))
                ->toBeFalse();
        });

        test('level four offers relationships of the model resolved through prior levels', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $select = relationshipConfigActionSelect('buildLevelSelect', [
                Order::class,
                relationshipConfigActionLevels('user'),
                4,
            ]);

            expect(relationshipConfigActionSelectOptions($select, ['level2' => 'country', 'level3' => 'users']))
                ->toHaveKey('country')
                ->toHaveKey('posts');
        });
    });

    describe('to-one paths', function () {
        test('offers no plural relationship at any level', function () {
            $method = new ReflectionMethod(RelationshipConfigAction::class, 'getLevelOptions');
            $action = new RelationshipConfigAction(Order::class, onlyToOne: true);

            expect($method->invoke($action, Order::class, 'user', []))
                ->toHaveKey('country')
                ->not->toHaveKey('posts')
                ->and($method->invoke($action, Order::class, 'user', ['country']))
                ->toHaveKey('primaryPost')
                ->not->toHaveKey('users');
        });

        test('offers one option per morph target below the first level', function () {
            $method = new ReflectionMethod(RelationshipConfigAction::class, 'getLevelOptions');
            $action = new RelationshipConfigAction(RelationshipConfigActionPayableHolder::class, onlyToOne: true);
            $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);

            expect($method->invoke($action, RelationshipConfigActionPayableHolder::class, 'payable', []))
                ->toHaveKey($encoded)
                ->not->toHaveKey('payeeable');
        });

        test('keeps a saved morph target in its level', function () {
            $method = new ReflectionMethod(RelationshipConfigAction::class, 'extractLevels');
            $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);

            expect($method->invoke(new RelationshipConfigAction(onlyToOne: true), ['payable', $encoded])['level2'])->toBe($encoded);
        });
    });

    describe('maxDepth', function () {
        test('defaults to 3 when config is not set', function () {
            config()->offsetUnset('data-lens.columns');

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'maxDepth');

            expect($method->invoke($action))->toBe(3);
        });

        test('reads the configured depth', function () {
            config()->set('data-lens.columns.max_relationship_depth', 5);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'maxDepth');

            expect($method->invoke($action))->toBe(5);
        });

        test('clamps invalid values to a minimum of 1', function () {
            config()->set('data-lens.columns.max_relationship_depth', 0);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'maxDepth');

            expect($method->invoke($action))->toBe(1);
        });
    });

    describe('exceedsMaxDepth', function () {
        test('rejects a four segment path at the default depth', function () {
            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'exceedsMaxDepth');

            expect($method->invoke($action, 'order.user.country.users'))->toBeTrue();
        });

        test('allows a four segment path when the configured depth is raised', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'exceedsMaxDepth');

            expect($method->invoke($action, 'order.user.country.users'))->toBeFalse();
        });

        test('allows a three segment path at the default depth', function () {
            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'exceedsMaxDepth');

            expect($method->invoke($action, 'order.user.country'))->toBeFalse();
        });
    });

    describe('extractLevels', function () {
        test('extracts levels beyond three when the configured depth allows it', function () {
            config()->set('data-lens.columns.max_relationship_depth', 5);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'extractLevels');

            $levels = $method->invoke($action, ['order', 'user', 'country', 'users']);

            expect($levels['level1'])->toBe('order')
                ->and($levels['level2'])->toBe('user')
                ->and($levels['level3'])->toBe('country')
                ->and($levels['level4'])->toBe('users')
                ->and($levels['level5'])->toBeNull();
        });

        test('decodes morph encoded segments at deep levels', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'extractLevels');

            $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);
            $levels = $method->invoke($action, ['order', 'user', 'country', $encoded]);

            expect($levels['level4'])->toBe('payeeable')
                ->and($levels['level4MorphTarget'])->toBe(PayableTargetA::class);
        });
    });

    describe('buildCompletePath', function () {
        test('builds a path from all configured levels', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'buildCompletePath');

            $path = $method->invoke($action, 'order', [
                'level2' => 'user',
                'level3' => 'country',
                'level4' => 'users',
            ]);

            expect($path)->toBe('order.user.country.users');
        });

        test('stops appending at the first empty level', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'buildCompletePath');

            $path = $method->invoke($action, 'order', [
                'level2' => 'user',
                'level3' => null,
                'level4' => 'users',
            ]);

            expect($path)->toBe('order.user');
        });
    });

    describe('resolveModelForPath', function () {
        test('resolves a model through a plural mid-path segment', function () {
            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'resolveModelForPath');

            expect($method->invoke($action, Country::class, ['users', 'country']))->toBe(Country::class);
        });

        test('returns null when a segment does not resolve', function () {
            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'resolveModelForPath');

            expect($method->invoke($action, Country::class, ['users', 'missing']))->toBeNull();
        });
    });

    describe('executeAction', function () {
        test('does not truncate a saved path that exceeds the configured depth', function () {
            $set = relationshipConfigActionExecute('order.user.country.users', []);

            expect($set->calls)->toBe([]);
        });

        test('applies a rebuilt path when the saved path is within the configured depth', function () {
            $set = relationshipConfigActionExecute('order.user', ['level2' => 'user', 'level3' => 'country']);

            expect($set->calls[0])->toBe(['relationship', 'order.user.country']);
        });
    });

    describe('canSelectLevel', function () {
        test('allows a deeper level after a plural segment', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'canSelectLevel');

            expect($method->invoke($action, Country::class, 'users', ['orders']))->toBeTrue();
        });

        test('requires every previous level to be filled', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'canSelectLevel');

            expect($method->invoke($action, Country::class, 'users', [null]))->toBeFalse();
        });

        test('requires the previous path to resolve to a model', function () {
            config()->set('data-lens.columns.max_relationship_depth', 4);

            $action = new RelationshipConfigAction;
            $method = new ReflectionMethod($action, 'canSelectLevel');

            expect($method->invoke($action, Country::class, 'users', ['missing']))->toBeFalse();
        });
    });

    describe('through details', function () {
        test('a nested last-hop through path does not 500 when the modal builds through details', function () {
            expect(ModelService::isThroughRelationship(Order::class, 'user.country.posts'))->toBeTrue()
                ->and(ModelService::getThroughRelationshipMetadata(Order::class, 'user.country.posts'))->toBeNull();

            $throughData = relationshipConfigActionThroughData(Order::class, 'user.country.posts');
            $placeholder = relationshipConfigActionThroughDetails($throughData);

            if ($placeholder !== null) {
                relationshipConfigActionEntryState($placeholder);
            }

            expect($placeholder)->toBeNull()
                ->and($throughData['isThrough'])->toBeFalse()
                ->and($throughData['metadata'])->toBeNull();
        });

        test('a single-segment through relationship still renders through details', function () {
            $throughData = relationshipConfigActionThroughData(Country::class, 'posts');
            $placeholder = relationshipConfigActionThroughDetails($throughData);

            expect($placeholder)->not->toBeNull()
                ->and($throughData['isThrough'])->toBeTrue()
                ->and($throughData['metadata'])->toBeArray();

            expect(relationshipConfigActionEntryState($placeholder))->toBeString()->toContain('Post');
        });

        test('through details tolerate null metadata without 500', function () {
            $placeholder = relationshipConfigActionThroughDetails([
                'isThrough' => true,
                'metadata' => null,
            ]);

            if ($placeholder !== null) {
                relationshipConfigActionEntryState($placeholder);
            }

            expect($placeholder)->toBeNull();
        });
    });
});
