<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Exception;
use Filament\Support\Contracts\HasColor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\DatabaseColumnType;
use Padmission\DataLens\Support\Utils;
use Throwable;

/**
 * Service responsible for resolving the appropriate column types
 * based on model schema, casts, and other characteristics.
 *
 * Field detection patterns are configurable through the data-lens.php config file
 * under the 'column_type_detection' section. This allows customizing how different
 * column types are detected based on field names and other properties.
 */
class ColumnTypeResolver
{
    /**
     * Determine the appropriate column type for a field
     *
     * @param  Model|string  $model  Model instance or class name
     * @param  string  $fieldName  Field name to analyze
     * @return ColumnType The determined column type
     */
    public static function resolve(Model | string $model, string $fieldName): ColumnType
    {
        $modelInstance = is_string($model) ? new $model : $model;

        try {
            // Check if the field is a virtual column with a defined type
            if (ModelService::isVirtualColumn($fieldName)) {
                return self::resolveVirtualColumnType($modelInstance, $fieldName);
            }

            // An enum is displayed as its label, never as a boolean icon or a
            // number, so it must not reach the name-pattern or database-type
            // fallbacks below — an int-backed enum lives in a tinyint column,
            // which those would classify as BOOLEAN.
            if (EnumService::castsToEnum($modelInstance, $fieldName)) {
                return self::isColorableEnum($modelInstance, $fieldName)
                    ? ColumnType::BADGE
                    : ColumnType::TEXT;
            }

            // Check if the field is a money field
            if (self::isMoneyField($modelInstance, $fieldName)) {
                return ColumnType::MONEY;
            }

            // Check if the field is a boolean field
            if (self::isBooleanField($modelInstance, $fieldName)) {
                return ColumnType::BOOLEAN;
            }

            if (Utils::integrationCustomFieldsEnabled() && ModelService::isCustomField($fieldName)) {
                $customField = ModelService::getCustomField($modelInstance, $fieldName);
                if ($customField) {
                    return self::getColumnTypeFromCustomFieldType($customField->type);
                }
            }

            // Fall back to database schema determination
            $dbType = Schema::connection(DataLens::resolveConnectionFor($modelInstance))->getColumnType($modelInstance->getTable(), $fieldName);

            return DatabaseColumnType::fromType($dbType)->toColumnType();

        } catch (Throwable $e) {
            // Log the error
            Log::warning("Failed to determine column type for {$fieldName}: {$e->getMessage()}");

            // Return a sensible default
            return ColumnType::TEXT;
        }
    }

    private static function getColumnTypeFromCustomFieldType($type): ColumnType
    {
        if (! Utils::integrationCustomFieldsEnabled() || ! class_exists('Relaticle\CustomFields\Enums\CustomFieldType')) {
            return ColumnType::TEXT;
        }

        $customFieldType = 'Relaticle\CustomFields\Enums\CustomFieldType';

        if ($type instanceof $customFieldType) {
            return match (true) {
                $type->value === ($customFieldType::NUMBER)->value => ColumnType::NUMBER,
                $type->value === ($customFieldType::CHECKBOX)->value ||
                $type->value === ($customFieldType::TOGGLE)->value => ColumnType::BOOLEAN,
                $type->value === ($customFieldType::DATE)->value => ColumnType::DATE,
                $type->value === ($customFieldType::DATE_TIME)->value => ColumnType::DATE_TIME,
                $type->value === ($customFieldType::CURRENCY)->value => ColumnType::MONEY,
                default => ColumnType::TEXT,
            };
        }

        return ColumnType::TEXT;
    }

    /**
     * Check if a field is cast as an enum that implements a color interface
     */
    public static function isColorableEnum(Model $modelInstance, string $fieldName): bool
    {
        try {
            $casts = $modelInstance->getCasts();

            if (! isset($casts[$fieldName])) {
                return false;
            }

            $castType = data_get($casts, $fieldName);
            if (! is_string($castType)) {
                return false;
            }

            $enumClass = null;

            // Format: 'Enum:ClassName' or 'enum:ClassName'
            if (str_contains(strtolower($castType), 'enum:')) {
                $enumClass = str_replace(['Enum:', 'enum:'], '', $castType);
                $enumClass = explode(':', $enumClass)[0]; // Handle cases like 'Enum:class,type'
            }
            // Format: Direct class reference that is an enum
            elseif (class_exists($castType) && enum_exists($castType)) {
                $enumClass = $castType;
            }
            // Format: Just 'enum' with a model method to get the class
            elseif (strtolower($castType) === 'enum' && method_exists($modelInstance, 'getEnumClass')) {
                $enumClass = $modelInstance->getEnumClass($fieldName);
            }

            // If we couldn't determine the enum class, return false
            if (! $enumClass || ! class_exists($enumClass)) {
                return false;
            }

            // Check if it implements HasColor
            $hasColorInterface = HasColor::class;
            if (interface_exists($hasColorInterface) && in_array($hasColorInterface, class_implements($enumClass) ?: [])) {
                return true;
            }

            // Fallback: Check for common color methods
            return method_exists($enumClass, 'getColor') ||
                method_exists($enumClass, 'color') ||
                method_exists($enumClass, 'getHexColor');
        } catch (Exception) {
            // Silently fail and return false
            return false;
        }
    }

    /**
     * Check if a field should be treated as a money field
     *
     * Uses patterns defined in config('data-lens.column_type_detection.money_field_patterns')
     * to determine if a field should be treated as a money field based on its name.
     * Also checks for money-related casts.
     */
    public static function isMoneyField(Model $modelInstance, string $fieldName): bool
    {
        // Get money field patterns from config or use defaults
        $moneyFieldPatterns = config('data-lens.column_type_detection.money_field_patterns', [
            'price', 'cost', 'amount', 'balance', 'fee', 'payment', 'salary',
            'total', 'budget', 'revenue', 'income', 'expense', 'tax',
        ]);

        foreach ($moneyFieldPatterns as $pattern) {
            if ($fieldName === $pattern ||
                str_ends_with($fieldName, "_{$pattern}") ||
                str_starts_with($fieldName, "{$pattern}_")) {
                return true;
            }
        }

        // Check if the field has a money cast
        $casts = $modelInstance->getCasts();

        return isset($casts[$fieldName]) &&
            (str_contains((string) $casts[$fieldName], 'money') ||
                str_contains((string) $casts[$fieldName], 'currency'));
    }

    /**
     * Check if a field should be treated as a boolean field
     *
     * Uses patterns defined in config('data-lens.column_type_detection.boolean_field_patterns')
     * to determine if a field should be treated as a boolean field based on its name.
     * Also checks for boolean-related casts.
     */
    public static function isBooleanField(Model $modelInstance, string $fieldName): bool
    {
        // Get boolean field patterns from config or use defaults
        $booleanPatterns = config('data-lens.column_type_detection.boolean_field_patterns', [
            'is_', 'has_', 'can_', 'should_', 'active', 'enabled', 'approved',
        ]);

        foreach ($booleanPatterns as $pattern) {
            if ($fieldName === $pattern || str_starts_with($fieldName, (string) $pattern)) {
                return true;
            }
        }

        // Check if the field has a boolean cast
        $casts = $modelInstance->getCasts();

        return isset($casts[$fieldName]) &&
            (str_contains((string) $casts[$fieldName], 'bool') ||
                $casts[$fieldName] === 'boolean' ||
                $casts[$fieldName] === 'bool');
    }

    /**
     * Check if a column type represents a date or datetime field
     */
    public static function isDateType(ColumnType | string | null $type): bool
    {
        if ($type === null) {
            return false;
        }

        $typeValue = $type instanceof ColumnType ? $type->value : $type;

        return in_array($typeValue, [
            ColumnType::DATE->value,
            ColumnType::DATE_TIME->value,
        ], true);
    }

    /**
     * Check if a column type represents a numeric field (number or money)
     */
    public static function isNumericType(ColumnType | string | null $type): bool
    {
        if ($type === null) {
            return false;
        }

        $typeValue = $type instanceof ColumnType ? $type->value : $type;

        return in_array($typeValue, [
            ColumnType::NUMBER->value,
            ColumnType::MONEY->value,
        ], true);
    }

    /**
     * Check if a field name matches date patterns (fallback when type is unknown)
     */
    public static function matchesDatePatterns(string $fieldName): bool
    {
        $datePatterns = config('data-lens.column_type_detection.date_field_patterns', [
            'created_at', 'updated_at', 'deleted_at',
        ]);

        $fieldLower = strtolower($fieldName);

        foreach ($datePatterns as $pattern) {
            if ($fieldLower === $pattern || str_ends_with($fieldLower, "_{$pattern}")) {
                return true;
            }
        }

        // Check common date suffixes
        $dateSuffixes = ['_at', '_date', '_time', '_datetime'];
        foreach ($dateSuffixes as $suffix) {
            if (str_ends_with($fieldLower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private static function resolveVirtualColumnType(Model $modelInstance, string $fieldName): ColumnType
    {
        $definitions = ModelService::getVirtualColumnDefinitions($modelInstance::class);
        $virtualKey = ModelService::getVirtualColumnKey($fieldName);

        if (isset($definitions[$virtualKey])) {
            return $definitions[$virtualKey]->getType();
        }

        return ColumnType::TEXT;
    }

    public static function matchesNumericPatterns(string $fieldName): bool
    {
        $moneyPatterns = config('data-lens.column_type_detection.money_field_patterns', [
            'price', 'cost', 'amount', 'total', 'subtotal', 'fee',
            'charge', 'payment', 'salary', 'wage', 'revenue',
            'profit', 'expense', 'balance', 'deposit', 'refund',
        ]);

        $numericPatterns = [
            'id', 'count', 'quantity', 'qty', 'number', 'num',
            'rate', 'percent', 'percentage', 'score', 'value',
        ];

        $columnLower = strtolower($fieldName);
        $allPatterns = array_merge($numericPatterns, $moneyPatterns);

        foreach ($allPatterns as $pattern) {
            if (str_contains($columnLower, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }
}
